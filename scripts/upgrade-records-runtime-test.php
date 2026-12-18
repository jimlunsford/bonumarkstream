<?php
/**
 * The upgrade check names each record an upgrade loses or changes (Work 66D).
 *
 * scripts/release/upgrade-from.php compares each site before and after its
 * upgrade. Besides posts, Pages and Trash, it compares the records that
 * scripts/release/upgrade-records.php reads: the media item and the files in
 * the media folders, the commenter, the comment and the Local Place, each
 * column as it was; every setting; config.php; and the files of a custom
 * theme installed and made active through Admin > Install Theme.
 *
 * This test gives a disposable site of this source those records through
 * its own Admin, as the upgrade check does, and reads them. Then it changes
 * each kind of record as an upgrade that lost owner data would, and checks
 * that the comparison names every change and nothing else. Last, it checks
 * that the changes the migrations make on purpose, and the settings the
 * site rewrites as it runs, are not named, while the same settings changed
 * any other way are.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/entry-points.php';
require __DIR__ . '/release/upgrade-records.php';
bts_require_database();

/** Set a setting of the site, or remove it when $value is null. */
function urt_setting(array $site, string $key, ?string $value): void
{
    $prefix = bts_site($site['id'])['prefix'];
    if ($value === null) {
        bts_pdo()->prepare('DELETE FROM `' . $prefix . 'settings` WHERE setting_key = ?')->execute([$key]);
        return;
    }
    ep_set_setting($site, $key, $value);
}

/** Check that $changes holds a change matching each pattern of $expected, and nothing else. */
function urt_check_changes(array $changes, array $expected): void
{
    foreach ($expected as $label => $pattern) {
        bts_check(preg_grep($pattern, $changes) !== [], 'The comparison names ' . $label);
    }
    $unexpected = array_values(array_filter($changes, static function (string $change) use ($expected): bool {
        foreach ($expected as $pattern) {
            if (preg_match($pattern, $change) === 1) {
                return false;
            }
        }
        return true;
    }));
    bts_check($unexpected === [], 'It names nothing else' . ($unexpected === [] ? '' : ":\n    " . implode("\n    ", $unexpected)));
}

