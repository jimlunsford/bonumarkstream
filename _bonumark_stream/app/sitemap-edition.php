<?php
/**
 * The sitemap's edition.
 *
 * A finished sitemap is kept for a few minutes (bms_sitemap_document()) under
 * a name its edition is part of. Each change to what the sitemap lists stores
 * a new edition, so a sitemap kept before the change is never given out
 * after it: a post that was withdrawn is gone at the next request. A change
 * and its edition are stored in one transaction where the change has one.
 * Of a Profile, only what takes its address out does: one that comes in, or
 * has a new date, waits for the next sitemap. Profiles have an edition of their
 * own, which is part of the name only while the sitemap lists them.
 */

require_once __DIR__ . '/database.php';

/** The setting that holds the edition. */
const BMS_SITEMAP_EDITION_SETTING = 'sitemap_edition';

/** The setting that holds the edition of the Profiles. */
const BMS_SITEMAP_PROFILES_EDITION_SETTING = 'sitemap_profiles_edition';

/** The name of a kept sitemap file: what it is kept under, then its place in the sitemap, and more while it is being written. */
const BMS_SITEMAP_KEPT_FILE = '/^([a-f0-9]{32})-[0-9]+\.xml(\.[a-f0-9]{16})?$/D';

/** The folder of the kept sitemap files, private as all of _bonumark_stream/ is. */
function bms_sitemap_kept_folder(): string
{
    return bms_root_path('tmp/sitemap');
}

/**
 * Note a change to a Stream Post or a Page. Every write to a posts row notes
 * it through bms_stream_sort_key_refresh(). $edition is another setting for a
 * change to a Profile.
 */
function bms_sitemap_changed(string $edition = BMS_SITEMAP_EDITION_SETTING): void
{
    try {
        bms_set_setting($edition, bin2hex(random_bytes(8)));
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

/**
 * What a sitemap that lists Profiles lists the one of the account $userId by,
 * its username or, without one, its id, or '' for a private Profile or an
 * account that isn't active. Whether the sitemap lists Profiles now doesn't
 * count: the owner can turn that on while the change is being made. The
 * account's row is held until the transaction ends, so a change starts by
 * asking this, and then says what it was (bms_sitemap_profile_changed()).
 */
function bms_sitemap_listed_profile(int $userId): string
{
    $statement = bms_db()->prepare('SELECT username, status, profile_visibility FROM ' . bms_table('users') . ' WHERE id = ? FOR UPDATE');
    $statement->execute([$userId]);
    $user = $statement->fetch();
    if (!is_array($user) || (string)$user['status'] !== 'active' || (string)$user['profile_visibility'] === 'private') {
        return '';
    }
    return (string)$user['username'] !== '' ? (string)$user['username'] : '#' . $userId;
}

/**
 * Note a change to the account $userId, in the transaction that made it.
 * $before is what bms_sitemap_listed_profile() gave as it began. Only one
 * that takes that address out of the sitemap ends the kept one, so a member
 * who saves their Profile again and again doesn't have it made each time, and
 * none does while the sitemap leaves out Profiles.
 */
function bms_sitemap_profile_changed(int $userId, string $before): void
{
    if ($before !== '' && bms_sitemap_listed_profile($userId) !== $before) {
        bms_sitemap_changed(BMS_SITEMAP_PROFILES_EDITION_SETTING);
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
