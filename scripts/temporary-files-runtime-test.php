<?php
/**
 * Abandoned temporary files regression test (Work 51).
 *
 * A disposable install holds what Import, Upgrade, and Export leave behind:
 * import previews in the database, with their items and media rows, the
 * media they staged, preview files earlier versions wrote, uploaded upgrade
 * packages and the folders of upgrade checks and installs, and unfinished
 * exports, including the temporary file a Profile export writes its ZIP to.
 * Some are two days old, some were just written. Opening Admin →
 * Import, opening Admin → Upgrade, and running the scheduled tasks each
 * remove the old ones and keep the rest:
 *
 * - a fresh preview, and staged media it uses even when that media is old,
 * - upgrade backups, the import folder, and names Bonumark did not give,
 * - everything a symbolic link points at.
 *
 * The files earlier versions kept rate limits in, tmp/login-attempts.json,
 * tmp/registration-attempts.json and tmp/share-target-rate-limits.json, are
 * removed whatever their age, and the installer's setup key file stays.
 *
 * While an upgrade waits for recovery, its package and folders stay. Signing
 * out removes the session's import preview and its staged media at once, and
 * a real import continues normally after a sweep.
 *
 * BMS_TEMPORARY_FILES_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit. Requires BMS_DB_HOST,
 * BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and BMS_DB_DANGER_RESET=1. Only
 * random bms_t* tables and temporary folders are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_TEMPORARY_FILES_TEST_SOURCE') ?: dirname(__DIR__);
$outside = sys_get_temp_dir() . '/bms-temporary-files-outside-' . bin2hex(random_bytes(4));

/** Write a file, or a folder holding one file, and date it $age seconds ago. */
function tempfiles_plant(string $path, int $age, bool $folder = false): void
{
    $time = time() - $age;
    if ($folder) {
        @mkdir($path, 0700, true);
        file_put_contents($path . '/staged.bin', 'staged');
        touch($path . '/staged.bin', $time);
        touch($path, $time);
        return;
    }
    @mkdir(dirname($path), 0700, true);
    file_put_contents($path, 'temporary');
    touch($path, $time);
}

/**
 * Plant one of every kind of temporary file in the site and return the paths
 * that must go and the paths that must stay, relative to the private folder.
 *
 * @return array{remove:list<string>,keep:list<string>}
 */
function tempfiles_plant_all(string $site, string $outside): array
{
    $private = bts_site($site)['root'] . '/_bonumark_stream';
    $old = 2 * 86400;
    $liveToken = str_repeat('b', 24);
    $staleToken = str_repeat('5', 24);
    $remove = [
        'import-staging/previews/' . str_repeat('c', 32) . '.json' => false,
        'import-staging/' . str_repeat('d', 24) => true,
        'import-staging/' . $staleToken => true,
        'tmp/upgrades/pending/' . str_repeat('e', 32) . '.zip' => false,
        'tmp/upgrades/precheck-' . str_repeat('f', 32) => true,
        'tmp/upgrades/20261101-101010-0a1b2c3d' => true,
        'tmp/exports/export-AbC123' => false,
        'tmp/exports/export-AbC123.xYz789' => false,
        'tmp/static-site-exports/export-' . str_repeat('9', 24) => true,
        'tmp/profile-exports/bonumark-profile-owner-20261101-101010.zip' => false,
        // The temporary file a Profile export's ZIP is written to.
        'tmp/profile-exports/bonumark-profile-owner-20261101-101010.zip.s73i9m' => false,
    ];
    $keep = [
        'import-staging/' . str_repeat('1', 24) => [true, 60],
        'tmp/upgrades/pending/' . str_repeat('2', 32) . '.zip' => [false, 60],
        'tmp/exports/export-Fresh1' => [false, 60],
        'tmp/profile-exports/bonumark-profile-owner-20261203-101010.zip.Fr3sh9' => [false, 60],
        'tmp/profile-exports/bonumark-profile-owner-20261101-101010.zip.notes' => [false, $old],
        'import-staging/' . $liveToken => [true, $old],
        'tmp/static-site-exports/current' => [true, $old],
        'tmp/upgrades/notes.txt' => [false, $old],
        'backups/upgrades/20261101-101010' => [true, $old],
        'imports/old-export.zip' => [false, $old],
    ];
    foreach ($remove as $path => $folder) {
        tempfiles_plant($private . '/' . $path, $old, $folder);
    }
    foreach ($keep as $path => [$folder, $age]) {
        tempfiles_plant($private . '/' . $path, $age, $folder);
    }
    // A preview in use, last used a minute ago, whose staged media is old,
    // and a preview nobody has used for two days, with its rows and media.
    tempfiles_plant_preview($site, str_repeat('a', 32), 60, $liveToken);
    tempfiles_plant_preview($site, str_repeat('6', 32), $old, $staleToken);
    // A preview file an earlier version wrote a minute ago is never used
    // again; it no longer keeps the media it names.
    $legacy = $private . '/import-staging/previews/' . str_repeat('8', 32) . '.json';
    file_put_contents($legacy, json_encode(['token' => str_repeat('8', 32), 'items' => [['body' => '![Photo](bms-import-media://' . str_repeat('d', 24) . '/photo.jpg)']]], JSON_UNESCAPED_SLASHES));
    touch($legacy, time() - 60);
    // A symbolic link to old files elsewhere, under a staging name.
    tempfiles_plant($outside, $old, true);
    @symlink($outside, $private . '/import-staging/' . str_repeat('7', 24));
    // The files earlier versions kept rate limits in go whatever their age,
    // where the shared rate limit store has replaced them. The installer's
    // setup key limit, which works before the database exists, keeps its file.
    $limitFiles = [];
    if (is_file($private . '/app/throttle.php')) {
        $limitFiles = ['tmp/login-attempts.json', 'tmp/registration-attempts.json', 'tmp/share-target-rate-limits.json'];
        foreach ($limitFiles as $path) {
            tempfiles_plant($private . '/' . $path, 60);
        }
        tempfiles_plant($private . '/tmp/setup-key-attempts.json', $old);
    }
    return [
        'remove' => array_merge(array_keys($remove), $limitFiles),
        'keep' => array_merge(array_keys($keep), ['import-staging/previews/' . str_repeat('8', 32) . '.json', 'import-staging/' . str_repeat('7', 24)], $limitFiles === [] ? [] : ['tmp/setup-key-attempts.json']),
    ];
}

