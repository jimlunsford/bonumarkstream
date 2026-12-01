<?php
/**
 * Installer over an existing site: HTTP regression test (Work 51).
 *
 * An uninstalled disposable copy, with no config.php and no installed.lock,
 * is served over loopback HTTP and the real installer runs against a
 * database that already holds tables of another Bonumark Stream site:
 *
 * - a prefix whose settings table exists, and one whose users table exists,
 *   are refused at the database step with a message that points to the
 *   upgrade and recovery docs; config.php is not written and the existing
 *   tables keep their rows;
 * - when the tables appear after the database step, the setup step refuses
 *   before it writes config.php or any table;
 * - a prefix with no tables installs as before.
 *
 * BMS_INSTALLER_EXISTING_TEST_SOURCE optionally selects the application tree
 * to test, for example a checkout of an earlier commit. Requires BMS_DB_HOST,
 * BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and BMS_DB_DANGER_RESET=1. Only
 * random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_INSTALLER_EXISTING_TEST_SOURCE') ?: dirname(__DIR__);

function installer_token(string $html): string
{
    if (preg_match('/name="install_token"\s+value="([^"]+)"/', $html, $match) !== 1) {
        throw new RuntimeException('The installer page has no install token.');
    }
    return html_entity_decode($match[1], ENT_QUOTES, 'UTF-8');
}

function installer_flash(string $html): string
{
    return preg_match('/class="flash error"[^>]*>(.*?)<\/div>/s', $html, $match) === 1
        ? html_entity_decode(strip_tags($match[1]), ENT_QUOTES, 'UTF-8')
        : '';
}

/** Submit the database step for $prefix and return the response. */
function installer_database_step(string $site, array &$cookies, string $prefix): array
{
    $page = bts_request($site, '/install.php?step=database', $cookies);
    return bts_request($site, '/install.php?step=database', $cookies, [
        'install_token' => installer_token($page['body']),
        'db_name' => (string)getenv('BMS_DB_NAME'),
        'db_user' => (string)getenv('BMS_DB_USER'),
        'db_password' => (string)getenv('BMS_DB_PASS'),
        'db_host' => (string)getenv('BMS_DB_HOST'),
        'table_prefix' => $prefix,
    ]);
}

/** Submit the setup step and return the response. */
function installer_setup_step(string $site, array &$cookies): array
{
    $page = bts_request($site, '/install.php?step=setup', $cookies);
    return bts_request($site, '/install.php?step=setup', $cookies, [
        'install_token' => installer_token($page['body']),
        'site_name' => 'Replacement Site',
        'site_tagline' => 'A second install',
        'timezone' => 'UTC',
        'display_name' => 'Second Owner',
        'username' => 'secondowner',
        'email' => 'second@example.test',
        'password' => 'Second-Owner-Pass-51!',
        'confirm_password' => 'Second-Owner-Pass-51!',
        'private_storage_verified' => '1',
    ]);
}

function installer_table_exists(string $table): bool
{
    $stmt = bts_pdo()->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $stmt->execute([$table]);
    return (int)$stmt->fetchColumn() > 0;
}

