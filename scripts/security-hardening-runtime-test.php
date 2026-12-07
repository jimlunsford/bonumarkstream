<?php
/**
 * Security hardening HTTP regression test against a disposable install
 * (scripts/fixtures/disposable-site.php).
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 * Application files, sessions, mail captures, and the loopback HTTP server
 * are temporary.
 *
 * Covers, through real HTTP requests: the minimal unauthenticated API status,
 * theme ZIP SVG refusal and visible validation errors, the config-only
 * Sendmail path with working message delivery, absolute verification links,
 * and Markdown output in a rendered post and Profile.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

function bms_security_runtime_zip(array $files): string
{
    $path = bts_temp_file('security-zip', '.zip');
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Could not build a test ZIP.');
    }
    foreach ($files as $name => $bytes) {
        $zip->addFromString($name, $bytes);
    }
    $zip->close();
    $bytes = (string)file_get_contents($path);
    @unlink($path);
    return $bytes;
}

function bms_security_runtime_theme_manifest(string $slug, string $screenshot, array $images, array $css): string
{
    return (string)json_encode([
        'name' => 'Runtime Fixture ' . $slug, 'slug' => $slug, 'version' => '1.0.0', 'author' => 'Bonumark test',
        'description' => 'Disposable theme for the security runtime test.', 'screenshot' => $screenshot,
        'assets' => ['css' => $css, 'images' => $images, 'fonts' => []],
    ], JSON_UNESCAPED_SLASHES);
}

/** Attribute names on every element of an HTML document fragment. */
function bms_security_runtime_attribute_names(string $html): array
{
    $document = new DOMDocument('1.0', 'UTF-8');
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $names = [];
    foreach ($document->getElementsByTagName('*') as $element) {
        if ($element instanceof DOMElement && $element->hasAttributes()) {
            foreach ($element->attributes as $attribute) {
                $names[strtolower($attribute->name)] = true;
            }
        }
    }
    return array_keys($names);
}

function bms_security_runtime_capture(string $path): string
{
    clearstatcache(true, $path);
    return is_file($path) ? (string)file_get_contents($path) : '';
}

// Two fake Sendmail programs: the one config.php names, and one an Admin
// form submission might try to select. Each records its arguments and the
// message it reads from standard input.
$mail = bts_temp_dir('mail');
$configSendmail = $mail . '/config-sendmail';
$adminSendmail = $mail . '/admin-sendmail';
foreach ([$configSendmail => 'config', $adminSendmail => 'admin'] as $program => $label) {
    file_put_contents($program, "#!/bin/sh\nn=\$(date +%s%N)\nprintf '%s\\n' \"\$@\" > " . escapeshellarg($mail . '/' . $label) . "-\$n.argv\ncat > " . escapeshellarg($mail . '/' . $label) . "-\$n.eml\nexit 0\n");
    chmod($program, 0700);
}

