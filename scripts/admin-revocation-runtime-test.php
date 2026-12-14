<?php
/**
 * Revocation browser regression against a disposable install
 * (scripts/fixtures/disposable-site.php). Requires playwright-core and Chrome.
 * --negative-control verifies the two original failures against unmodified source.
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

$site = bts_site_start([
    'timezone' => 'America/Indiana/Indianapolis',
    'config' => ['site_name' => 'Settings Fixture', 'site_tagline' => 'Saved tagline', 'site_admin_email' => 'saved@example.test'],
    'accounts' => ['commenter' => 'commenter'],
]);
$base = bts_site($site)['base'];
$prefix = bts_site($site)['prefix'];
$root = bts_site($site)['root'];
require $root . '/_bonumark_stream/app/database.php';
$pdo = bms_db();
$insertSetting = $pdo->prepare("INSERT INTO `{$prefix}settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
$migrationCount = (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}migrations`")->fetchColumn();
bts_expect(bts_site_answers($site), 'Isolated loopback server starts');
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

$negative = in_array('--negative-control', $argv, true);
require $root . '/_bonumark_stream/app/api.php';
require $root . '/_bonumark_stream/app/registration.php';
$_SESSION['bms_logged_in'] = true;
$_SESSION['bms_user_id'] = 1;
$_SESSION['bms_install'] = bms_session_install_fingerprint();
$insertSetting->execute(['remote_posting_enabled', '1']);
$insertSetting->execute(['remote_posting_rate_limit_per_minute', '600']);
$fixtures = [];
foreach (['unrelated', 'security', 'expired', 'exhausted', 'revoked', 'negative', 'js-1440', 'js-390', 'js-320', 'nojs-1440', 'nojs-390', 'nojs-320', 'escaped'] as $name) {
    $label = $name === 'escaped' ? '<img src=x onerror=alert(1)> & "quoted"' : 'Synthetic ' . $name;
    $token = bms_api_create_token($label, ['status:read'], $name === 'expired' ? '2000-01-01 00:00:00' : '2099-01-01 00:00:00', 1);
    $invite = bms_registration_create_invite($label, 2);
    $fixtures[$name] = ['label'=>$label, 'token_id'=>(int)$token['token']['id'], 'token'=>$token['plain_token'], 'invite_id'=>(int)$invite['id'], 'code'=>$invite['code']];
    if ($name === 'expired') { $pdo->exec("UPDATE `{$prefix}registration_invites` SET expires_at='2000-01-01 00:00:00' WHERE id=" . (int)$invite['id']); }
    if ($name === 'exhausted') { $pdo->exec("UPDATE `{$prefix}registration_invites` SET used_count=2 WHERE id=" . (int)$invite['id']); }
    if ($name === 'revoked') { bms_api_revoke_token((int)$token['token']['id']); bms_registration_revoke_invite((int)$invite['id']); }
}
$mediaSeed = $pdo->prepare("INSERT INTO `{$prefix}media` (filename,original_filename,public_path,mime_type,file_size,uploaded_by,privacy_status,trashed_at,created_at,updated_at) VALUES (?,?,?,'text/plain',10,1,'not_applicable',?,NOW(),NOW())");
foreach (['active'=>null, 'trash'=>'2026-01-01 00:00:00'] as $name=>$trashedAt) {
    $filename = 'synthetic-' . $name . '.txt';
    file_put_contents($root . '/media/' . $filename, 'Synthetic.');
    $mediaSeed->execute([$filename,$filename,'media/'.$filename,$trashedAt]);
}
file_put_contents($root . '/fixtures.json', json_encode($fixtures));
// CLI-only state inspection; never expose credentials or a test HTTP endpoint.
copy(__DIR__ . '/fixtures/revocation-state.php', $root . '/revocation-state.php');
$report = (string)getenv('BMS_REVOCATION_BROWSER_REPORT') ?: $root . '/browser-report';
putenv('BMS_PHP_BINARY=' . PHP_BINARY);
$browser = bts_command(['node', __DIR__ . '/admin-revocation-browser-test.cjs', $root, $base, $report, $negative ? 'negative' : 'corrected', BTS_OWNER_PASSWORD], $root . '/browser.log');
fwrite(STDOUT, (string)file_get_contents($root . '/browser.log'));
bts_expect($browser['status'] === 0, 'Real-browser acceptance passes');
bts_expect((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}activitypub_deliveries`")->fetchColumn() === 0, 'No federation deliveries created');
bts_expect((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}migrations`")->fetchColumn() === $migrationCount, 'Migrations unchanged');

bts_finish('Revocation runtime regression');