bts_section('Installer over an existing site', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'install' => false]);
    $root = bts_site($site)['root'];
    $base = bts_site($site)['prefix'];
    $config = $root . '/_bonumark_stream/config.php';
    $pdo = bts_pdo();

    // Another site's tables: one prefix with settings, one with users.
    $settingsOnly = $base . 'a_';
    $usersOnly = $base . 'b_';
    $pdo->exec('CREATE TABLE `' . $settingsOnly . "settings` (setting_key VARCHAR(191) NOT NULL PRIMARY KEY, setting_value MEDIUMTEXT NULL, updated_at DATETIME NULL)");
    $pdo->exec('INSERT INTO `' . $settingsOnly . "settings` (setting_key, setting_value, updated_at) VALUES ('site_name', 'Existing Site', UTC_TIMESTAMP())");
    $pdo->exec('CREATE TABLE `' . $usersOnly . "users` (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, username VARCHAR(64) NOT NULL)");
    $pdo->exec('INSERT INTO `' . $usersOnly . "users` (username) VALUES ('existing-owner')");

    // The setup key.
    $cookies = [];
    bts_request($site, '/install.php', $cookies);
    preg_match('/Setup key: ([A-Z0-9-]+)/', (string)@file_get_contents($root . '/_bonumark_stream/setup-key.php'), $key);
    $page = bts_request($site, '/install.php', $cookies);
    $entered = bts_request($site, '/install.php?step=key', $cookies, ['install_token' => installer_token($page['body']), 'setup_key' => (string)($key[1] ?? '')]);
    bts_check($entered['status'] === 302, 'The installer accepts the setup key');

    foreach ([[$settingsOnly, 'settings'], [$usersOnly, 'users']] as [$prefix, $table]) {
        $response = installer_database_step($site, $cookies, $prefix);
        $message = installer_flash($response['body']);
        if ($response['status'] === 302) {
            // An installer that does not refuse goes on to the setup step.
            installer_setup_step($site, $cookies);
        }
        bts_check($response['status'] === 200 && str_contains($message, 'already holds Bonumark Stream tables with the prefix ' . $prefix) && str_contains($message, $prefix . $table),
            'The database step refuses a prefix whose ' . $table . ' table exists (HTTP ' . $response['status'] . ($message !== '' ? ': ' . $message : '') . ')');
        bts_check(str_contains($message, 'docs/UPGRADING.md') && str_contains($message, 'docs/server/MANUAL-DEPLOYMENT.md') && str_contains($message, 'another table prefix'),
            'The refusal points to the upgrade and recovery docs and to another prefix');
        bts_check(!is_file($config) && !is_file($root . '/_bonumark_stream/installed.lock'), 'Nothing is installed: no config.php and no installed.lock');
        if (is_file($root . '/_bonumark_stream/installed.lock')) {
            break;
        }
    }
    $siteName = (string)$pdo->query('SELECT setting_value FROM `' . $settingsOnly . "settings` WHERE setting_key = 'site_name'")->fetchColumn();
    $users = $pdo->query('SELECT username FROM `' . $usersOnly . 'users`')->fetchAll(PDO::FETCH_COLUMN);
    bts_check($siteName === 'Existing Site' && !installer_table_exists($settingsOnly . 'users'), 'The existing settings keep their values and no users table is added beside them (site_name ' . $siteName . ')');
    bts_check($users === ['existing-owner'] && !installer_table_exists($usersOnly . 'settings'), 'The existing users keep their rows and no settings table is added beside them');

    if (is_file($root . '/_bonumark_stream/installed.lock')) {
        bts_check(false, 'The installer installed over the existing tables, so the remaining steps cannot run');
        bts_site_stop($site);
        return;
    }

    // Tables that appear between the database step and the setup step.
    $late = $base . 'c_';
    $passed = installer_database_step($site, $cookies, $late);
    bts_check($passed['status'] === 302, 'A prefix with no tables passes the database step');
    $pdo->exec('CREATE TABLE `' . $late . "settings` (setting_key VARCHAR(191) NOT NULL PRIMARY KEY, setting_value MEDIUMTEXT NULL, updated_at DATETIME NULL)");
    $setup = installer_setup_step($site, $cookies);
    $message = installer_flash($setup['body']);
    bts_check($setup['status'] === 200 && str_contains($message, 'already holds Bonumark Stream tables'), 'The setup step refuses tables that appeared after the database step (HTTP ' . $setup['status'] . ')');
    bts_check(!is_file($config) && !installer_table_exists($late . 'users'), 'The setup step writes neither config.php nor any table then');

    // A prefix with no tables still installs.
    $fresh = $base . 'd_';
    $passed = installer_database_step($site, $cookies, $fresh);
    $setup = installer_setup_step($site, $cookies);
    bts_check($passed['status'] === 302 && $setup['status'] === 302 && is_file($config) && installer_table_exists($fresh . 'users'), 'A prefix with no tables installs as before (HTTP ' . $passed['status'] . ', ' . $setup['status'] . ')');
    bts_site_stop($site);
});

bts_finish('Installer existing tables test');
