<?php
/*
 * Abandoned temporary files.
 *
 * Import keeps a preview in the database, and the files it staged, until the
 * import finishes or the owner clears it, and holds the media files it
 * copies in a private folder until their records are saved. Upgrade keeps an
 * uploaded package until the owner installs it or cancels. Export builds its
 * ZIP in a temporary folder, a step at a time for a large site, and removes
 * it once the download is sent. A preview nobody continues, a package nobody
 * installs, an export nobody finishes, and whatever a request leaves when it
 * stops partway stay behind, and an import or Full export holds a private
 * copy of the database.
 *
 * bms_sweep_stale_temporary_files() removes them once nothing has changed in
 * them for a day. An import preview expires after an hour without use, a
 * pending upgrade is installed or canceled within a visit, and an export in
 * steps is abandoned after an hour without a step, so nothing that old is
 * still in use. A finished sitemap is kept for five minutes, and one that
 * nobody has asked for since is removed too. So are the app icons of a favicon
 * or a background color the site no longer has: those of the present ones
 * stay, however old. Preview files that earlier versions wrote are never used
 * again, and neither are the rate limit files earlier versions kept in tmp/:
 * rate limits now share one database table (see throttle.php), so those are
 * removed whatever their age. While an upgrade waits for recovery, its
 * package and folders stay.
 * Only the names Bonumark gives these files are removed, symbolic links are
 * never followed, and upgrade backups and the import folder are never
 * touched. Nothing in media/ is ever removed: a held media file whose record
 * was saved, by a request that stopped before it moved the file, is moved
 * into place there, at once.
 *
 * A folder this process may not read, or one with such a folder in it, is
 * passed over: nobody can say what is in it, or how old. The others are
 * swept, and an old one is named for the owner to remove.
 */
require_once __DIR__ . '/import-preview.php';

/** Seconds without a change after which a temporary file counts as abandoned. */
function bms_temporary_files_max_age(): int
{
    return 86400;
}

/**
 * Remove abandoned import previews, upgrade packages, export leftovers, old
 * kept sitemaps and app icons, and the rate limit files of earlier versions.
 * $unread gets the folders older than a day that were passed over because this
 * process may not read them.
 *
 * @param list<string> $unread
 * @return array{import_previews:int,import_files:int,upgrade_files:int,export_files:int,sitemap_files:int,icon_files:int,rate_limit_files:int}
 */
function bms_sweep_stale_temporary_files(?int $now = null, array &$unread = []): array
{
    $cutoff = ($now ?? time()) - bms_temporary_files_max_age();
    $unread = [];
    $isOld = static function (string $path) use ($cutoff, &$unread): bool {
        $changed = bms_temporary_files_last_change($path);
        if ($changed === null && (int)@filemtime($path) < $cutoff) {
            $unread[] = $path;
        }
        return $changed !== null && $changed < $cutoff;
    };
    $removed = ['import_previews' => 0, 'import_files' => 0, 'upgrade_files' => 0, 'export_files' => 0, 'sitemap_files' => 0, 'icon_files' => 0, 'rate_limit_files' => 0];

    // Import previews in the database, then the preview files earlier
    // versions wrote, then the staged files no remaining preview uses.
    $staging = bms_root_path('import-staging');
    $inUse = null;
    try {
        $swept = bms_import_preview_sweep($cutoff);
        $removed['import_previews'] += $swept['removed'];
        $inUse = $swept['in_use'];
    } catch (Throwable $e) {
        // Without the database, no staged folder is known to be unused.
        error_log('Bonumark Stream could not sweep import previews: ' . $e->getMessage());
    }
    foreach (bms_temporary_files_entries($staging . '/previews', '/^[a-f0-9]{32}\.json$/') as $path) {
        if ($isOld($path) && @unlink($path)) {
            $removed['import_previews']++;
        }
    }
    foreach ($inUse === null ? [] : bms_temporary_files_entries($staging, '/^[a-f0-9]{24}$/') as $path) {
        if (!isset($inUse[basename($path)]) && $isOld($path) && bms_temporary_files_remove($path)) {
            $removed['import_files']++;
        }
    }
    // Media an import held for records that were never saved.
    foreach ($inUse === null ? [] : bms_temporary_files_entries(bms_media_hold_root(), '/^[a-f0-9]{24}$/') as $path) {
        $old = $isOld($path);
        if (bms_temporary_files_last_change($path) === null) {
            continue;
        }
        try {
            if (bms_media_hold_sweep($path, $cutoff, $old ? $cutoff - 1 : $cutoff) === 'removed') {
                $removed['import_files']++;
            }
        } catch (Throwable $e) {
            error_log('Bonumark Stream could not sweep held import media: ' . $e->getMessage());
            break;
        }
    }

    // Upgrade packages nobody installed, and the folders of checks and
    // installs that stopped partway, unless an upgrade waits for recovery.
    if (bms_upgrade_recovery_state() === []) {
        $upgrades = bms_root_path('tmp/upgrades');
        $candidates = array_merge(
            bms_temporary_files_entries($upgrades . '/pending', '/^[a-f0-9]{32}\.zip$/'),
            bms_temporary_files_entries($upgrades, '/^(?:precheck-[a-f0-9]{32}|\d{8}-\d{6}-[a-f0-9]{8})$/')
        );
        foreach ($candidates as $path) {
            if ($isOld($path) && bms_temporary_files_remove($path)) {
                $removed['upgrade_files']++;
            }
        }
    }

    // Exports that stopped before their download was sent. A Profile
    // export's ZIP is written to a temporary file beside it, named after it
    // with six more characters (bonumark-profile-owner-….zip.a1b2c3), which
    // stays if the request stops while the ZIP is being written.
    $exports = array_merge(
        bms_temporary_files_entries(bms_root_path('tmp/exports'), '/^export-[A-Za-z0-9]+(?:\.[A-Za-z0-9]+)?$/'),
        bms_temporary_files_entries(bms_root_path('tmp/static-site-exports'), '/^export-[a-f0-9]{24}$/'),
        bms_temporary_files_entries(bms_root_path('tmp/profile-exports'), '/^bonumark-profile-[A-Za-z0-9._-]+\.zip(?:\.[A-Za-z0-9]{6})?$/')
    );
    foreach ($exports as $path) {
        if ($isOld($path) && bms_temporary_files_remove($path)) {
            $removed['export_files']++;
        }
    }

    foreach (bms_temporary_files_entries(bms_sitemap_kept_folder(), BMS_SITEMAP_KEPT_FILE) as $path) {
        if ($isOld($path) && @unlink($path)) {
            $removed['sitemap_files']++;
        }
    }

    if (is_dir(bms_root_path('tmp/app-icons'))) {
        require_once __DIR__ . '/appearance.php';
        require_once __DIR__ . '/pwa.php';
        $favicon = bms_pwa_icon_source();
        $removed['icon_files'] = bms_pwa_remove_kept_icons($favicon ? bms_pwa_kept_icon_name($favicon) : '', $cutoff);
    }

    // The sign-in, registration and mobile share rate limit files earlier
    // versions kept. Nothing reads them any more.
    foreach (bms_temporary_files_entries(bms_root_path('tmp'), '/^(?:login-attempts|registration-attempts|share-target-rate-limits)\.json$/') as $path) {
        if (is_file($path) && @unlink($path)) {
            $removed['rate_limit_files']++;
        }
    }

    return $removed;
}

