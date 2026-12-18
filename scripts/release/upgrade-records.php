<?php
/**
 * What the upgrade check, scripts/release/upgrade-from.php, keeps track of
 * besides posts, Pages, Trash and the migration ledger: the media item and
 * its files, the commenter, the comment and the Local Place each site is
 * given, its settings, its config.php, and a custom theme installed through
 * the release's own Admin > Install Theme and made active.
 *
 * bmu_records() reads them before and after the upgrade, and
 * bmu_records_changes() names each one the upgrade lost or changed, except
 * the settings a migration changes on purpose (bmu_setting_after_upgrade())
 * and those the site rewrites as it runs (BMU_RUNNING_SETTINGS).
 * scripts/upgrade-records-runtime-test.php checks that every kind of change
 * is named.
 *
 * Needs scripts/fixtures/disposable-site.php and scripts/fixtures/entry-points.php.
 */
declare(strict_types=1);

/** The custom theme's slug. */
const BMU_THEME = 'upgrade-custom';

/**
 * The settings the site rewrites as it runs, whose values are not
 * compared: when the scheduled tasks and the check for due scheduled posts
 * last ran and what the tasks reported, and the day analytics was last
 * cleaned up.
 */
const BMU_RUNNING_SETTINGS = [
    'analytics_last_cleanup_date',
    'scheduled_posts_last_due_check',
    'scheduled_tasks_last_message',
    'scheduled_tasks_last_run_at',
    'scheduled_tasks_last_source',
    'scheduled_tasks_last_status',
];

/**
 * The value an upgrade leaves in the setting $key, which held $value, or
 * null where the setting may be gone: what the migrations of the supported
 * upgrade range change on purpose.
 */
function bmu_setting_after_upgrade(string $key, string $value): ?string
{
    return match ($key) {
        // Migration 0029 removes it: the Sendmail path is set in config.php.
        'mail_sendmail_path' => null,
        // Migration 0035 moves the PWA colours off their old defaults, and keeps any other.
        'pwa_theme_color' => strtolower($value) === '#111827' ? '#000000' : $value,
        'pwa_background_color' => strtolower($value) === '#0f172a' ? '#000000' : $value,
        // Migration 0044 removes it: the version that installed the site, which nothing read.
        'version' => null,
        default => $value,
    };
}

