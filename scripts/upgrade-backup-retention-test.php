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
bts_require_database();

$source = (string)getenv('BMS_BACKUP_RETENTION_TEST_SOURCE') ?: dirname(__DIR__);
$outside = sys_get_temp_dir() . '/bms-retention-outside-' . bin2hex(random_bytes(4));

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
        $named = array_values(array_filter(br_entries($upgrades), static fn(string $entry): bool => preg_match('/^\d{8}-\d{6}(?:-finish-[0-9a-f]{6})?$/', $entry) === 1 && is_dir($upgrades . '/' . $entry) && !is_link($upgrades . '/' . $entry)));
        bts_check($named === ['20010501-000000', '20010601-000000', '20010701-000000'], 'Three backup folders remain, the newest three');
        bts_check((array)($finished['result']['backups']['failed'] ?? ['missing']) === [], 'No removal failed');
    });

    bts_section('A finish with nothing to remove says nothing about backups', static function () use ($site, $upgrades): void {
        $finished = br_finish($site, $upgrades . '/20010701-000000');
        $notices = implode("\n", array_map(static fn(array $notice): string => (string)($notice['message'] ?? ''), (array)($finished['notices'] ?? [])));
        bts_check((array)($finished['result']['backups']['removed'] ?? ['missing']) === [] && !str_contains($notices, 'upgrade backup'), 'No backup notice when every backup is kept');
    });
} finally {
    @unlink($outside . '/keep-me.txt');
    @rmdir($outside);
}

bts_finish('Upgrade backup retention test');