bts_section('The records the upgrade check compares', static function (): void {
    $site = ep_site(dirname(__DIR__), 'records', '');
    $info = bts_site($site['id']);
    $prefix = $info['prefix'];
    $pdo = bts_pdo();
    $owner = ep_install($site);
    ep_add_records($site, $owner);
    bmu_add_custom_theme($site, $owner);

    $before = bmu_records($site);
    $mediaFiles = array_values(array_filter(array_keys($before['files']), static fn(string $path): bool => str_starts_with($path, 'media/')));
    $themeFiles = array_values(array_filter(array_keys($before['files']), static fn(string $path): bool => str_contains($path, 'themes/' . BMU_THEME . '/')));
    sort($themeFiles);
    bts_check(count($before['media']) === 1 && count($before['commenter']) === 1 && count($before['comments']) === 1 && count($before['places']) === 1,
        'It reads the media item, the commenter, the comment and the Local Place: ' . bmu_records_summary($before));
    bts_check($mediaFiles !== [] && in_array(ltrim((string)reset($before['media'])['public_path'], '/'), $mediaFiles, true),
        "It reads the files in the media folders, the media item's file among them: " . implode(', ', $mediaFiles));
    bts_check(($before['settings']['site_name'] ?? '') !== '' && ($before['settings']['active_public_theme'] ?? '') === BMU_THEME && ($before['settings']['analytics_enabled'] ?? '') === '1',
        'It reads the settings, ' . count($before['settings']) . ' of them, the active custom theme among them');
    bts_check(isset($before['files']['_bonumark_stream/config.php']) && !isset($before['files']['media/.htaccess']),
        "It reads config.php, and leaves out the package's own media/.htaccess");
    bts_check($themeFiles === ['_bonumark_stream/themes/' . BMU_THEME . '/README.md', '_bonumark_stream/themes/' . BMU_THEME . '/theme.json',
        'assets/themes/' . BMU_THEME . '/assets/css/theme.css', 'assets/themes/' . BMU_THEME . '/assets/images/screenshot.png'],
        "It reads the custom theme's files in both of its folders: " . implode(', ', $themeFiles));
    bts_check(bmu_records_changes($before, bmu_records($site)) === [], 'Read again with nothing changed, the comparison names no change');

    bts_section('Each kind of change an upgrade could make to the records is named', static function () use ($site, $info, $prefix, $pdo, $before, $mediaFiles): void {
        $media = reset($before['media']);
        $commenter = reset($before['commenter']);
        $comment = reset($before['comments']);
        $place = reset($before['places']);
        $pdo->prepare('UPDATE `' . $prefix . "media` SET alt_text = 'Changed' WHERE id = ?")->execute([$media['id']]);
        unlink($info['root'] . '/' . $mediaFiles[0]);
        $pdo->prepare('UPDATE `' . $prefix . "users` SET password_hash = 'changed' WHERE id = ?")->execute([$commenter['id']]);
        $pdo->prepare('DELETE FROM `' . $prefix . 'comments` WHERE id = ?')->execute([$comment['id']]);
        $pdo->exec('ALTER TABLE `' . $prefix . 'places` DROP COLUMN locality');
        urt_setting($site, 'site_name', 'Changed');
        urt_setting($site, 'analytics_enabled', null);
        file_put_contents($info['root'] . '/_bonumark_stream/config.php', "\n// Changed.\n", FILE_APPEND);
        unlink($info['root'] . '/assets/themes/' . BMU_THEME . '/assets/css/theme.css');
        file_put_contents($info['root'] . '/_bonumark_stream/themes/' . BMU_THEME . '/theme.json', "{}\n");
        urt_check_changes(bmu_records_changes($before, bmu_records($site)), [
            "a media item's changed column" => '/^The media item ' . $media['id'] . "'s alt_text was 'A dot', is 'Changed'$/",
            'a file gone from the media folders' => '/^' . preg_quote($mediaFiles[0], '/') . ' is gone$/',
            "the commenter's changed password hash" => '/^The commenter ' . $commenter['id'] . "'s password_hash was '.+', is 'changed'$/",
            'the comment gone' => '/^The comment ' . $comment['id'] . ' is gone$/',
            "a column gone from the Local Place's table" => '/^The Local Place ' . $place['id'] . " has no locality now; it was 'Phoenix'$/",
            'a changed setting' => "/^The setting site_name was '.+', is 'Changed'$/",
            'a setting gone' => "/^The setting analytics_enabled is gone; it was '1'$/",
            'a changed config.php' => '/^_bonumark_stream\/config\.php changed$/',
            "the custom theme's stylesheet gone" => '/^assets\/themes\/' . BMU_THEME . '\/assets\/css\/theme\.css is gone$/',
            "the custom theme's changed manifest" => '/^_bonumark_stream\/themes\/' . BMU_THEME . '\/theme\.json changed$/',
        ]);
    });

    bts_section('The changes the migrations make on purpose, and the settings the site rewrites, are not named', static function () use ($site): void {
        urt_setting($site, 'pwa_theme_color', '#111827');
        urt_setting($site, 'pwa_background_color', '#0F172A');
        urt_setting($site, 'mail_sendmail_path', '/usr/sbin/sendmail');
        urt_setting($site, 'version', '0.8.3');
        foreach (BMU_RUNNING_SETTINGS as $key) {
            urt_setting($site, $key, 'before');
        }
        $before = bmu_records($site);
        // What migrations 0029, 0035 and 0044 do, and the site as it runs.
        urt_setting($site, 'pwa_theme_color', '#000000');
        urt_setting($site, 'pwa_background_color', '#000000');
        urt_setting($site, 'mail_sendmail_path', null);
        urt_setting($site, 'version', null);
        foreach (BMU_RUNNING_SETTINGS as $key) {
            urt_setting($site, $key, 'after');
        }
        $after = bmu_records($site);
        $changes = bmu_records_changes($before, $after);
        bts_check($changes === [], 'Migration 0035 moving the PWA colours off their old defaults, migrations 0029 and 0044 removing mail_sendmail_path and version, and the site rewriting '
            . implode(', ', BMU_RUNNING_SETTINGS) . ' are not named' . ($changes === [] ? '' : ":\n    " . implode("\n    ", $changes)));
        $onPurpose = bmu_settings_changed_on_purpose($before, $after);
        sort($onPurpose);
        bts_check($onPurpose === ['mail_sendmail_path', 'pwa_background_color', 'pwa_theme_color', 'version'],
            'The check reports the settings the migrations changed on purpose: ' . implode(', ', $onPurpose));

        // A PWA colour moved off a value the owner chose, or to another colour, is named.
        urt_setting($site, 'pwa_theme_color', '#123456');
        urt_setting($site, 'pwa_background_color', '#0f172a');
        $before = bmu_records($site);
        urt_setting($site, 'pwa_theme_color', '#000000');
        urt_setting($site, 'pwa_background_color', '#ffffff');
        urt_check_changes(bmu_records_changes($before, bmu_records($site)), [
            "a PWA colour the owner chose, moved to the new default" => "/^The setting pwa_theme_color was '#123456', is '#000000'$/",
            "an old default PWA colour moved to another colour than the migration's" => "/^The setting pwa_background_color was '#0f172a', is '#ffffff'; the upgrade makes it '#000000'$/",
        ]);
    });
    bts_site_stop($site['id']);
});

bts_finish('Upgrade records test');