/**
 * A preview in the database, last used $age seconds ago, with two items and
 * one media library file, whose files are staged under $token.
 */
function tempfiles_plant_preview(string $site, string $previewToken, int $age, string $token): void
{
    $prefix = bts_site($site)['prefix'];
    $pdo = bts_pdo();
    $when = gmdate('Y-m-d H:i:s', time() - $age);
    $details = json_encode(['staging_tokens' => [$token], 'media_library' => ['token' => $token]], JSON_UNESCAPED_SLASHES);
    $pdo->prepare('INSERT INTO `' . $prefix . "import_previews` (token, user_id, format_version, state, filename, importer, item_count, media_count, details_json, created_at, updated_at) VALUES (?, 1, 1, 'ready', 'planted.zip', 'Bonumark Stream Export', 2, 1, ?, ?, ?)")
        ->execute([$previewToken, $details, $when, $when]);
    $id = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO `' . $prefix . "import_preview_items` (preview_id, position, slug, label, item_json) VALUES (?, 1, 'one', 'One', '{}'), (?, 2, 'two', 'Two', '{}')")->execute([$id, $id]);
    $pdo->prepare('INSERT INTO `' . $prefix . "import_preview_media` (preview_id, position, public_path, item_json) VALUES (?, 1, 'media/2026/01/photo.jpg', '{}')")->execute([$id]);
}

/** The previews in the database, by token, with how many item and media rows each has. */
function tempfiles_previews(string $site): array
{
    $prefix = bts_site($site)['prefix'];
    $previews = [];
    foreach (bts_pdo()->query('SELECT p.token, (SELECT COUNT(*) FROM `' . $prefix . 'import_preview_items` i WHERE i.preview_id = p.id) AS items, (SELECT COUNT(*) FROM `' . $prefix . 'import_preview_media` m WHERE m.preview_id = p.id) AS media FROM `' . $prefix . 'import_previews` p')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $previews[(string)$row['token']] = [(int)$row['items'], (int)$row['media']];
    }
    $orphans = (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . $prefix . 'import_preview_items` i LEFT JOIN `' . $prefix . 'import_previews` p ON p.id = i.preview_id WHERE p.id IS NULL')->fetchColumn()
        + (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . $prefix . 'import_preview_media` m LEFT JOIN `' . $prefix . 'import_previews` p ON p.id = m.preview_id WHERE p.id IS NULL')->fetchColumn();
    return ['previews' => $previews, 'orphans' => $orphans];
}