// OPcache off: the test rewrites config.php and needs each request to read it.
$site = bts_site_start([
    'config' => ['site_name' => 'Security Fixture', 'mail_sendmail_path' => $configSendmail],
    'php_ini' => ['opcache.enable=0', 'upload_max_filesize=8M', 'post_max_size=9M'],
]);
$base = bts_site($site)['base'];
$prefix = bts_site($site)['prefix'];
$root = bts_site($site)['root'];
// The configuration as written, rewritten below with other security salts.
$config = require $root . '/_bonumark_stream/config.php';
require $root . '/_bonumark_stream/app/database.php';
$pdo = bms_db();
$insertSetting = $pdo->prepare("INSERT INTO `{$prefix}settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
$ownerId = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username='owner'")->fetchColumn();
$setting = static function (string $key) use ($pdo, $prefix): ?string {
    $statement = $pdo->prepare("SELECT setting_value FROM `{$prefix}settings` WHERE setting_key=?");
    $statement->execute([$key]);
    $value = $statement->fetchColumn();
    return $value === false ? null : (string)$value;
};
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

$owner = bts_login($site);

// #54: the unauthenticated status payload carries no version or config.
$guest = [];
$status = bts_request($site, '/api/v1/status.php', $guest);
$statusJson = json_decode($status['body'], true);
bts_check($status['status'] === 200 && is_array($statusJson) && array_keys($statusJson) === ['ok', 'api', 'authenticated'], 'Unauthenticated API status returns only ok, api, and authenticated');
bts_check(!str_contains($status['body'], bms_version()) && !str_contains($status['body'], 'remote_posting_enabled'), 'Unauthenticated API status discloses no version or API setting');

$remote = bts_request($site, '/admin/remote-posting.php', $owner);
$csrf = bts_token($remote['body']);
bts_request($site, '/admin/remote-posting.php', $owner, ['csrf_token' => $csrf, 'action' => 'save_settings', 'remote_posting_enabled' => 1, 'remote_posting_rate_limit_per_minute' => 60]);
$created = bts_request($site, '/admin/remote-posting.php', $owner, ['csrf_token' => $csrf, 'action' => 'create_token', 'token_name' => 'Security fixture', 'scopes' => ['status:read'], 'expires_date' => '2099-01-01']);
preg_match('/<textarea[^>]*id="new_api_token"[^>]*>([^<]+)<\/textarea>/', $created['body'], $tokenMatch);
$apiToken = html_entity_decode($tokenMatch[1] ?? '', ENT_QUOTES, 'UTF-8');
$authenticated = bts_request($site, '/api/v1/status.php', $guest, null, ['headers' => ['Authorization: Bearer ' . $apiToken]]);
$authenticatedJson = json_decode($authenticated['body'], true);
bts_check($apiToken !== '' && $authenticated['status'] === 200 && ($authenticatedJson['version'] ?? '') === bms_version() && ($authenticatedJson['authenticated'] ?? false) === true, 'Authenticated API status still reports the version and settings');
$anonymousAgain = json_decode(bts_request($site, '/api/v1/status.php', $guest)['body'], true);
bts_check(is_array($anonymousAgain) && !array_key_exists('version', $anonymousAgain), 'Unauthenticated API status stays minimal while the API is enabled');

// H1 and #56: theme ZIP refusals reach the owner with the real reason.
$installPage = bts_request($site, '/admin/theme-install.php', $owner);
$csrf = bts_token($installPage['body']);
$svgZip = bms_security_runtime_zip([
    'svg-runtime/theme.json' => bms_security_runtime_theme_manifest('svg-runtime', 'assets/images/evil.svg', ['assets/images/evil.svg'], ['assets/css/theme.css']),
    'svg-runtime/assets/css/theme.css' => "body { color: #000; }\n",
    'svg-runtime/assets/images/evil.svg' => '<svg xmlns="http://www.w3.org/2000/svg"><script>document.title="x"</script></svg>',
]);
$upload = bts_request($site, '/admin/theme-install.php', $owner, ['csrf_token' => $csrf, 'activate_theme' => '1'], ['files' => ['theme_zip' => ['svg-runtime.zip', 'application/zip', $svgZip]]]);
$after = bts_request($site, '/admin/theme-install.php', $owner);
bts_check($upload['status'] === 302 && str_contains($upload['location'], 'theme-install.php') && str_contains($after['body'], 'SVG images are not allowed in themes'), 'Admin theme upload refuses an SVG theme with a clear message');
bts_check(!is_dir($root . '/_bonumark_stream/themes/svg-runtime') && !is_dir($root . '/assets/themes/svg-runtime') && $setting('active_public_theme') !== 'svg-runtime', 'Refused SVG theme is neither installed nor activated');

$missingAssetZip = bms_security_runtime_zip([
    'missing-asset/theme.json' => bms_security_runtime_theme_manifest('missing-asset', '', [], ['assets/css/theme.css', 'assets/css/missing.css']),
    'missing-asset/assets/css/theme.css' => "body { color: #000; }\n",
]);
$csrf = bts_token($after['body']);
$upload = bts_request($site, '/admin/theme-install.php', $owner, ['csrf_token' => $csrf], ['files' => ['theme_zip' => ['missing-asset.zip', 'application/zip', $missingAssetZip]]]);
$after = bts_request($site, '/admin/theme-install.php', $owner);
bts_check(str_contains($after['body'], 'Theme package is missing a declared asset: assets/css/missing.css'), 'A post-extraction validation error reaches the owner instead of a generic failure');
bts_check(!str_contains(bms_security_runtime_capture($root . '/http.log'), 'Invalid or uninitialized Zip object'), 'The theme installer closes its ZIP exactly once');

$validZip = bms_security_runtime_zip([
    'png-runtime/theme.json' => bms_security_runtime_theme_manifest('png-runtime', 'assets/images/screenshot.png', ['assets/images/screenshot.png'], ['assets/css/theme.css']),
    'png-runtime/assets/css/theme.css' => "body { color: #000; }\n",
    'png-runtime/assets/images/screenshot.png' => (string)base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jP1sAAAAASUVORK5CYII='),
]);
$csrf = bts_token($after['body']);
$upload = bts_request($site, '/admin/theme-install.php', $owner, ['csrf_token' => $csrf], ['files' => ['theme_zip' => ['png-runtime.zip', 'application/zip', $validZip]]]);
bts_check($upload['status'] === 302 && str_contains($upload['location'], 'theme.php') && is_file($root . '/assets/themes/png-runtime/assets/images/screenshot.png'), 'A PNG theme still installs through Admin');

// L2: Admin cannot choose the Sendmail program; the config.php program
// receives the complete message.
$mailPage = bts_request($site, '/admin/mail.php', $owner);
$csrf = bts_token($mailPage['body']);
bts_check(!str_contains($mailPage['body'], 'name="mail_sendmail_path"') && str_contains($mailPage['body'], htmlspecialchars($configSendmail, ENT_QUOTES, 'UTF-8')), 'Admin Mail shows the config.php Sendmail path read-only');
bts_request($site, '/admin/mail.php', $owner, ['csrf_token' => $csrf, 'mail_action' => 'save', 'mail_transport' => 'sendmail', 'mail_from_name' => 'Security Fixture', 'mail_from_email' => 'sender@example.test', 'mail_reply_to' => '', 'mail_smtp_host' => '', 'mail_smtp_port' => 587, 'mail_smtp_encryption' => 'tls', 'mail_smtp_username' => '', 'mail_smtp_password' => '', 'mail_sendmail_path' => $adminSendmail]);
bts_check($setting('mail_transport') === 'sendmail' && $setting('mail_sendmail_path') !== $adminSendmail, 'A submitted Sendmail path is not stored');
bts_request($site, '/admin/mail.php', $owner, ['csrf_token' => $csrf, 'mail_action' => 'test', 'test_recipient' => 'recipient@example.test']);
$configMessages = glob($mail . '/config-*.eml') ?: [];
$adminRuns = glob($mail . '/admin-*.argv') ?: [];
$testMessage = $configMessages ? bms_security_runtime_capture((string)end($configMessages)) : '';
bts_check($adminRuns === [], 'The Admin-submitted Sendmail program never runs');
bts_check(str_contains($testMessage, 'Subject: Bonumark Stream Test Email') && str_contains($testMessage, 'Bonumark Stream can send mail'), 'The config.php Sendmail program receives the complete test message');

// Migration 0029 deletes a path an earlier version stored in settings.
// Should one remain, it is neither shown nor used.
$insertSetting->execute(['mail_sendmail_path', $adminSendmail]);
$mailPage = bts_request($site, '/admin/mail.php', $owner);
bts_check(!str_contains($mailPage['body'], 'An earlier version saved') && !str_contains($mailPage['body'], htmlspecialchars($adminSendmail, ENT_QUOTES, 'UTF-8')), 'Admin Mail shows no notice for a stored Sendmail path');
bts_request($site, '/admin/mail.php', $owner, ['csrf_token' => bts_token($mailPage['body']), 'mail_action' => 'test', 'test_recipient' => 'recipient@example.test']);
bts_check((glob($mail . '/admin-*.argv') ?: []) === [], 'A legacy stored Sendmail path never runs');

// #49: the SMTP password is stored encrypted with a key derived from the
// security salt in config.php, and no export includes it. A password an
// earlier version stored without encryption keeps working and is
// encrypted when Mail reads it.
$legacySecret = 'legacy-smtp-' . bin2hex(random_bytes(8));
$insertSetting->execute(['mail_smtp_password', $legacySecret]);
$mailPage = bts_request($site, '/admin/mail.php', $owner);
$stored = (string)$setting('mail_smtp_password');
bts_check(str_starts_with($stored, 'bms-enc:v1:') && !str_contains($stored, $legacySecret), 'A plaintext SMTP password from an earlier version is encrypted when Admin Mail reads it');
bts_check(str_contains($mailPage['body'], 'A password is stored encrypted'), 'Admin Mail reports the SMTP password as stored encrypted');
require_once $root . '/_bonumark_stream/app/mail.php';
bts_check(function_exists('bms_mail_decrypt_secret') && bms_mail_decrypt_secret($stored) === $legacySecret, 'The encrypted legacy password decrypts to the original for the SMTP transport');
$freshSecret = 'fresh-smtp-' . bin2hex(random_bytes(8));
$mailForm = ['csrf_token' => bts_token($mailPage['body']), 'mail_action' => 'save', 'mail_transport' => 'sendmail', 'mail_from_name' => 'Security Fixture', 'mail_from_email' => 'sender@example.test', 'mail_reply_to' => '', 'mail_smtp_host' => 'smtp.example.test', 'mail_smtp_port' => 587, 'mail_smtp_encryption' => 'tls', 'mail_smtp_username' => 'fixture'];
bts_request($site, '/admin/mail.php', $owner, $mailForm + ['mail_smtp_password' => $freshSecret]);
$stored = (string)$setting('mail_smtp_password');
bts_check(str_starts_with($stored, 'bms-enc:v1:') && !str_contains($stored, $freshSecret) && bms_mail_decrypt_secret($stored) === $freshSecret, 'Saving a new SMTP password in Admin Mail stores it encrypted');
$exportPage = bts_request($site, '/admin/export.php', $owner);
foreach (['database', 'full'] as $kind) {
    $export = bts_request($site, '/admin/export.php', $owner, ['csrf_token' => bts_token($exportPage['body']), 'export_kind' => $kind]);
    $zipFile = $root . '/export-' . $kind . '.zip';
    file_put_contents($zipFile, $export['body']);
    $archive = new ZipArchive();
    $contents = '';
    if ($archive->open($zipFile) === true) {
        for ($index = 0; $index < $archive->numFiles; $index++) {
            $contents .= (string)$archive->getFromIndex($index);
        }
        $archive->close();
    }
    unlink($zipFile);
    bts_check($contents !== '' && str_contains($contents, 'mail_smtp_host') && !str_contains($contents, "'mail_smtp_password'") && !str_contains($contents, $freshSecret) && !str_contains($contents, substr($stored, 11, 40)), ucfirst($kind) . ' export never includes the SMTP password, encrypted or plain');
}
// A password encrypted with another security salt cannot be read. Admin
// Mail and System Check say so; nothing is sent with a wrong password.
$configPath = $root . '/_bonumark_stream/config.php';
file_put_contents($configPath, "<?php\nreturn " . var_export(['security_salt' => bin2hex(random_bytes(24))] + $config, true) . ";\n");
$mailPage = bts_request($site, '/admin/mail.php', $owner);
$checkPage = bts_request($site, '/admin/system-check.php', $owner);
bts_check(str_contains($mailPage['body'], 'Enter the SMTP password again.') && str_contains($checkPage['body'], 'SMTP password storage') && str_contains($checkPage['body'], 'cannot be decrypted'), 'A password encrypted with another security salt is reported in Admin Mail and System Check');
// Without a usable salt the password is not stored at all.
file_put_contents($configPath, "<?php\nreturn " . var_export(['security_salt' => 'too-short-salt'] + $config, true) . ";\n");
$mailPage = bts_request($site, '/admin/mail.php', $owner);
$before = (string)$setting('mail_smtp_password');
bts_request($site, '/admin/mail.php', $owner, ['csrf_token' => bts_token($mailPage['body'])] + $mailForm + ['mail_smtp_password' => 'weak-salt-secret']);
$after = bts_request($site, '/admin/mail.php', $owner);
bts_check((string)$setting('mail_smtp_password') === $before && str_contains($after['body'], 'The SMTP password was not saved.'), 'Without a security salt of 32+ characters a new SMTP password is refused, not stored in plain text');
file_put_contents($configPath, "<?php\nreturn " . var_export($config, true) . ";\n");
$checkPage = bts_request($site, '/admin/system-check.php', $owner);
bts_check(str_contains($checkPage['body'], 'The saved SMTP password is stored encrypted.'), 'System Check reports the encrypted password once the original salt is back');

// #57: verification emails carry an absolute link from the stored base URL.
foreach (['registration_mode' => 'open', 'registration_require_email_verification' => '1', 'registration_require_admin_approval' => '0', 'registration_honeypot_enabled' => '1'] as $key => $value) {
    $insertSetting->execute([$key, $value]);
}
$visitor = [];
$accountPage = bts_request($site, '/index.php?__bonumark_route=account', $visitor);
$before = glob($mail . '/config-*.eml') ?: [];
bts_request($site, '/index.php?__bonumark_route=account', $visitor, ['csrf_token' => bts_token($accountPage['body'], 'register'), 'action' => 'register', 'company_url' => '', 'username' => 'newreader', 'display_name' => 'New Reader', 'email' => 'reader@example.test', 'password' => 'Correct-Horse-Battery-57!', 'confirm_password' => 'Correct-Horse-Battery-57!']);
$newMessages = array_values(array_diff(glob($mail . '/config-*.eml') ?: [], $before));
$verification = $newMessages ? bms_security_runtime_capture($newMessages[0]) : '';
$verificationBody = stripos($verification, 'Content-Transfer-Encoding: quoted-printable') !== false ? quoted_printable_decode($verification) : $verification;
$verificationOk = preg_match('#' . preg_quote($base, '#') . '/account\.php\?action=verify&token=[a-f0-9]{64}#', $verificationBody) === 1;
bts_check($verificationOk, 'Verification email contains an absolute link from the stored base URL');
if (!$verificationOk) {
    fwrite(STDOUT, 'Captured verification message (' . count($newMessages) . " new):\n" . substr($verificationBody, 0, 1500) . "\n");
}

// Sendmail recipients that could be read as options or file paths are refused.
$unsafeVisitor = [];
$accountPage = bts_request($site, '/index.php?__bonumark_route=account', $unsafeVisitor);
$before = glob($mail . '/*.argv') ?: [];
bts_request($site, '/index.php?__bonumark_route=account', $unsafeVisitor, ['csrf_token' => bts_token($accountPage['body'], 'register'), 'action' => 'register', 'company_url' => '', 'username' => 'optionreader', 'display_name' => 'Option Reader', 'email' => '-oQ/tmp/x@example.test', 'password' => 'Correct-Horse-Battery-58!', 'confirm_password' => 'Correct-Horse-Battery-58!']);
$optionRuns = array_values(array_diff(glob($mail . '/*.argv') ?: [], $before));
$optionArgs = '';
foreach ($optionRuns as $run) {
    $optionArgs .= bms_security_runtime_capture($run);
}
// Addresses are lowercased before sending, so look for any option-shaped
// argument other than the -i flag core passes itself.
$optionShaped = array_filter(preg_split('/\R/', $optionArgs) ?: [], static fn(string $argument): bool => $argument !== '-i' && str_starts_with($argument, '-'));
bts_check($optionShaped === [], 'A registration email address shaped like a Sendmail option never reaches Sendmail');

// M1: rendered post and Profile Markdown carry no injected attribute.
$payload = '`" onmouseover="alert(1)` [a](/x%%CODE0%%) and `" data-stream-composer-mount data-stream-composer-endpoint="https://evil.example/` https://example.com/%%CODE1%%';
$pdo->prepare("INSERT INTO `{$prefix}posts` (author_id,title,slug,status,post_type,description,content_body,category,category_slug,date_published,created_at,updated_at,published_at) VALUES (?,?,?,?,?,?,?,?,?,UTC_DATE(),UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP())")
    ->execute([$ownerId, 'Escaping fixture', 'escaping-fixture', 'published', 'stream', 'Escaping fixture', $payload, 'Stream', 'stream']);
$pdo->prepare("INSERT INTO `{$prefix}user_profiles` (user_id,headline,about_markdown,location,now_text,cover_image_path,links_json,interests_json,featured_items_json,profile_photos_json,show_post_count,show_comment_count,show_member_since,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,1,1,1,UTC_TIMESTAMP(),UTC_TIMESTAMP())")
    ->execute([$ownerId, '', $payload, '', '', '', '[]', '[]', '[]', '[]']);
foreach (['Stream post' => '/index.php?__bonumark_route=stream&slug=escaping-fixture', 'Profile About' => '/index.php?__bonumark_route=profile&user=owner'] as $label => $path) {
    $page = bts_request($site, $path, $guest);
    $names = bms_security_runtime_attribute_names($page['body']);
    bts_check($page['status'] === 200 && str_contains($page['body'], 'onmouseover=&quot;alert(1)'), $label . ' renders the code span as text');
    bts_check(!in_array('onmouseover', $names, true) && !str_contains($page['body'], 'data-stream-composer-endpoint="https://evil.example/'), $label . ' Markdown produces no injected attribute');
}

if (bts_failed() && is_file($root . '/http.log')) {
    fwrite(STDERR, "HTTP server log:\n" . substr((string)file_get_contents($root . '/http.log'), -4000) . "\n");
}
bts_finish('Security hardening runtime test');
