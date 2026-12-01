<?php
/**
 * Page dependencies: HTTP regression test (Work 51).
 *
 * A page that uses a feature must load the code behind it. Two did not:
 *
 * - The home page did not load registration.php, so the menu left out
 *   Create account while registration was open, as no other public page did.
 * - Admin → Tools did not load mail.php, so its System Check summary left
 *   out the SMTP password check that System Check itself runs.
 *
 * A disposable install with navigation on and registration open serves
 * both. A shutdown hook prepended to every request records which of those
 * functions each request had loaded.
 *
 * BMS_PAGE_DEPENDENCIES_TEST_SOURCE optionally selects the application tree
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

$source = (string)getenv('BMS_PAGE_DEPENDENCIES_TEST_SOURCE') ?: dirname(__DIR__);

bts_section('Page dependencies', static function () use ($source): void {
    $hook = sys_get_temp_dir() . '/bms-page-dependencies-hook-' . bin2hex(random_bytes(4)) . '.php';
    $log = $hook . '.log';
    file_put_contents($hook, "<?php\nregister_shutdown_function(static function (): void {\n    file_put_contents(" . var_export($log, true) . ", json_encode(['uri' => (string)(\$_SERVER['REQUEST_URI'] ?? ''), 'registration' => function_exists('bms_public_registration_enabled'), 'mail' => function_exists('bms_mail_smtp_password_state')]) . \"\\n\", FILE_APPEND | LOCK_EX);\n});\n");
    try {
        // Every page here is a file the router passes through, so PHP's
        // auto_prepend_file runs in the same request as the page.
        $site = bts_site_start(['source' => $source, 'php_ini' => ['auto_prepend_file=' . $hook], 'config' => [
            'primary_navigation_enabled' => '1', 'public_navigation_account_links_enabled' => '1', 'registration_mode' => 'open',
        ]]);
        $loaded = static function (string $path, array &$cookies) use ($site, $log): array {
            @unlink($log);
            $response = bts_request($site, $path, $cookies);
            $entry = json_decode((string)(file($log, FILE_IGNORE_NEW_LINES)[0] ?? ''), true) ?: [];
            return ['response' => $response, 'loaded' => $entry];
        };

        $visitor = [];
        $home = $loaded('/', $visitor);
        $account = $loaded('/account.php', $visitor);
        bts_check($home['response']['status'] === 200 && !empty($home['loaded']['registration']), 'The home page loads registration.php');
        $menuHasCreate = static fn(string $html): bool => preg_match('#<nav[^>]*aria-label="Primary menu"[^>]*>.*?>Create account</a>.*?</nav>#s', $html) === 1;
        bts_check($menuHasCreate($home['response']['body']), 'With registration open, the home page menu offers Create account');
        bts_check($menuHasCreate($account['response']['body']), 'The account page menu offers it too, as before');

        $owner = bts_login($site);
        $tools = $loaded('/admin/tools.php', $owner);
        $check = $loaded('/admin/system-check.php', $owner);
        bts_check($tools['response']['status'] === 200 && !empty($tools['loaded']['mail']), 'Admin → Tools loads mail.php for its System Check summary');
        bts_check($check['response']['status'] === 200 && !empty($check['loaded']['mail']), 'Admin → System Check loads it, as before');
        bts_site_stop($site);
    } finally {
        @unlink($hook);
        @unlink($log);
    }
});

bts_finish('Page dependencies test');
