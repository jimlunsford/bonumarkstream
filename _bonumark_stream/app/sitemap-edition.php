<?php
/**
 * The sitemap's edition.
 *
 * A finished sitemap is kept for a few minutes (bms_sitemap_document()) under
 * a name its edition is part of. Each change to what the sitemap lists stores
 * a new edition, so a sitemap kept before the change is never given out
 * after it: a post that was withdrawn is gone at the next request. A change
 * and its edition are stored in one transaction where the change has one.
 */

require_once __DIR__ . '/database.php';

/** The setting that holds the edition. */
const BMS_SITEMAP_EDITION_SETTING = 'sitemap_edition';

/** The name of a kept sitemap file: what it is kept under, then its place in the sitemap, and more while it is being written. */
const BMS_SITEMAP_KEPT_FILE = '/^([a-f0-9]{32})-[0-9]+\.xml(\.[a-f0-9]{16})?$/D';

/** The folder of the kept sitemap files, private as all of _bonumark_stream/ is. */
function bms_sitemap_kept_folder(): string
{
    return bms_root_path('tmp/sitemap');
}

/**
 * Note a change to a Stream Post or a Page. Every write to a posts row notes
 * it through bms_stream_sort_key_refresh().
 */
function bms_sitemap_changed(): void
{
    try {
        bms_set_setting(BMS_SITEMAP_EDITION_SETTING, bin2hex(random_bytes(8)));
    } catch (Throwable $e) {
        if (bms_db()->inTransaction()) {
            // The change is undone with it, and says that it failed.
            throw $e;
        }
        // The change itself is stored, so it hasn't failed.
        bms_log_sanitized_exception('sitemap-edition', $e, 'sitemap edition not stored');
        bms_sitemap_remove_kept();
    }
}

/** Note a change to an account the sitemap can list the Profile of. */
function bms_sitemap_profile_changed(): void
{
    if ((string)bms_setting_or_config('sitemap_include_profiles') === '1') {
        bms_sitemap_changed();
    }
}

/**
 * Remove the kept sitemap files, but for those kept under the name $except.
 * A file a request was still writing when it stopped goes with them.
 */
function bms_sitemap_remove_kept(string $except = ''): void
{
    $folder = bms_sitemap_kept_folder();
    foreach (is_dir($folder) ? (@scandir($folder) ?: []) : [] as $file) {
        if (preg_match(BMS_SITEMAP_KEPT_FILE, $file, $part) === 1 && ($part[1] !== $except || isset($part[2]))) {
            @unlink($folder . '/' . $file);
        }
    }
}