/** The custom theme as a theme ZIP: its manifest, README, stylesheet and screenshot. */
function bmu_theme_zip(): string
{
    $path = bts_temp_file('upgrade-custom-theme', '.zip');
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Could not write the custom theme ZIP.');
    }
    $zip->addFromString(BMU_THEME . '/theme.json', (string)json_encode([
        'name' => 'Upgrade Custom',
        'slug' => BMU_THEME,
        'version' => '1.0.0',
        'author' => 'The upgrade check',
        'description' => 'A custom theme installed before the upgrade, whose files the upgrade keeps.',
        'screenshot' => 'assets/images/screenshot.png',
        'assets' => ['css' => ['assets/css/theme.css'], 'images' => ['assets/images/screenshot.png'], 'fonts' => []],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    $zip->addFromString(BMU_THEME . '/README.md', "# Upgrade Custom\n\nA custom theme the upgrade keeps.\n");
    $zip->addFromString(BMU_THEME . '/assets/css/theme.css', "body { background: #000; color: #f5f5f5; }\na { color: #f5f5f5; }\n");
    $zip->addFromString(BMU_THEME . '/assets/images/screenshot.png', (string)base64_decode(EP_PNG));
    $zip->close();
    $bytes = (string)file_get_contents($path);
    @unlink($path);
    return $bytes;
}

/** Install the custom theme with the site's own Admin > Install Theme, and make it active. */
function bmu_add_custom_theme(array $site, array &$owner): void
{
    $info = bts_site($site['id']);
    $form = ep_request($site, '/admin/theme-install.php', $owner);
    $fields = array_replace(bts_form_fields($form['body'], 'name="theme_zip"'), ['activate_theme' => '1']);
    unset($fields['theme_zip'], $fields['replace_existing']);
    ep_request($site, '/admin/theme-install.php', $owner, $fields, ['files' => ['theme_zip' => [BMU_THEME . '.zip', 'application/zip', bmu_theme_zip()]]]);
    $active = bts_row($site['id'], 'settings', 'setting_key = ?', ['active_public_theme'], 'setting_key ASC');
    bts_check(is_file($info['root'] . '/_bonumark_stream/themes/' . BMU_THEME . '/theme.json') && is_file($info['root'] . '/assets/themes/' . BMU_THEME . '/assets/css/theme.css')
        && (string)($active['setting_value'] ?? '') === BMU_THEME, $site['label'] . ': Admin → Install Theme installs a custom theme and makes it active');
}

/**
 * Every file in the site's $folders, by path from the site's root, with its
 * SHA-256; files its installed package holds, such as media/.htaccess, are
 * left out.
 *
 * @return array<string,string>
 */
function bmu_owner_files(string $root, array $folders): array
{
    $manifest = json_decode((string)@file_get_contents($root . '/_bonumark_stream/RELEASE-MANIFEST.json'), true);
    $packaged = array_fill_keys(array_map(static fn($entry): string => (string)(is_array($entry) ? ($entry['path'] ?? '') : ''),
        is_array($manifest['files'] ?? null) ? $manifest['files'] : []), true);
    $files = [];
    foreach ($folders as $folder) {
        if (!is_dir($root . '/' . $folder)) {
            continue;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $folder, FilesystemIterator::SKIP_DOTS)) as $item) {
            $relative = str_replace('\\', '/', substr($item->getPathname(), strlen($root) + 1));
            if ($item->isFile() && !isset($packaged[$relative])) {
                $files[$relative] = (string)hash_file('sha256', $item->getPathname());
            }
        }
    }
    ksort($files, SORT_STRING);
    return $files;
}

/**
 * The records the upgrade must keep: rows by id, each with every column the
 * release stores; the settings by key; and the owner's files with their
 * SHA-256: the media folders, config.php and the custom theme.
 *
 * @return array{media:array,commenter:array,comments:array,places:array,settings:array<string,string>,files:array<string,string>}
 */
function bmu_records(array $site): array
{
    $info = bts_site($site['id']);
    $pdo = bts_pdo();
    $rows = static function (string $table, string $where = '1 = 1', array $parameters = []) use ($pdo, $info): array {
        $exists = $pdo->prepare('SHOW TABLES LIKE ?');
        $exists->execute([str_replace(['\\', '_', '%'], ['\\\\', '\_', '\%'], $info['prefix'] . $table)]);
        if ($exists->fetchColumn() === false) {
            return [];
        }
        $statement = $pdo->prepare('SELECT * FROM `' . $info['prefix'] . $table . '` WHERE ' . $where . ' ORDER BY id');
        $statement->execute($parameters);
        $keyed = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $keyed[(string)$row['id']] = $row;
        }
        return $keyed;
    };
    $settings = array_map('strval', $pdo->query('SELECT setting_key, setting_value FROM `' . $info['prefix'] . 'settings`')->fetchAll(PDO::FETCH_KEY_PAIR));
    ksort($settings, SORT_STRING);
    $files = bmu_owner_files($info['root'], ['media', 'uploads', '_bonumark_stream/themes/' . BMU_THEME, 'assets/themes/' . BMU_THEME]);
    if (is_file($info['root'] . '/_bonumark_stream/config.php')) {
        $files['_bonumark_stream/config.php'] = (string)hash_file('sha256', $info['root'] . '/_bonumark_stream/config.php');
    }
    return [
        'media' => $rows('media'),
        'commenter' => $rows('users', 'username = ?', ['commenter']),
        'comments' => $rows('comments'),
        'places' => $rows('places'),
        'settings' => $settings,
        'files' => $files,
    ];
}

