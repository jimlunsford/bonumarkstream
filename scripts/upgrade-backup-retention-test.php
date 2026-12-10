<?php
/**
 * Upgrade backups are kept to the newest three: regression test (Work 55B).
 *
 * A disposable install holds upgrade backups from several past upgrades in
 * _bonumark_stream/backups/upgrades/, with other files and folders next to
 * them. Finishing an upgrade, the step Admin > Upgrade, the owner-run helper,
 * and scripts/run-migrations.php --run share, keeps the three newest
 * backups and removes older ones, and says so. It always keeps the backup of
 * the upgrade that just ran and the backup an interrupted upgrade's recovery
 * names, even when they are older. Folders it did not name, files, and
 * symbolic links there are left alone, a symbolic link inside a removed
 * backup is never followed, and nothing is removed while the recovery
 * marker cannot be read.
 *
 * Each backup gets a folder of its own (Work 59A, L40). A release package
 * of the tree, numbered 99.0.0, is installed with the site's own upgrader
 * while a backup made earlier in the same second already holds the folder
 * named for that second: the upgrade's backup lands in a new folder, the
 * earlier one is unchanged, and finishing keeps the newest three, both of
 * that second among them. The backup just made is kept even when three
 * newer ones exist.
 *
 * BMS_BACKUP_RETENTION_TEST_SOURCE optionally selects the application tree
 * to test, for example a checkout of an earlier commit. Requires
 * BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
require_once __DIR__ . '/fixtures/export-ignore.php';
bts_require_database();

$source = (string)getenv('BMS_BACKUP_RETENTION_TEST_SOURCE') ?: dirname(__DIR__);
$outside = sys_get_temp_dir() . '/bms-retention-outside-' . bin2hex(random_bytes(4));
$work = sys_get_temp_dir() . '/bms-retention-package-' . bin2hex(random_bytes(4));

/** Create a backup folder with a file and a nested folder, as an upgrade leaves one. */
function br_backup(string $upgrades, string $name): void
{
    mkdir($upgrades . '/' . $name . '/assets', 0755, true);
    file_put_contents($upgrades . '/' . $name . '/UPGRADE.txt', "Bonumark Stream upgrade\n");
    file_put_contents($upgrades . '/' . $name . '/assets/style.css', "body{}\n");
}

/** Entries of the backups folder, sorted. */
function br_entries(string $upgrades): array
{
    $entries = array_values(array_diff(scandir($upgrades) ?: [], ['.', '..']));
    sort($entries);
    return $entries;
}

/** The folders in the backups folder the upgrader names, sorted. */
function br_named(string $upgrades): array
{
    return array_values(array_filter(br_entries($upgrades), static fn(string $entry): bool => preg_match('/^\d{8}-\d{6}(?:-\d{6}(?:-finish)?|-finish-[0-9a-f]{6})?$/', $entry) === 1 && is_dir($upgrades . '/' . $entry) && !is_link($upgrades . '/' . $entry)));
}

/**
 * Build a release package of the tree, numbered $version, as git archive
 * would, with a manifest of every packaged file. Returns the ZIP's path.
 */
function br_package(string $source, string $work, string $version): string
{
    $root = $work . '/bonumark-stream-v' . $version;
    mkdir($root, 0700, true);
    bts_copy_tree($source, $root);
    // The paths the source's .gitattributes export-ignores, as git archive.
    $ignored = bm_export_ignored_paths($source) ?? [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($item->getPathname(), strlen($root) + 1));
        if (bm_export_ignored($relative . ($item->isDir() && !$item->isLink() ? '/' : ''), $ignored)) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
    }
    @mkdir($root . '/media', 0700);
    foreach (['media/.htaccess', 'media/.gitkeep'] as $packaged) {
        if (is_file($source . '/' . $packaged)) {
            copy($source . '/' . $packaged, $root . '/' . $packaged);
        }
    }
    file_put_contents($root . '/VERSION', $version . "\n");
    file_put_contents($root . '/_bonumark_stream/VERSION', $version . "\n");
    $package = json_decode((string)file_get_contents($root . '/_bonumark_stream/PACKAGE.json'), true);
    $package['version'] = $version;
    file_put_contents($root . '/_bonumark_stream/PACKAGE.json', (string)json_encode($package, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    @unlink($root . '/_bonumark_stream/RELEASE-MANIFEST.json');
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        $files[] = ['path' => str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1)), 'sha256' => hash_file('sha256', $file->getPathname())];
    }
    usort($files, static fn(array $a, array $b): int => strcmp($a['path'], $b['path']));
    file_put_contents($root . '/_bonumark_stream/RELEASE-MANIFEST.json', (string)json_encode(['name' => 'bonumark-stream', 'version' => $version, 'generated_at' => gmdate('c'), 'files' => $files], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    $zipPath = $work . '/bonumark-stream-v' . $version . '.zip';
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Could not build the release package.');
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        $zip->addFile($file->getPathname(), 'bonumark-stream-v' . $version . '/' . str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1)));
    }
    $zip->close();
    return $zipPath;
}

