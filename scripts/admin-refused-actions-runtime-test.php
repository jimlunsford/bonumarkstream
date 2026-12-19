<?php
/**
 * Refused Admin actions (Work 54): the owner sees why, and nothing is half
 * saved.
 *
 * One refused action on a page of each kind: a settings form (Mail, with a
 * password that cannot be encrypted), content actions (a new Page with a
 * slug in use, a bulk publish of a post that is gone), uploads (Upload
 * Media and the Media picker, with a file type that is not allowed),
 * Navigation (a Page already in the menu), accounts (a username in use, an
 * account that is not there), Upgrade (a ZIP that is not a release, and one
 * with an unsafe path, which must leave nothing in tmp/upgrades/pending/, and
 * which the command-line check must refuse without leaving its precheck
 * folder in the temporary directory) and Places (a coordinate out of range,
 * a missing name).
 * Each must show Bonumark's reason, not "Please try again.", and leave
 * every record as it was. A database error must keep the page's general
 * message, on a form and in a list of results (a bulk media action), and
 * reach the error log with its detail.
 *
 * Runs against a disposable install (scripts/fixtures/disposable-site.php).
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and
 * removed. Application files, sessions and the loopback HTTP server are
 * temporary.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

/** Every file under a folder, by relative path. */
function bms_refused_test_files(string $path): array
{
    if (!is_dir($path)) {
        return [];
    }
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)) as $file) {
        $files[] = substr($file->getPathname(), strlen($path) + 1);
    }
    sort($files);
    return $files;
}

$site = bts_site_start([
    'timezone' => 'America/Phoenix',
    'config' => ['site_name' => 'Refused Fixture', 'site_tagline' => 'Refused'],
]);
$prefix = bts_site($site)['prefix'];
$root = bts_site($site)['root'];

// The one fault double, in the temporary application only: the file
// mail-encrypt-fault makes the next SMTP password fail to encrypt, as
// OpenSSL failing would, with Bonumark's own message.
$mailPath = $root . '/_bonumark_stream/app/mail.php';
$mailSource = (string)file_get_contents($mailPath);
$encrypt = "function bms_mail_encrypt_secret(string \$plain): string\n{\n";
if (substr_count($mailSource, $encrypt) !== 1) {
    throw new RuntimeException('Cannot instrument SMTP password encryption.');
}
file_put_contents($mailPath, str_replace($encrypt, $encrypt . "    if (is_file(dirname(__DIR__) . '/mail-encrypt-fault') && unlink(dirname(__DIR__) . '/mail-encrypt-fault')) {\n        throw new RuntimeException('The SMTP password could not be encrypted.');\n    }\n", $mailSource));

require $root . '/_bonumark_stream/app/database.php';
$pdo = bms_db();
bts_expect(bts_site_answers($site), 'Isolated loopback server starts');
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