/** Check the planted files after one sweep. */
function tempfiles_check(string $site, string $outside, array $planted, string $label): void
{
    $private = bts_site($site)['root'] . '/_bonumark_stream';
    $previews = tempfiles_previews($site);
    bts_check($previews['previews'] === [str_repeat('a', 32) => [2, 1]] && $previews['orphans'] === 0, $label . ' removes the preview unused for two days with its item and media rows, and keeps the preview in use (' . json_encode($previews) . ')');
    $left = array_values(array_filter($planted['remove'], static fn(string $path): bool => file_exists($private . '/' . $path) || is_link($private . '/' . $path)));
    $gone = array_values(array_filter($planted['keep'], static fn(string $path): bool => !file_exists($private . '/' . $path) && !is_link($private . '/' . $path)));
    bts_check($left === [], $label . ' removes abandoned previews, staged media, upgrade packages and folders, unfinished exports, and the rate limit files of earlier versions' . ($left === [] ? '' : ' (left: ' . implode(', ', $left) . ')'));
    bts_check($gone === [], $label . ' keeps fresh files, media a live preview uses, upgrade backups, the import folder, the setup key\'s limit file, and other names' . ($gone === [] ? '' : ' (removed: ' . implode(', ', $gone) . ')'));
    bts_check(is_file($outside . '/staged.bin'), $label . ' never follows a symbolic link');
}

/** Remove what tempfiles_plant_all() left, so the next round starts clean. */
function tempfiles_reset(string $site, string $outside): void
{
    $private = bts_site($site)['root'] . '/_bonumark_stream';
    if (is_link($private . '/import-staging/' . str_repeat('7', 24))) {
        unlink($private . '/import-staging/' . str_repeat('7', 24));
    }
    foreach (['import-staging', 'tmp/upgrades', 'tmp/exports', 'tmp/static-site-exports', 'tmp/profile-exports', 'backups/upgrades', 'imports'] as $folder) {
        bts_remove_tree($private . '/' . $folder);
    }
    bts_remove_tree($outside);
    $prefix = bts_site($site)['prefix'];
    foreach (['import_preview_items', 'import_preview_media', 'import_previews'] as $table) {
        bts_pdo()->exec('DELETE FROM `' . $prefix . $table . '`');
    }
}

bts_section('Admin → Import, Admin → Upgrade, and the scheduler', static function () use ($source, $outside): void {
    $site = bts_site_start(['source' => $source]);
    $owner = bts_login($site);

    $planted = tempfiles_plant_all($site, $outside);
    $import = bts_request($site, '/admin/import.php', $owner);
    bts_check($import['status'] === 200, 'Admin → Import opens');
    tempfiles_check($site, $outside, $planted, 'Opening Admin → Import');
    tempfiles_reset($site, $outside);

    $planted = tempfiles_plant_all($site, $outside);
    $upgrade = bts_request($site, '/admin/upgrade.php', $owner);
    bts_check($upgrade['status'] === 200, 'Admin → Upgrade opens');
    tempfiles_check($site, $outside, $planted, 'Opening Admin → Upgrade');
    tempfiles_reset($site, $outside);

    $planted = tempfiles_plant_all($site, $outside);
    $run = bts_capture([PHP_BINARY, bts_site($site)['root'] . '/scripts/run-scheduled-tasks.php'], null, 120, null, bts_site($site)['root']);
    bts_check($run['status'] === 0, 'The scheduled tasks run from server cron (' . trim($run['stdout'] . ' ' . $run['stderr']) . ')');
    tempfiles_check($site, $outside, $planted, 'Running the scheduled tasks');
    $history = (string)bts_pdo()->query('SELECT details FROM `' . bts_site($site)['prefix'] . 'scheduled_task_runs` ORDER BY id DESC LIMIT 1')->fetchColumn();
    bts_check(str_contains($history, 'abandoned temporary'), 'Scheduled Tasks history reports the removal (' . $history . ')');
    tempfiles_reset($site, $outside);

    // While an upgrade waits for recovery, nothing of it is removed.
    file_put_contents(bts_site($site)['root'] . '/_bonumark_stream/data/upgrade-recovery.json', json_encode(['status' => 'recovery_required', 'phase' => 'database_migration', 'from_version' => '0.8.7', 'to_version' => '0.8.8', 'started_at' => gmdate('c')]));
    $planted = tempfiles_plant_all($site, $outside);
    bts_request($site, '/admin/import.php', $owner);
    $private = bts_site($site)['root'] . '/_bonumark_stream';
    $upgradeFiles = array_values(array_filter($planted['remove'], static fn(string $path): bool => str_starts_with($path, 'tmp/upgrades/')));
    $kept = array_values(array_filter($upgradeFiles, static fn(string $path): bool => file_exists($private . '/' . $path)));
    bts_check($kept === $upgradeFiles, 'While an upgrade waits for recovery, its old package and folders stay (' . count($kept) . ' of ' . count($upgradeFiles) . ')');
    bts_check(!file_exists($private . '/import-staging/previews/' . str_repeat('c', 32) . '.json') && !isset(tempfiles_previews($site)['previews'][str_repeat('6', 32)]), 'Abandoned import previews are still removed then');
    unlink($private . '/data/upgrade-recovery.json');
    tempfiles_reset($site, $outside);
    bts_site_stop($site);
});