/**
 * What Scheduled Tasks say, from the counts bms_sweep_stale_temporary_files()
 * returns and the folders it passed over.
 *
 * @param list<string> $unread
 */
function bms_temporary_files_sweep_message(array $removed, array $unread = []): string
{
    require_once __DIR__ . '/release-files.php';
    $total = array_sum(array_map('intval', $removed));
    return ($total === 0
        ? 'No abandoned temporary files were found.'
        : 'Removed ' . $total . ' abandoned temporary item' . ($total === 1 ? '' : 's') . ': import previews and staged files, upgrade packages, unfinished exports, and kept sitemaps and app icons older than a day, and the rate limit files of earlier versions.')
        . ($unread === [] ? '' : ' ' . count($unread) . ' temporary folder' . (count($unread) === 1 ? '' : 's') . ' couldn\'t be removed, because PHP can\'t read ' . (count($unread) === 1 ? 'it' : 'them') . ': ' . bms_release_file_list(array_map('bms_site_path_label', $unread), 3) . '. Remove ' . (count($unread) === 1 ? 'it' : 'them') . ' with the account that made ' . (count($unread) === 1 ? 'it' : 'them') . '.');
}

/**
 * The entries of $directory whose names match $pattern. Symbolic links are
 * left out, so nothing outside the folder is ever reached. A folder this
 * process may not read has none: where the server's cron runs as another
 * user than the web server's PHP, the kept sitemaps' folder is private to
 * the web server's.
 *
 * @return list<string>
 */
function bms_temporary_files_entries(string $directory, string $pattern): array
{
    if (!is_dir($directory) || is_link($directory)) {
        return [];
    }
    $entries = [];
    foreach (@scandir($directory) ?: [] as $name) {
        $path = $directory . '/' . $name;
        if ($name !== '.' && $name !== '..' && preg_match($pattern, $name) === 1 && !is_link($path)) {
            $entries[] = $path;
        }
    }
    return $entries;
}

/**
 * The newest modification time of a file, or of a folder and everything in
 * it, or null for a folder this process can't read whole. Symbolic links are
 * not followed.
 */
function bms_temporary_files_last_change(string $path): ?int
{
    $newest = (int)@filemtime($path);
    if (!is_dir($path) || is_link($path)) {
        return $newest;
    }
    $names = @scandir($path);
    if ($names === false) {
        return null;
    }
    foreach (array_diff($names, ['.', '..']) as $name) {
        if (is_link($path . '/' . $name)) {
            continue;
        }
        // A folder can give its names and not what they stand for.
        $changed = @lstat($path . '/' . $name) === false ? null : bms_temporary_files_last_change($path . '/' . $name);
        if ($changed === null) {
            return null;
        }
        $newest = max($newest, $changed);
    }
    return $newest;
}

/** Remove a file, or a folder and its contents, without following symbolic links. What can't be removed stays. */
function bms_temporary_files_remove(string $path): bool
{
    if (is_link($path)) {
        return false;
    }
    if (!is_dir($path)) {
        return @unlink($path);
    }
    foreach (array_diff(@scandir($path) ?: [], ['.', '..']) as $name) {
        is_link($path . '/' . $name) ? @unlink($path . '/' . $name) : bms_temporary_files_remove($path . '/' . $name);
    }
    return @rmdir($path);
}
