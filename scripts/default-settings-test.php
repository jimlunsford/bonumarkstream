<?php
/**
 * Default settings, static check (Work 60). No database or server is used.
 *
 * Each default is written once. bms_default_settings() in
 * _bonumark_stream/app/functions.php holds the default of every setting that
 * config.php can also hold, and bms_default_config() is that list and the
 * keys only config.php holds. A new site stores bms_initial_settings(): the
 * same defaults, with the values entered in the installer and the settings
 * config.php has no default for. Checked here:
 *
 * 1. bms_default_config() is bms_default_settings() and the keys only
 *    config.php holds.
 * 2. config.sample.php documents the keys only config.php holds, with their
 *    defaults. Its security_salt is a placeholder, and its database details
 *    an example.
 * 3. bms_initial_settings() starts from bms_default_settings(), and the
 *    installer's bm_seed_database() and bms_db_insert_initial_data(), which
 *    tests use, store it and name no setting of their own.
 *    scripts/default-settings-runtime-test.php installs a site and checks
 *    what it stores.
 * 4. No bms_setting_or_config() call passes a default for a key
 *    bms_default_config() has a default for. Such a default can never take
 *    effect: the value comes from the database, else from config.php, else
 *    from bms_default_config(). Before Work 60, 108 calls passed one, 10 of
 *    them a value other than the real default, such as '1' for
 *    comment_registration_enabled, whose default is '0'.
 *
 * BMS_DEFAULT_SETTINGS_TEST_SOURCE optionally selects the application tree
 * to test, for example a checkout of an earlier commit.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

error_reporting(E_ALL);
require __DIR__ . '/fixtures/php-static-analysis.php';

$root = rtrim((string)(realpath((string)getenv('BMS_DEFAULT_SETTINGS_TEST_SOURCE') ?: dirname(__DIR__)) ?: ''), '/');
$failures = 0;
$expect = static function (bool $condition, string $label, array $details = []) use (&$failures): void {
    fwrite(STDOUT, ($condition ? 'PASS ' : 'FAIL ') . $label . "\n");
    if (!$condition) {
        $failures++;
        foreach (array_slice($details, 0, 120) as $detail) {
            fwrite(STDOUT, '    ' . $detail . "\n");
        }
        if (count($details) > 120) {
            fwrite(STDOUT, '    ... and ' . (count($details) - 120) . " more\n");
        }
    }
};
$show = static fn(mixed $value): string => var_export($value, true);

require $root . '/_bonumark_stream/app/database.php';
$config = bms_default_config();
$settings = function_exists('bms_default_settings') ? bms_default_settings() : [];

// 1. One list of defaults.
$configOnly = array_diff_key($config, $settings);
$differ = [];
foreach ($settings as $key => $value) {
    if (!array_key_exists($key, $config) || $config[$key] !== $value) {
        $differ[] = $key . ': ' . (array_key_exists($key, $config) ? $show($config[$key]) : 'missing') . ' in bms_default_config(), ' . $show($value) . ' in bms_default_settings()';
    }
}
$expect($settings !== [] && $differ === [],
    'bms_default_config() is bms_default_settings() and the keys only config.php holds'
    . ($settings === [] ? '' : ' (' . count($settings) . ' settings; ' . implode(', ', array_keys($configOnly)) . ')'),
    $settings === [] ? ['bms_default_settings() is not defined'] : $differ);

// 2. config.sample.php documents the keys only config.php holds.
$sample = require $root . '/_bonumark_stream/config.sample.php';
$sample = is_array($sample) ? $sample : [];
$problems = [];
foreach (array_diff_key($sample, $configOnly) as $key => $value) {
    $problems[] = $key . ': in config.sample.php, but ' . (array_key_exists($key, $settings) ? 'a setting, which a site keeps in its database' : 'not a key bms_default_config() has');
}
foreach (array_diff_key($configOnly, $sample) as $key => $value) {
    $problems[] = $key . ': only config.php holds it, and config.sample.php does not show it';
}
foreach (array_intersect_key($sample, $configOnly) as $key => $value) {
    if ($key === 'security_salt') {
        // The installer writes a random salt; the sample shows a placeholder.
        if (!is_string($value) || $value === '') {
            $problems[] = 'security_salt: the sample shows no placeholder';
        }
    } elseif ($key === 'database') {
        // Details of a site's own database: the sample shows an example.
        if (!is_array($value) || array_keys($value) !== array_keys((array)$config['database'])) {
            $problems[] = 'database: the sample shows ' . implode(', ', array_keys((array)$value)) . ', not ' . implode(', ', array_keys((array)$config['database']));
        }
    } elseif ($value !== $config[$key]) {
        $problems[] = $key . ': ' . $show($value) . ' in config.sample.php, ' . $show($config[$key]) . ' by default';
    }
}
$expect($problems === [], 'config.sample.php shows the ' . count($configOnly) . ' keys only config.php holds, with their defaults', $problems);

// 3. One source for the installer and the test helper.
$problems = [];
if (!function_exists('bms_initial_settings')) {
    $problems[] = 'bms_initial_settings() is not defined';
} else {
    $initial = bms_initial_settings([], []);
    foreach ($settings as $key => $value) {
        if (!array_key_exists($key, $initial) || (string)$initial[$key] !== (string)$value) {
            $problems[] = $key . ': a new site stores ' . (array_key_exists($key, $initial) ? $show($initial[$key]) : 'nothing') . ', the default is ' . $show($value);
        }
    }
    $entered = bms_initial_settings(
        ['site_name' => 'Entered Name', 'site_tagline' => 'Entered tagline', 'timezone' => 'America/Phoenix', 'base_path' => '/blog', 'base_url' => 'https://example.test/blog'],
        ['display_name' => 'Entered Owner', 'email' => 'owner@example.test']
    );
    $expectEntered = ['site_name' => 'Entered Name', 'site_tagline' => 'Entered tagline', 'timezone' => 'America/Phoenix', 'base_path' => '/blog',
        'base_url' => 'https://example.test/blog', 'author_name' => 'Entered Owner', 'site_admin_email' => 'owner@example.test',
        'mail_from_name' => 'Entered Name', 'mail_from_email' => 'owner@example.test'];
    foreach ($expectEntered as $key => $value) {
        if ((string)($entered[$key] ?? '') !== $value) {
            $problems[] = $key . ': stores ' . $show($entered[$key] ?? null) . ' for what the installer was given, not ' . $show($value);
        }
    }
    fwrite(STDOUT, '     A new site stores ' . count($initial) . ' settings: the ' . count($settings) . ' defaults, and '
        . implode(', ', array_keys(array_diff_key($initial, $settings))) . "\n");
}
foreach (['_bonumark_stream/app/installer.php' => 'bm_seed_database', '_bonumark_stream/app/database.php' => 'bms_db_insert_initial_data'] as $relative => $function) {
    $file = psa_read_file($root . '/' . $relative, $root);
    $scope = null;
    foreach ($file['functions'] as $lower => $definition) {
        if ($lower === $function) {
            $scope = $file['scopes'][$definition['scope']];
        }
    }
    if ($scope === null) {
        $problems[] = $relative . ': ' . $function . '() is not defined';
        continue;
    }
    $named = [];
    $stores = false;
    $tokens = $file['tokens'];
    for ($i = (int)$scope['open']; $i <= (int)$scope['close']; $i++) {
        $token = $tokens[$i];
        if ($token->id === T_STRING && strtolower($token->text) === 'bms_initial_settings') {
            $stores = true;
        }
        if ($token->id === T_CONSTANT_ENCAPSED_STRING) {
            $text = stripcslashes(substr($token->text, 1, -1));
            if (array_key_exists($text, $config) || (isset($initial) && array_key_exists($text, $initial))) {
                $named[] = $text;
            }
        }
    }
    if (!$stores) {
        $problems[] = $relative . ': ' . $function . '() does not store bms_initial_settings()';
    }
    if ($named !== []) {
        $problems[] = $relative . ': ' . $function . '() names ' . count($named) . ' settings itself: ' . implode(', ', array_slice(array_unique($named), 0, 12)) . (count(array_unique($named)) > 12 ? ', ...' : '');
    }
}
$expect($problems === [], 'The installer and bms_db_insert_initial_data() store bms_initial_settings(), which starts from bms_default_settings()', $problems);

// 4. No call passes a default that can never take effect.
$app = new PsaApplication($root);
$dead = [];
$contradicting = 0;
foreach ($app->files as $path => $file) {
    $tokens = $file['tokens'];
    foreach ($tokens as $i => $token) {
        if ($token->id !== T_STRING || strtolower($token->text) !== 'bms_setting_or_config') {
            continue;
        }
        $open = psa_significant($tokens, $i);
        $before = psa_significant($tokens, $i, -1);
        if ($open === null || $tokens[$open]->text !== '(' || ($before !== null && $tokens[$before]->id === T_FUNCTION)) {
            continue;
        }
        $close = psa_matching($tokens, $open);
        $key = psa_significant($tokens, $open);
        $comma = $key === null ? null : psa_significant($tokens, $key);
        if ($key === null || $tokens[$key]->id !== T_CONSTANT_ENCAPSED_STRING || $comma === null || $tokens[$comma]->text !== ',') {
            continue;
        }
        $name = stripcslashes(substr($tokens[$key]->text, 1, -1));
        if (!array_key_exists($name, $config)) {
            continue;
        }
        $default = '';
        for ($j = $comma + 1; $j < $close; $j++) {
            $default .= $tokens[$j]->text;
        }
        $default = trim($default);
        $literal = preg_match("/^'(?:[^'\\\\]|\\\\.)*'$/", $default) === 1 ? stripcslashes(substr($default, 1, -1)) : null;
        $differs = $literal !== null && $literal !== $config[$name];
        $contradicting += $differs ? 1 : 0;
        $dead[] = $file['relative'] . ':' . $token->line . " bms_setting_or_config('" . $name . "', " . $default . ')'
            . ($differs ? ', but the default is ' . $show($config[$name]) : '');
    }
}
$expect($dead === [], 'No bms_setting_or_config() call passes a default for a key bms_default_config() has a default for'
    . ($dead === [] ? '' : ' (' . count($dead) . ' do, ' . $contradicting . ' with another value)'), $dead);

if ($failures > 0) {
    fwrite(STDERR, "Default settings test failed: {$failures} check(s).\n");
    exit(1);
}
fwrite(STDOUT, "Default settings test passed.\n");
