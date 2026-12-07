<?php
/**
 * General Settings HTTP contract regression test against a disposable install
 * (scripts/fixtures/disposable-site.php).
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 * Application files, sessions and the loopback HTTP server are temporary.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

function bms_settings_test_values(PDO $pdo, string $prefix): array
{
    return $pdo->query("SELECT setting_key, setting_value FROM `{$prefix}settings` WHERE setting_key IN ('site_name','site_tagline','site_admin_email','timezone','base_url','base_path') ORDER BY setting_key")->fetchAll(PDO::FETCH_KEY_PAIR);
}

$site = bts_site_start([
    'timezone' => 'America/Indiana/Indianapolis',
    'config' => ['site_name' => 'Settings Fixture', 'site_tagline' => 'Saved tagline', 'site_admin_email' => 'saved@example.test'],
    'accounts' => ['commenter' => 'commenter'],
]);
$base = bts_site($site)['base'];
$prefix = bts_site($site)['prefix'];
$pdo = bts_pdo();
$migrationCount = (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}migrations`")->fetchColumn();
bts_expect(bts_site_answers($site), 'Isolated loopback server starts');
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

$guest = [];
$original = bms_settings_test_values($pdo, $prefix);
$response = bts_request($site, '/admin/settings.php', $guest, ['site_name' => 'Unauthorized']);
bts_expect($response['status'] === 302 && str_ends_with($response['location'], '/admin/login.php'), 'Unauthenticated settings POST redirects to login');
bts_expect(bms_settings_test_values($pdo, $prefix) === $original, 'Unauthenticated POST leaves settings unchanged');

$sessions = [];
$loginTokens = [];
foreach (['owner', 'commenter'] as $username) {
    $login = bts_sign_in($site, $username);
    $loginTokens[$username] = $login['token'];
    bts_expect($login['response']['status'] === 302, ucfirst($username) . ' fixture authenticates through real login');
    $sessions[$username] = $login['cookies'];
}
$response = bts_request($site, '/admin/settings.php', $sessions['commenter'], ['csrf_token' => $loginTokens['commenter'], 'site_name' => 'Unauthorized']);
bts_expect($response['status'] === 403 && str_contains($response['body'], 'You do not have permission') && bms_settings_test_values($pdo, $prefix) === $original, 'Authenticated commenter with a valid CSRF token cannot modify General Settings');

$response = bts_request($site, '/admin/settings.php', $sessions['owner']);
bts_expect($response['status'] === 200, 'General Settings loads for owner');
foreach (['site_name' => ['160', 'Settings Fixture'], 'site_tagline' => ['500', 'Saved tagline'], 'site_admin_email' => ['190', 'saved@example.test']] as $field => [$max, $value]) {
    preg_match('/<input\b[^>]*name="' . $field . '"[^>]*>/', $response['body'], $input);
    bts_expect(isset($input[0]) && str_contains($input[0], 'maxlength="' . $max . '"') && str_contains($input[0], 'value="' . $value . '"'), $field . ' preserves saved value and maxlength');
    bts_expect(str_contains($response['body'], 'for="' . $field . '"'), $field . ' has an explicit label');
}
bts_expect((bool)preg_match('/<option\s+value="America\/Indiana\/Indianapolis"[^>]*selected/', $response['body']), 'Timezone selection retains its actual IANA identifier');
bts_expect(str_contains($response['body'], 'for="timezone"') && str_contains($response['body'], 'site-identity.php'), 'Timezone label and Site Identity destination are present');
$token = bts_token($response['body']);
$form = ['csrf_token' => $token, 'site_name' => '  Saved & Updated  ', 'site_tagline' => '<script>alert(1)</script><a href="https://example.test/safe" onclick="evil()">Safe</a><a href="javascript:evil()">Bad</a>', 'site_admin_email' => '  new@example.test  ', 'timezone' => 'Pacific/Auckland', 'base_url' => 'https://unexpected.example', 'base_path' => '/unexpected'];
foreach (['missing' => '', 'invalid' => 'wrong-token'] as $kind => $badToken) {
    $response = bts_request($site, '/admin/settings.php', $sessions['owner'], array_replace($form, ['csrf_token' => $badToken]));
    bts_expect($response['status'] === 403 && bms_settings_test_values($pdo, $prefix) === $original, ucfirst($kind) . ' CSRF token cannot save');
}
$response = bts_request($site, '/admin/settings.php', $sessions['owner'], $form);
bts_expect($response['status'] === 302 && str_ends_with($response['location'], '/admin/settings.php'), 'Valid submission redirects to General Settings');
$saved = bms_settings_test_values($pdo, $prefix);
bts_expect($saved['site_name'] === 'Saved & Updated' && $saved['site_admin_email'] === 'new@example.test' && $saved['timezone'] === 'Pacific/Auckland', 'Valid values are trimmed and persisted with timezone semantics');
bts_expect(!str_contains($saved['site_tagline'], '<script') && !str_contains($saved['site_tagline'], 'onclick') && !str_contains($saved['site_tagline'], 'javascript:') && str_contains($saved['site_tagline'], 'href="https://example.test/safe"'), 'Tagline sanitizer removes unsafe markup and retains safe links');
bts_expect($saved['base_url'] === $base && $saved['base_path'] === '', 'Installation URL and base path remain read-only');
$response = bts_request($site, '/admin/settings.php', $sessions['owner']);
bts_expect(str_contains($response['body'], 'General settings saved.') && str_contains($response['body'], 'value="Saved &amp; Updated"'), 'Successful redirect shows accurate success and escaped saved name');

$invalid = array_replace($form, ['site_name' => 'Unsaved Name', 'site_admin_email' => 'not-an-email', 'timezone' => 'Asia/Tokyo']);
$response = bts_request($site, '/admin/settings.php', $sessions['owner'], $invalid);
bts_expect($response['status'] === 302 && bms_settings_test_values($pdo, $prefix) === $saved, 'Invalid email redirects without changing any setting');
$response = bts_request($site, '/admin/settings.php', $sessions['owner']);
bts_expect(str_contains($response['body'], 'Enter a valid admin email') && !str_contains($response['body'], 'General settings saved.') && !str_contains($response['body'], 'value="Unsaved Name"') && str_contains($response['body'], 'value="Saved &amp; Updated"'), 'Invalid submission retains established saved-value behavior without false success');

$response = bts_request($site, '/admin/settings.php', $sessions['owner'], array_replace($form, ['site_name' => ' ', 'site_admin_email' => '', 'timezone' => 'Not/A_Timezone']));
$fallbacks = bms_settings_test_values($pdo, $prefix);
bts_expect($response['status'] === 302 && $fallbacks['site_name'] === 'Bonumark Stream' && $fallbacks['site_admin_email'] === '' && $fallbacks['timezone'] === 'UTC', 'Blank name/email and invalid timezone preserve existing fallbacks');
bts_expect((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}migrations`")->fetchColumn() === $migrationCount, 'Settings requests introduce no migrations');
$public = bts_request($site, '/', $guest);
bts_expect($public['status'] === 200 && !str_contains($public['body'], 'assets/admin-shell.css') && !str_contains($public['body'], 'assets/admin-settings.css'), 'Public homepage renders without Admin foundation assets');

bts_finish('General Settings runtime regression');