/** Finish an upgrade in the site's own code, as the upgraded code does, and return the result and notices. */
function br_finish(string $site, string $backup): array
{
    return (array)bts_run($site, <<<'PHP'
        require_once bms_root_path('app/upgrader.php');
        $result = bms_upgrade_finish_site_files((string)$arguments['backup']);
        bts_out(['result' => $result, 'notices' => bms_upgrade_finish_site_files_notices($result)]);
        PHP, ['backup' => $backup]);
}

try {
    mkdir($outside, 0700, true);
    file_put_contents($outside . '/keep-me.txt', "Outside the backups folder\n");

    $site = bts_site_start(['source' => $source]);
    $root = bts_site($site)['root'];
    $upgrades = $root . '/_bonumark_stream/backups/upgrades';
    $marker = $root . '/_bonumark_stream/data/upgrade-recovery.json';
    @mkdir($upgrades, 0755, true);

    bts_section('Finishing an upgrade keeps the three newest backups', static function () use ($site, $upgrades, $marker, $outside): void {
        foreach (['20010101-000000', '20010115-000000-finish-a1b2c3', '20010201-000000', '20010301-000000', '20010401-000000', '20010501-000000', '20010601-000000'] as $name) {
            br_backup($upgrades, $name);
        }
        // Not named by the upgrader, or not a folder: always left alone.
        mkdir($upgrades . '/owner-copy', 0755);
        file_put_contents($upgrades . '/owner-copy/notes.txt', "Owner notes\n");
        file_put_contents($upgrades . '/20000101-000000', "A file with a backup's name\n");
        file_put_contents($upgrades . '/README.txt', "Owner file\n");
        symlink($outside, $upgrades . '/20000201-000000');
        // A link inside the oldest backup leads out of the folder.
        symlink($outside, $upgrades . '/20010101-000000/linked');
        // The upgrade that just ran made 20010201-000000; an interrupted
        // upgrade's recovery names 20010301-000000.
        file_put_contents($marker, json_encode(['status' => 'recovery_required', 'phase' => 'database_migration', 'from_version' => '0.8.6', 'to_version' => '0.8.7', 'backup_path' => $upgrades . '/20010301-000000']));

        $finished = br_finish($site, $upgrades . '/20010201-000000');
        clearstatcache();
        $entries = br_entries($upgrades);
        bts_check(!in_array('20010101-000000', $entries, true) && !in_array('20010115-000000-finish-a1b2c3', $entries, true), 'The older backups are removed');
        bts_check(array_intersect(['20010401-000000', '20010501-000000', '20010601-000000'], $entries) === ['20010401-000000', '20010501-000000', '20010601-000000'], 'The three newest backups are kept');
        bts_check(in_array('20010201-000000', $entries, true) && is_file($upgrades . '/20010201-000000/UPGRADE.txt'), 'The backup of the upgrade that just ran is kept, although it is older');
        bts_check(in_array('20010301-000000', $entries, true) && is_file($upgrades . '/20010301-000000/UPGRADE.txt'), 'The backup a pending recovery names is kept, although it is older');
        bts_check(is_file($upgrades . '/owner-copy/notes.txt') && is_file($upgrades . '/20000101-000000') && is_file($upgrades . '/README.txt') && is_link($upgrades . '/20000201-000000'), 'Folders the upgrader did not name, files, and symbolic links are left alone');
        bts_check(is_file($outside . '/keep-me.txt'), 'A symbolic link inside a removed backup is not followed');
        $removed = (array)($finished['result']['backups']['removed'] ?? []);
        bts_check($removed === ['20010101-000000', '20010115-000000-finish-a1b2c3'], 'The result names the removed backups');
        $notices = implode("\n", array_map(static fn(array $notice): string => (string)($notice['message'] ?? ''), (array)($finished['notices'] ?? [])));
        bts_check(str_contains($notices, 'Removed 2 older upgrade backups from _bonumark_stream/backups/upgrades/') && str_contains($notices, 'The 3 newest are kept.'), 'The owner is told which backups were removed');
    });

    bts_section('Nothing is removed while the recovery marker cannot be read', static function () use ($site, $upgrades, $marker): void {
        file_put_contents($marker, '{"status": "recovery_required", "backup_path": ');
        br_backup($upgrades, '20010701-000000');
        $before = br_entries($upgrades);
        br_finish($site, '');
        clearstatcache();
        bts_check(br_entries($upgrades) === $before, 'Every backup stays while the recovery marker is unreadable');
        unlink($marker);
    });

    bts_section('Without a recovery, the three newest backups are all that stay', static function () use ($site, $upgrades): void {
        $finished = br_finish($site, $upgrades . '/20010701-000000');
        clearstatcache();
        $named = br_named($upgrades);
        bts_check($named === ['20010501-000000', '20010601-000000', '20010701-000000'], 'Three backup folders remain, the newest three');
        bts_check((array)($finished['result']['backups']['failed'] ?? ['missing']) === [], 'No removal failed');
    });

    bts_section('A finish with nothing to remove says nothing about backups', static function () use ($site, $upgrades): void {
        $finished = br_finish($site, $upgrades . '/20010701-000000');
        $notices = implode("\n", array_map(static fn(array $notice): string => (string)($notice['message'] ?? ''), (array)($finished['notices'] ?? [])));
        bts_check((array)($finished['result']['backups']['removed'] ?? ['missing']) === [] && !str_contains($notices, 'upgrade backup'), 'No backup notice when every backup is kept');
    });

    bts_section('Two backups in the same second get a folder each', static function () use ($site, $upgrades, $source, $work): void {
        if (!bts_check(class_exists('ZipArchive'), 'The ZipArchive extension is available to build a release package')) {
            return;
        }
        $zip = br_package($source, $work, '99.0.0');
        // A backup made earlier in each second the upgrade may make its own
        // in already holds the folder named for that second.
        $install = (array)bts_run($site, <<<'PHP'
            require_once bms_root_path('app/upgrader.php');
            $upgrades = bms_root_path('backups/upgrades');
            $earlier = [];
            for ($second = time(), $last = $second + 120; $second <= $last; $second++) {
                $name = date('Ymd-His', $second);
                mkdir($upgrades . '/' . $name, 0755, true);
                file_put_contents($upgrades . '/' . $name . '/UPGRADE.txt', "A backup made earlier in this second\n");
                $earlier[] = $name;
            }
            $result = bms_upgrade_install((string)$arguments['zip']);
            bts_out(['earlier' => $earlier, 'backup' => (string)($result['backup'] ?? ''), 'to' => (string)($result['to'] ?? '')]);
            PHP, ['zip' => $zip]);
        $earlier = (array)($install['earlier'] ?? []);
        $backup = basename((string)($install['backup'] ?? ''));
        $second = substr($backup, 0, 15);
        bts_check(($install['to'] ?? '') === '99.0.0', 'The site\'s upgrader installs the package');
        bts_check($backup !== '' && in_array($second, $earlier, true) && !in_array($backup, $earlier, true) && is_dir($upgrades . '/' . $backup), 'The upgrade\'s backup lands in a folder of its own, though a backup made earlier in the same second holds ' . $second . ' (' . $backup . ')');
        bts_check(str_contains((string)@file_get_contents($upgrades . '/' . $backup . '/UPGRADE.txt'), "To: 99.0.0\n"), 'The upgrade\'s backup folder holds its own record');
        bts_check(in_array($second, $earlier, true) && br_entries($upgrades . '/' . $second) === ['UPGRADE.txt'] && (string)@file_get_contents($upgrades . '/' . $second . '/UPGRADE.txt') === "A backup made earlier in this second\n", 'The backup made earlier in the same second is unchanged');
        bts_check(strcmp($backup, $second) > 0, 'The new folder\'s name sorts after the earlier backup of the same second');

        // Only the backup of that second stays; the folders made for later
        // seconds go.
        foreach ($earlier as $name) {
            if ($name !== $second && $name !== $backup) {
                bts_remove_tree($upgrades . '/' . $name);
            }
        }
        $before = br_named($upgrades);
        $finished = br_finish($site, $upgrades . '/' . $backup);
        clearstatcache();
        $newest = array_slice($before, -3);
        bts_check(count($before) === 5 && in_array($second, $newest, true) && in_array($backup, $newest, true) && br_named($upgrades) === $newest, 'Finishing keeps the newest three, both backups of that second among them (' . implode(', ', br_named($upgrades)) . ')');
        bts_check((array)($finished['result']['backups']['removed'] ?? []) === array_slice($before, 0, 2), 'Finishing removes only the older backups (' . implode(', ', (array)($finished['result']['backups']['removed'] ?? [])) . ')');

        // Three backups newer than the one just made.
        foreach (['20990101-000000-000001', '20990101-000000-000002', '20990101-000000-000002-finish'] as $name) {
            br_backup($upgrades, $name);
        }
        $finished = br_finish($site, $upgrades . '/' . $backup);
        clearstatcache();
        $expected = [$backup, '20990101-000000-000001', '20990101-000000-000002', '20990101-000000-000002-finish'];
        sort($expected);
        bts_check(br_named($upgrades) === $expected && is_file($upgrades . '/' . $backup . '/UPGRADE.txt'), 'The backup just made is kept, though three newer backups exist (' . implode(', ', br_named($upgrades)) . ')');
    });
} finally {
    @unlink($outside . '/keep-me.txt');
    @rmdir($outside);
    bts_remove_tree($work);
}

bts_finish('Upgrade backup retention test');