$login = bts_sign_in($site, 'owner');
bts_expect($login['response']['status'] === 302, 'Owner signs in through the real login');
$owner = $login['cookies'];
$token = bts_token(bts_request($site, '/admin/index.php', $owner)['body']);
$get = static fn(string $path): array => bts_request($site, $path, $owner);
$post = static fn(string $path, array $form, array $files = []): array => bts_request($site, $path, $owner, $form + ['csrf_token' => $token], ['files' => $files]);
$setting = static function (string $key) use ($pdo, $prefix): string {
    $statement = $pdo->prepare("SELECT setting_value FROM `{$prefix}settings` WHERE setting_key = ?");
    $statement->execute([$key]);
    return (string)$statement->fetchColumn();
};
$count = static fn(string $table): int => (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}{$table}`")->fetchColumn();
// Shows, and so clears, the notices a setup step left for the next page.
$settle = static fn() => $get('/admin/index.php');
// A refusal is shown as the reason in an error notice, without the
// general message and without false success.
$refused = static function (string $html, string $reason, string $success, string $label): void {
    bts_expect(str_contains($html, 'class="flash notice error"') && str_contains($html, htmlspecialchars($reason, ENT_QUOTES, 'UTF-8')), $label . ': the owner sees why: ' . $reason);
    bts_expect(!str_contains($html, 'Please try again.') && !str_contains($html, $success), $label . ': no general failure and no false success');
};

// A settings form: Mail. The new SMTP password cannot be encrypted, so
// none of the eight other values on the form may be saved.
$mailKeys = ['mail_transport', 'mail_from_name', 'mail_from_email', 'mail_reply_to', 'mail_smtp_host', 'mail_smtp_port', 'mail_smtp_encryption', 'mail_smtp_username', 'mail_smtp_password'];
$mailSnapshot = static fn(): array => array_combine($mailKeys, array_map($setting, $mailKeys));
$mailForm = ['mail_action' => 'save', 'mail_transport' => 'smtp', 'mail_from_name' => 'Refused Sender', 'mail_from_email' => 'sender@example.test', 'mail_reply_to' => 'reply@example.test',
    'mail_smtp_host' => 'smtp.example.test', 'mail_smtp_port' => '2525', 'mail_smtp_encryption' => 'tls', 'mail_smtp_username' => 'refused-user', 'mail_smtp_password' => 'refused-smtp-password',
    'current_password' => BTS_OWNER_PASSWORD];
$before = $mailSnapshot();
file_put_contents($root . '/_bonumark_stream/mail-encrypt-fault', 'on');
$response = $post('/admin/mail.php', $mailForm);
bts_expect($response['status'] === 302 && !is_file($root . '/_bonumark_stream/mail-encrypt-fault'), 'Mail: the refused save reached the encryption failure');
$refused($get('/admin/mail.php')['body'], 'The SMTP password could not be encrypted.', 'Mail settings saved.', 'Mail');
bts_expect($mailSnapshot() === $before, 'Mail: no mail setting changed');
$post('/admin/mail.php', $mailForm);
$saved = $mailSnapshot();
bts_expect($saved['mail_smtp_host'] === 'smtp.example.test' && str_starts_with($saved['mail_smtp_password'], 'bms-enc:v1:'), 'Mail: the same form saves once the password can be encrypted');
$settle();

// Content: publishing a draft Page whose slug a published Page uses, as
// records written before each status kept its own slugs can, and a bulk
// publish of a post that is no longer there.
$page = ['page_title' => 'Refused Page', 'page_slug' => 'refused-page', 'body_markdown' => 'A page body.', 'page_submit_action' => 'publish'];
bts_expect($post('/admin/page-new.php', $page)['status'] === 302
    && $post('/admin/page-new.php', array_replace($page, ['page_title' => 'Refused Draft', 'page_slug' => 'refused-draft', 'page_submit_action' => 'draft']))['status'] === 302
    && $post('/admin/page-new.php', array_replace($page, ['page_title' => 'Refused Live', 'page_slug' => 'refused-live']))['status'] === 302, 'Content: Pages are created');
$settle();
$pdo->exec("UPDATE `{$prefix}posts` SET slug = 'refused-draft', markdown_path = 'content/pages/published/refused-draft.md' WHERE slug = 'refused-live' AND post_type = 'page'");
$pageRows = static fn(): array => $pdo->query("SELECT * FROM `{$prefix}posts` ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$before = $pageRows();
$posts = $count('posts');
$response = $post('/admin/page-publish.php', ['file' => 'refused-draft.md']);
bts_expect($response['status'] === 302 && str_ends_with($response['location'], '/admin/pages.php'), 'Publish Page: the refused publish returns to Pages');
$refused($get('/admin/pages.php')['body'], 'A published page already uses this slug.', 'Page published.', 'Publish Page');
bts_expect($pageRows() === $before, 'Publish Page: neither Page changed');
$response = $post('/admin/content.php?status=draft', ['bulk_action' => 'publish', 'selected' => ['draft|refused-missing.md']]);
$html = $get('/admin/content.php?status=draft')['body'];
bts_expect($response['status'] === 302 && str_contains($html, 'Nothing changed. 1 selected item could not be changed. Draft or scheduled post not found.'), 'Bulk publish: the owner sees which item failed and why');
bts_expect($count('posts') === $posts && !str_contains($html, 'Select stream posts first'), 'Bulk publish: nothing changed and the notice does not blame the selection');

// Content: unpublishing a published Page whose slug a draft Page uses, and
// publishing and unpublishing a Stream Post whose slug a post of the other
// status uses. A refused Stream unpublish still keeps the published post as
// a revision, as it always has; a refused Page unpublish keeps none.
$pdo->exec("UPDATE `{$prefix}posts` SET slug = 'refused-live', markdown_path = 'content/pages/published/refused-live.md' WHERE slug = 'refused-draft' AND post_type = 'page' AND status = 'published'");
$pdo->exec("UPDATE `{$prefix}posts` SET slug = 'refused-live', markdown_path = 'content/pages/drafts/refused-live.md' WHERE slug = 'refused-draft' AND post_type = 'page' AND status = 'draft'");
$before = $pageRows();
$revisions = $count('revisions');
$response = $post('/admin/page-unpublish.php', ['file' => 'refused-live.md']);
bts_expect($response['status'] === 302 && str_ends_with($response['location'], '/admin/pages.php'), 'Unpublish Page: the refused unpublish returns to Pages');
$refused($get('/admin/pages.php')['body'], 'A draft page already uses this slug.', 'Moved page', 'Unpublish Page');
bts_expect($pageRows() === $before && $count('revisions') === $revisions, 'Unpublish Page: neither Page changed and no revision was kept');
foreach (['published', 'drafts'] as $section) {
    bms_upsert_database_content(['slug' => 'refused-post', 'title' => 'Refused ' . $section, 'description' => '', 'body' => 'A ' . $section . ' post.', 'date' => '2026-01-01', 'stream_created_at' => '2026-01-01 08:00:00'], $section, 'refused-post.md', (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username = 'owner'")->fetchColumn());
}
$settle();
$before = $pageRows();
$response = $post('/admin/publish.php', ['file' => 'refused-post.md']);
$refused($get('/admin/content.php?status=draft')['body'], 'A published stream post already uses this slug.', 'The stream post is live.', 'Publish');
bts_expect($response['status'] === 302 && $pageRows() === $before && $count('revisions') === $revisions, 'Publish: neither post changed');
$response = $post('/admin/unpublish.php', ['file' => 'refused-post.md']);
$refused($get('/admin/content.php?status=published')['body'], 'A draft with this slug already exists. Delete or rename the draft first.', 'The public stream post was removed.', 'Unpublish');
bts_expect($response['status'] === 302 && $pageRows() === $before && $count('revisions') === $revisions + 1, 'Unpublish: neither post changed, and the published post was kept as a revision');

// Uploads: a file type Bonumark does not accept, through Upload Media
// and through the editor's Media picker.
$mediaFiles = bms_refused_test_files($root . '/media');
$mediaRows = $count('media');
$upload = ['media_file' => ['refused.exe', 'application/octet-stream', 'MZ not a media file']];
$response = $post('/admin/media-upload.php', ['alt_text' => '', 'caption' => ''], $upload);
bts_expect($response['status'] === 422, 'Upload Media: the refused upload answers 422');
bts_expect(str_contains($response['body'], 'Media upload failed. Unsupported media type. Allowed formats:') && !str_contains($response['body'], 'Please try again.'), 'Upload Media: the owner sees why');
$response = $post('/admin/media-picker.php', ['action' => 'upload', 'alt_text' => '', 'caption' => ''], $upload);
$json = json_decode($response['body'], true);
bts_expect($response['status'] === 400 && is_array($json) && ($json['ok'] ?? true) === false && str_starts_with((string)($json['message'] ?? ''), 'Unsupported media type. Allowed formats:'), 'Media picker: the owner sees why');
bts_expect($count('media') === $mediaRows && bms_refused_test_files($root . '/media') === $mediaFiles, 'Uploads: no media record and no file was saved');

// Navigation: a Page that is already in the menu.
bts_expect($post('/admin/navigation.php', ['nav_action' => 'add_page', 'page_slug' => 'refused-page', 'primary_navigation_enabled' => '1'])['status'] === 302, 'Navigation: the Page is added once');
$settle();
$menu = $setting('primary_navigation');
$response = $post('/admin/navigation.php', ['nav_action' => 'add_page', 'page_slug' => 'refused-page', 'primary_navigation_enabled' => '1']);
$refused($response['body'], 'That page is already in the menu.', 'Page added to navigation.', 'Navigation');
bts_expect($setting('primary_navigation') === $menu && substr_count($menu, '/refused-page/') === 1, 'Navigation: the menu still has the Page once');

// Accounts: a username in use, and an account that is not there.
$users = $pdo->query("SELECT id, username, status FROM `{$prefix}users` ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$response = $post('/admin/user-new.php', ['new_commenter_username' => 'owner', 'new_commenter_display_name' => 'Second Owner', 'new_commenter_email' => 'second@example.test', 'new_commenter_password' => 'Kestrel-Harbor-Lantern-48']);
$refused($response['body'], 'That username is already taken.', 'Commenter account created.', 'Add Commenter');
$response = $post('/admin/users.php', ['action' => 'approve', 'user_id' => '999999']);
$refused($get('/admin/users.php')['body'], 'Account was not found.', 'Account status changed', 'Accounts');
bts_expect($pdo->query("SELECT id, username, status FROM `{$prefix}users` ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) === $users, 'Accounts: no account was added or changed');

// Upgrade: a ZIP that is not a Bonumark Stream release.
$zipPath = $root . '/not-a-release.zip';
$zip = new ZipArchive();
$zip->open($zipPath, ZipArchive::CREATE);
$zip->addFromString('readme.txt', 'Not a Bonumark Stream release.');
$zip->close();
$upgradeFiles = bms_refused_test_files($root . '/_bonumark_stream/tmp');
$history = $count('upgrade_history');
$version = (string)file_get_contents($root . '/_bonumark_stream/VERSION');
$response = $post('/admin/upgrade.php', [], ['upgrade_zip' => ['not-a-release.zip', 'application/zip', (string)file_get_contents($zipPath)]]);
$html = $get('/admin/upgrade.php')['body'];
bts_expect($response['status'] === 302, 'Upgrade: the refused package redirects to Upgrade');
$refused($html, 'This does not look like a Bonumark Stream release package.', 'Upgrade package checked.', 'Upgrade');
bts_expect(!str_contains($html, 'name="confirm_upgrade"') && $count('upgrade_history') === $history && (string)file_get_contents($root . '/_bonumark_stream/VERSION') === $version, 'Upgrade: nothing is staged, run or recorded');
bts_expect(array_values(array_filter(bms_refused_test_files($root . '/_bonumark_stream/tmp'), static fn(string $file): bool => str_starts_with($file, 'upgrades/'))) === array_values(array_filter($upgradeFiles, static fn(string $file): bool => str_starts_with($file, 'upgrades/'))), 'Upgrade: the refused package leaves no file behind');

// Upgrade: a ZIP whose entries the safe extraction refuses. The uploaded
// ZIP must not stay in pending/, and the precheck folder must go too.
$zipPath = $root . '/unsafe-paths.zip';
$zip = new ZipArchive();
$zip->open($zipPath, ZipArchive::CREATE);
$zip->addFromString('bonumark-stream/VERSION', '9.9.9');
$zip->addFromString('../escape.txt', 'Outside the precheck folder.');
$zip->close();
$response = $post('/admin/upgrade.php', [], ['upgrade_zip' => ['unsafe-paths.zip', 'application/zip', (string)file_get_contents($zipPath)]]);
$html = $get('/admin/upgrade.php')['body'];
bts_expect($response['status'] === 302, 'Upgrade, unsafe package: the refused package redirects to Upgrade');
$refused($html, 'Unsafe ZIP package path detected.', 'Upgrade package checked.', 'Upgrade, unsafe package');
bts_expect(is_dir($root . '/_bonumark_stream/tmp/upgrades/pending') && bms_refused_test_files($root . '/_bonumark_stream/tmp/upgrades/pending') === [], 'Upgrade, unsafe package: nothing is left in pending/');
bts_expect((glob($root . '/_bonumark_stream/tmp/upgrades/precheck-*') ?: []) === [] && !is_file($root . '/_bonumark_stream/tmp/upgrades/escape.txt'), 'Upgrade, unsafe package: no precheck folder or extracted file is left');
bts_expect(!str_contains($html, 'name="confirm_upgrade"') && $count('upgrade_history') === $history && (string)file_get_contents($root . '/_bonumark_stream/VERSION') === $version, 'Upgrade, unsafe package: nothing is staged, run or recorded');

// The command-line check, scripts/deploy-update.php --check, refuses the
// same ZIP. It must leave no precheck folder in the temporary directory,
// here a private one; the ZIP is the owner's own file and stays.
$cliTemp = $root . '/cli-temp';
mkdir($cliTemp, 0700);
$isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
$cliCode = bts_command(array_merge([PHP_BINARY, '-d', 'sys_temp_dir=' . $cliTemp, $root . '/scripts/deploy-update.php', '--check'], $isRoot ? ['--allow-root'] : [], [$zipPath]), $root . '/cli.log', 900, null, $root)['status'];
$cliOutput = (string)file_get_contents($root . '/cli.log');
bts_expect($cliCode === 1 && str_contains($cliOutput, 'Upgrade precheck failed: Unsafe ZIP package path detected.'), 'Command-line check, unsafe package: refused with the reason');
bts_expect((glob($cliTemp . '/*') ?: []) === [] && is_file($zipPath), 'Command-line check, unsafe package: no precheck folder is left, and the ZIP stays');
bts_expect($count('upgrade_history') === $history && (string)file_get_contents($root . '/_bonumark_stream/VERSION') === $version, 'Command-line check, unsafe package: nothing is run or recorded');

// Places: a coordinate out of range and a missing name are validation
// messages (InvalidArgumentException), shown like any other refusal; the
// form keeps what was entered, and the editor's endpoint answers 422.
$places = $count('places');
$response = $post('/admin/place-edit.php', ['name' => 'Refused Range', 'category' => 'other', 'latitude' => '95', 'longitude' => '-112.0740', 'default_display_mode' => 'exact']);
$refused($response['body'], 'The latitude is outside the valid range.', 'Place saved.', 'Place');
bts_expect(str_contains($response['body'], 'value="Refused Range"') && $count('places') === $places, 'Place: no place is saved and the form keeps what was entered');
$response = $post('/admin/places-save.php', ['name' => '', 'latitude' => '33.4484', 'longitude' => '-112.0740']);
$json = json_decode($response['body'], true);
bts_expect($response['status'] === 422 && is_array($json) && ($json['ok'] ?? true) === false && ($json['message'] ?? '') === 'Place name is required.' && $count('places') === $places, 'Places in the editor: a refused place answers 422 with the reason and saves nothing');

// A database error keeps the page's general message; its detail goes to
// the error log, not to the owner.
clearstatcache(true, $root . '/http.log');
$logOffset = (int)filesize($root . '/http.log');
$places = $count('places');
$pdo->exec("ALTER TABLE `{$prefix}places` RENAME COLUMN `locality` TO `refused_unavailable_column`");
try {
    $response = $post('/admin/place-edit.php', ['name' => 'Refused Place', 'category' => 'other', 'latitude' => '33.4484', 'longitude' => '-112.0740', 'default_display_mode' => 'exact']);
} finally {
    $pdo->exec("ALTER TABLE `{$prefix}places` RENAME COLUMN `refused_unavailable_column` TO `locality`");
}
$log = substr((string)file_get_contents($root . '/http.log'), $logOffset);
bts_expect(str_contains($response['body'], 'The place could not be saved. Please try again.') && !str_contains($response['body'], 'SQLSTATE') && !str_contains($response['body'], 'Unknown column') && !str_contains($response['body'], 'refused_unavailable_column'), 'A database error shows the general message, not its detail');
bts_expect(str_contains($log, 'Bonumark Stream admin error [place-edit]') && str_contains($log, 'SQLSTATE') && str_contains($log, 'locality'), 'A database error reaches the error log with its detail');
bts_expect($count('places') === $places, 'A database error saves no place');

// A result list follows the same rule: a media item that a database
// error stopped is reported with a general reason, and the error log
// keeps the detail.
$ownerId = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username = 'owner'")->fetchColumn();
$pdo->prepare("INSERT INTO `{$prefix}media` (filename, original_filename, public_path, mime_type, file_size, uploaded_by, created_at, updated_at) VALUES ('refused-bulk.png', 'refused-bulk.png', 'media/refused-bulk.png', 'image/png', 1, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())")->execute([$ownerId]);
$mediaId = (int)$pdo->lastInsertId();
clearstatcache(true, $root . '/http.log');
$logOffset = (int)filesize($root . '/http.log');
$pdo->exec("ALTER TABLE `{$prefix}media` RENAME COLUMN `trashed_by` TO `refused_unavailable_column`");
try {
    $response = $post('/admin/media.php', ['bulk_action' => 'trash', 'media_ids' => [$mediaId]]);
} finally {
    $pdo->exec("ALTER TABLE `{$prefix}media` RENAME COLUMN `refused_unavailable_column` TO `trashed_by`");
}
$html = $get('/admin/media.php')['body'];
$log = substr((string)file_get_contents($root . '/http.log'), $logOffset);
bts_expect($response['status'] === 302 && str_contains($html, '1 media item(s) could not be processed. An error on this site stopped the change. The server error log has the detail.') && !str_contains($html, 'SQLSTATE') && !str_contains($html, 'Unknown column') && !str_contains($html, 'refused_unavailable_column'), 'A media item a database error stopped is reported with a general reason, not its detail');
bts_expect(str_contains($log, 'Bonumark Stream admin error [media-bulk-action]') && str_contains($log, 'SQLSTATE') && str_contains($log, 'trashed_by'), 'The media database error reaches the error log with its detail');
bts_expect($pdo->query("SELECT trashed_at FROM `{$prefix}media` WHERE id = " . $mediaId)->fetchColumn() === null, 'The media item a database error stopped is not trashed');

bts_finish('Refused Admin actions runtime regression');
