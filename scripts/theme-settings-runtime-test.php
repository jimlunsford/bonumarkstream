<?php
/**
 * Theme Settings saves the settings of the theme it shows (Work 64B).
 *
 * Admin → Theme Settings shows the active theme's settings, with the
 * theme's slug in a hidden field. A save is accepted only for that theme: a
 * form for another theme, installed or not, saves nothing and changes no
 * theme, and the page says why. Themes is where a theme is activated. The
 * test installs a second theme with settings of its own and checks, before
 * and after Themes activates it:
 *
 * - that the active theme's settings save, and the active theme stays;
 * - that a form for another installed theme, for a theme that is not
 *   installed, with an empty or missing slug, or with a list in its place,
 *   saves no settings and leaves the active theme as it was, with a message.
 *
 * Runs against a disposable install (scripts/fixtures/disposable-site.php).
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and
 * removed. Application files and the loopback HTTP server are temporary.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$pdo = bts_pdo();
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");
if (!class_exists('ZipArchive')) {
    fwrite(STDERR, "The test installs a theme from a ZIP, which needs the PHP zip extension.\n");
    exit(2);
}

$site = bts_site_start(['config' => ['site_name' => 'Theme Settings Fixture', 'site_tagline' => 'Themes']]);
$prefix = bts_site($site)['prefix'];
$owner = bts_login($site);

$setting = static function (string $key) use ($pdo, $prefix): ?string {
    $statement = $pdo->prepare('SELECT setting_value FROM `' . $prefix . 'settings` WHERE setting_key = ?');
    $statement->execute([$key]);
    $value = $statement->fetchColumn();
    return $value === false ? null : (string)$value;
};
/** The theme Theme Settings shows: its hidden slug, its name, and the labels of its settings. */
$shown = static function () use ($site, &$owner): array {
    $page = bts_request($site, '/admin/theme-settings.php', $owner);
    preg_match('/<input type="hidden" name="active_public_theme" value="([^"]*)">/', $page['body'], $slug);
    preg_match('#Settings for <strong>([^<]*)</strong>#', $page['body'], $name);
    preg_match_all('#<div class="appearance-setting-copy">\s*<label for="[^"]*">([^<]*)</label>#', $page['body'], $labels);
    return ['slug' => $slug[1] ?? '', 'name' => $name[1] ?? '', 'labels' => $labels[1], 'token' => bts_token($page['body'])];
};
$refusal = 'Theme settings were not saved because they were for a theme that is not active.';

// A second theme with settings of its own, installed from a ZIP as an owner
// installs one, and left inactive.
$zipPath = bts_temp_file('theme', '.zip');
$zip = new ZipArchive();
if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    throw new RuntimeException('Could not build the theme ZIP.');
}
$zip->addFromString('second-fixture/theme.json', (string)json_encode([
    'name' => 'Second Fixture', 'slug' => 'second-fixture', 'version' => '1.0.0', 'author' => 'Bonumark test',
    'description' => 'A second theme for the Theme Settings test.', 'screenshot' => '',
    'assets' => ['css' => ['assets/css/theme.css'], 'images' => [], 'fonts' => []],
    'settings' => [
        'tone' => ['type' => 'select', 'label' => 'Tone', 'default' => 'quiet', 'options' => ['quiet' => 'Quiet', 'bright' => 'Bright']],
        'footer_note' => ['type' => 'text', 'label' => 'Footer note', 'default' => 'Second'],
    ],
], JSON_UNESCAPED_SLASHES));
$zip->addFromString('second-fixture/assets/css/theme.css', "body { color: #000; }\n");
$zip->close();
$install = bts_request($site, '/admin/theme-install.php', $owner);
$upload = bts_request($site, '/admin/theme-install.php', $owner, ['csrf_token' => bts_token($install['body'])], ['files' => ['theme_zip' => ['second-fixture.zip', 'application/zip', (string)file_get_contents($zipPath)]]]);
bts_expect($upload['status'] === 302 && is_file(bts_site($site)['root'] . '/_bonumark_stream/themes/second-fixture/theme.json'), 'The second theme installs (HTTP ' . $upload['status'] . ')');
$page = $shown();
bts_expect($page['slug'] === 'default' && $page['name'] === 'Midnight Ledger', 'Theme Settings shows the active theme, Midnight Ledger, not the new one (' . $page['slug'] . ')');

/**
 * Post the Theme Settings form with $theme in place of the slug the page
 * holds (null leaves the field out), and the response with the page after it.
 */