bts_section('Sign-out and an import in progress', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $private = bts_site($site)['root'] . '/_bonumark_stream';
    $owner = bts_login($site);

    // A Twitter/X archive with one image stages that image with the preview.
    $zipPath = tempnam(sys_get_temp_dir(), 'bms-tempfiles-');
    $zip = new ZipArchive();
    $zip->open($zipPath, ZipArchive::OVERWRITE);
    $zip->addFromString('data/tweets.js', 'window.YTD.tweets.part0 = ' . json_encode([['tweet' => ['id_str' => '1700000000000000001', 'created_at' => 'Wed Oct 10 20:19:24 +0000 2018', 'full_text' => 'A photo from the archive.']]]) . ';');
    $image = imagecreatetruecolor(4, 4);
    ob_start();
    imagepng($image);
    $zip->addFromString('data/tweets_media/1700000000000000001-photo.png', (string)ob_get_clean());
    $zip->close();
    $archive = (string)file_get_contents($zipPath);
    unlink($zipPath);

    $upload = static function (array &$cookies) use ($site, $archive): array {
        $page = bts_request($site, '/admin/import.php', $cookies);
        bts_request($site, '/admin/import.php', $cookies, ['csrf_token' => bts_token($page['body']), 'import_action' => 'preview'], ['files' => ['import_file' => ['twitter.zip', 'application/zip', $archive]]]);
        return bts_request($site, '/admin/import.php', $cookies);
    };
    $previews = static fn(): array => array_keys(tempfiles_previews($site)['previews']);
    $staged = static fn(): array => array_values(array_filter(glob($private . '/import-staging/*') ?: [], static fn(string $path): bool => preg_match('/\/[a-f0-9]{24}$/', $path) === 1));

    $preview = $upload($owner);
    bts_check(str_contains($preview['body'], 'name="preview_token"') && count($previews()) === 1 && count($staged()) === 1, 'An import preview stages its file and media (' . count($previews()) . ' preview, ' . count($staged()) . ' staged folder)');

    // The preview is in use: a sweep a day later for its old media keeps it.
    foreach ($staged() as $folder) {
        foreach (glob($folder . '/*') ?: [] as $file) {
            touch($file, time() - 3 * 86400);
        }
        touch($folder, time() - 3 * 86400);
    }
    $again = bts_request($site, '/admin/import.php', $owner);
    bts_check(str_contains($again['body'], 'name="preview_token"') && count($staged()) === 1, 'A sweep keeps the preview in use and the media it staged, however old');
    preg_match('/name="preview_token"\s+value="([^"]+)"/', $again['body'], $match);
    $result = bts_request($site, '/admin/import.php', $owner, ['csrf_token' => bts_token($again['body']), 'import_action' => 'import', 'preview_token' => html_entity_decode($match[1] ?? '', ENT_QUOTES, 'UTF-8'),
        'target_status' => 'published', 'duplicate_policy' => 'skip', 'media_policy' => 'import', 'preserve_dates' => '1', 'range_start' => '1', 'batch_size' => '0']);
    $post = bts_row($site, 'posts', 'slug = ?', ['twitter-x-1700000000000000001']);
    bts_check($result['status'] === 302 && str_contains((string)($post['content_body'] ?? ''), '/media/'), 'The import then completes with its staged image');

    // A new preview, then sign-out.
    $preview = $upload($owner);
    bts_check(count($previews()) === 1 && count($staged()) === 1, 'A second preview stages its file and media');
    $logoutPage = bts_request($site, '/admin/logout.php', $owner);
    $logout = bts_request($site, '/admin/logout.php', $owner, ['csrf_token' => bts_token($logoutPage['body'])]);
    bts_check($logout['status'] === 302, 'The owner signs out');
    bts_check($previews() === [] && $staged() === [], 'Signing out removes the import preview and the media it staged (' . count($previews()) . ' preview, ' . count($staged()) . ' staged folder left)');
    bts_site_stop($site);
});

bts_remove_tree($outside);
bts_finish('Temporary files test');