/** What bmu_records() read, in words, such as "1 media item, 1 commenter, ...". */
function bmu_records_summary(array $records): string
{
    $count = static fn(int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);
    $theme = count(array_filter(array_keys($records['files']), static fn(string $path): bool => str_contains($path, 'themes/' . BMU_THEME . '/')));
    $media = count(array_filter(array_keys($records['files']), static fn(string $path): bool => str_starts_with($path, 'media/') || str_starts_with($path, 'uploads/')));
    return $count(count($records['media']), 'media item', 'media items') . ' and ' . $count($media, 'file', 'files') . ' in the media folders, '
        . $count(count($records['commenter']), 'commenter', 'commenters') . ', ' . $count(count($records['comments']), 'comment', 'comments') . ', '
        . $count(count($records['places']), 'Local Place', 'Local Places') . ', ' . $count(count($records['settings']), 'setting', 'settings') . ', '
        . (isset($records['files']['_bonumark_stream/config.php']) ? 'config.php' : 'no config.php') . ' and the custom theme\'s ' . $count($theme, 'file', 'files');
}

/**
 * Each record, setting and file of $before that $after lost or holds
 * changed, except the settings an upgrade changes on purpose and those the
 * site rewrites as it runs. A column or setting that $after adds is not a
 * change.
 *
 * @return list<string>
 */
function bmu_records_changes(array $before, array $after): array
{
    $show = static fn($value): string => $value === null ? 'NULL' : var_export(mb_strimwidth((string)$value, 0, 80, '...'), true);
    $changes = [];
    foreach (['media' => 'media item', 'commenter' => 'commenter', 'comments' => 'comment', 'places' => 'Local Place'] as $table => $noun) {
        foreach ($before[$table] as $id => $row) {
            $now = $after[$table][$id] ?? null;
            if ($now === null) {
                $changes[] = 'The ' . $noun . ' ' . $id . ' is gone';
                continue;
            }
            foreach ($row as $column => $value) {
                if (!array_key_exists($column, $now)) {
                    $changes[] = 'The ' . $noun . ' ' . $id . ' has no ' . $column . ' now; it was ' . $show($value);
                } elseif ($now[$column] !== $value) {
                    $changes[] = 'The ' . $noun . ' ' . $id . "'s " . $column . ' was ' . $show($value) . ', is ' . $show($now[$column]);
                }
            }
        }
    }
    foreach ($before['settings'] as $key => $value) {
        $key = (string)$key;
        $expected = bmu_setting_after_upgrade($key, $value);
        $now = $after['settings'][$key] ?? null;
        if (in_array($key, BMU_RUNNING_SETTINGS, true) || $expected === null || $now === $expected) {
            continue;
        }
        $changes[] = $now === null ? 'The setting ' . $key . ' is gone; it was ' . $show($value)
            : 'The setting ' . $key . ' was ' . $show($value) . ', is ' . $show($now) . ($expected === $value ? '' : '; the upgrade makes it ' . $show($expected));
    }
    foreach ($before['files'] as $path => $sha256) {
        if (!isset($after['files'][$path])) {
            $changes[] = $path . ' is gone';
        } elseif ($after['files'][$path] !== $sha256) {
            $changes[] = $path . ' changed';
        }
    }
    return $changes;
}

/**
 * The settings of $before that the upgrade changed or removed on purpose,
 * as bmu_setting_after_upgrade() allows, by key.
 *
 * @return list<string>
 */
function bmu_settings_changed_on_purpose(array $before, array $after): array
{
    $changed = [];
    foreach ($before['settings'] as $key => $value) {
        $key = (string)$key;
        $now = $after['settings'][$key] ?? null;
        if (!in_array($key, BMU_RUNNING_SETTINGS, true) && $now !== $value && $now === bmu_setting_after_upgrade($key, $value)) {
            $changed[] = $key;
        }
    }
    return $changed;
}