$save = static function (mixed $theme, array $settings) use ($site, &$owner, $shown): array {
    $form = ['csrf_token' => $shown()['token'], 'theme_settings' => $settings];
    if ($theme !== null) {
        $form['active_public_theme'] = $theme;
    }
    $response = bts_request($site, '/admin/theme-settings.php', $owner, $form);
    $after = bts_request($site, '/admin/theme-settings.php', $owner);
    return [$response, $after['body']];
};

/** Every refused form for $active, while $active is the active theme. */
$refusals = static function (string $active, array $others) use ($save, $setting, $refusal): void {
    $before = [];
    foreach (array_merge([$active], array_keys($others)) as $slug) {
        $before[$slug] = $setting('public_theme_settings_' . $slug);
    }
    $activeBefore = $setting('active_public_theme');
    foreach ($others as $slug => $label) {
        foreach ([$slug => $label] + ($slug === array_key_first($others) ? ['' => 'with an empty theme', '__missing' => 'with no theme field', '__list' => 'with a list in place of the theme', 'not-installed' => 'for a theme that is not installed'] : []) as $posted => $what) {
            $theme = match ($posted) {
                '__missing' => null,
                '__list' => [$slug],
                default => $posted,
            };
            [$response, $after] = $save($theme, ['tone' => 'bright', 'footer_note' => 'Changed', 'accent' => 'indigo', 'menu_label' => 'Changed']);
            $unchanged = $setting('active_public_theme') === $activeBefore;
            foreach ($before as $key => $value) {
                $unchanged = $unchanged && $setting('public_theme_settings_' . $key) === $value;
            }
            bts_check($response['status'] === 302 && str_contains(bts_header($response, 'location'), '/admin/theme-settings.php'), 'With ' . $active . ' active, a form ' . $what . ' is answered with Theme Settings (HTTP ' . $response['status'] . ')');
            bts_check($unchanged && $setting('public_theme_settings_not-installed') === null, 'With ' . $active . ' active, a form ' . $what . ' saves no settings and changes no theme');
            bts_check(str_contains($after, $refusal) && !str_contains($after, 'Theme settings saved.'), 'With ' . $active . ' active, a form ' . $what . ' says why nothing was saved');
        }
    }
};

bts_section('With Midnight Ledger active', static function () use ($save, $setting, $refusals, $shown): void {
    [$response, $after] = $save('default', ['accent' => 'forest', 'density' => 'compact', 'content_width' => 'wide', 'show_page_updated_date' => '1', 'menu_label' => 'Explore']);
    $saved = json_decode((string)$setting('public_theme_settings_default'), true);
    bts_check($response['status'] === 302 && ($saved['accent'] ?? '') === 'forest' && ($saved['menu_label'] ?? '') === 'Explore' && str_contains($after, 'Theme settings saved.'), 'The active theme\'s settings save');
    bts_check(in_array($setting('active_public_theme'), [null, 'default'], true) && $setting('public_theme_settings_second-fixture') === null, 'Saving them leaves the other theme inactive and its settings unsaved');
    $refusals('default', ['second-fixture' => 'for the installed theme that is not active']);
    bts_check($shown()['slug'] === 'default', 'Midnight Ledger is still the theme Theme Settings shows');
});

bts_section('After Themes activates the second theme', static function () use ($site, &$owner, $save, $setting, $refusals, $shown): void {
    $themes = bts_request($site, '/admin/theme.php', $owner);
    $activate = bts_request($site, '/admin/theme.php', $owner, ['csrf_token' => bts_token($themes['body']), 'theme_action' => 'activate', 'slug' => 'second-fixture']);
    bts_expect($activate['status'] === 302 && $setting('active_public_theme') === 'second-fixture', 'Themes activates the second theme');
    $page = $shown();
    bts_check($page['slug'] === 'second-fixture' && $page['name'] === 'Second Fixture' && $page['labels'] === ['Tone', 'Footer note'], 'Theme Settings shows the second theme\'s settings (' . implode(', ', $page['labels']) . ')');

    // A Theme Settings page opened while Midnight Ledger was active.
    $refusals('second-fixture', ['default' => 'for Midnight Ledger, which is no longer active']);

    [$response, $after] = $save('second-fixture', ['tone' => 'bright', 'footer_note' => 'Kept']);
    $saved = json_decode((string)$setting('public_theme_settings_second-fixture'), true);
    bts_check($response['status'] === 302 && $saved === ['tone' => 'bright', 'footer_note' => 'Kept'] && str_contains($after, 'Theme settings saved.'), 'The second theme\'s settings save');
    bts_check($setting('active_public_theme') === 'second-fixture' && ($shown()['slug'] ?? '') === 'second-fixture', 'The second theme stays active');
});

bts_finish('Theme settings test');
