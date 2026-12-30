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
 * And what a theme that can't be read does to the site (Work 92):
 *
 * - a folder of an installed theme that PHP can't read is an error of that
 *   theme: every page answers, with Midnight Ledger where the theme is the
 *   active one, and Themes, Theme Details and System Check name the folder;
 * - where a layout file of the active theme is gone when the page is made,
 *   that part of the page is core's own, and the error log says why.
 *
 * A page looks through the installed themes once, however often it asks for
 * them, and the request that installs, updates or deletes a theme goes on
 * with the themes as they are then. The active theme is read from the
 * settings each time (Work 92).
 *
 * While the site can't use the chosen theme and Midnight Ledger stands in,
 * Theme Settings says so as Themes does, and a save there stores Midnight
 * Ledger's settings and leaves the choice: once the theme is corrected, it is
 * back (Work 92).
 *
 * A theme's settings with long words in Russian show their labels,
 * descriptions, options and defaults, each cut between letters, and save. A
 * save that can't be written says so and leaves what was stored (Work 92).
 *
 * A theme whose theme.json gives no name, version, author or description goes
 * by its slug, with "Not given" for the rest and a warning of Theme Health
 * for each. It installs, activates and stays in use. Midnight Ledger keeps its
 * name where its own files are gone (Work 92).
 *
 * In Chrome, Midnight Ledger's Content width and Density change the pages
 * their descriptions name, and leave the ones they say they leave (Work 92).
 * That part needs Node.js with playwright-core, and Chrome at
 * BMS_BROWSER_EXECUTABLE or /usr/bin/google-chrome, and is skipped without.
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

/** Copy the declarative fixture theme $slug into the site, as a manual deployment puts it there, and make it the active one. */
function ts_deploy_layout_theme(string $site, string $slug = 'profile-editorial'): void
{
    $root = bts_site($site)['root'];
    $fixture = __DIR__ . '/fixtures/declarative-themes/' . $slug;
    foreach (['theme.json', 'layouts/profile.json', 'layouts/stream-card.json', 'layouts/site-header.json', 'layouts/home.json'] as $file) {
        @mkdir(dirname($root . '/_bonumark_stream/themes/' . $slug . '/' . $file), 0755, true);
        copy($fixture . '/' . $file, $root . '/_bonumark_stream/themes/' . $slug . '/' . $file);
    }
    foreach (['assets/css/theme.css', 'assets/images/screenshot.png'] as $file) {
        @mkdir(dirname($root . '/assets/themes/' . $slug . '/' . $file), 0755, true);
        copy($fixture . '/' . $file, $root . '/assets/themes/' . $slug . '/' . $file);
    }
    bts_run($site, "bms_set_setting('active_public_theme', \$arguments['slug']);", ['slug' => $slug]);
}

bts_section('A theme folder that can\'t be read', static function (): void {
    // Root reads every folder, so the site's server gives root up where the test runs as root.
    $asRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
    $hook = bts_temp_file('hook', '.php');
    file_put_contents($hook, "<?php\nif (function_exists('posix_geteuid') && posix_geteuid() === 0) {\n    posix_setegid(65534);\n    posix_seteuid(65534);\n}\n");
    $site = bts_site_start(['request_hook' => $asRoot ? $hook : '']);
    $root = bts_site($site)['root'];
    ts_deploy_layout_theme($site);
    ts_deploy_layout_theme($site, 'profile-split');
    if ($asRoot) {
        for ($folder = dirname($root); $folder !== dirname(sys_get_temp_dir()) && strlen($folder) > 4; $folder = dirname($folder)) {
            chmod($folder, 0711);
        }
        chmod($hook, 0644);
        bts_capture(['chown', '-R', '65534:65534', $root]);
    }
    $owner = bts_login($site);
    $visit = static function () use ($site, &$owner): array {
        $jar = [];
        $answers = [];
        foreach (['/', '/search?q=a', '/account.php', '/feed.xml'] as $path) {
            $answers[$path] = bts_request($site, $path, $jar);
        }
        foreach (['/admin/theme.php', '/admin/theme-details.php?slug=profile-editorial', '/admin/theme-details.php?slug=profile-split', '/admin/theme-settings.php', '/admin/system-check.php'] as $path) {
            $answers[$path] = bts_request($site, $path, $owner);
        }
        return $answers;
    };
    $wrong = static fn(array $answers): string => implode(', ', array_keys(array_filter($answers, static fn(array $answer): bool => $answer['status'] !== 200)));
    $theme = static fn(array $answers): string => preg_match_all('#/assets/themes/([a-z-]+)/assets/css/#', $answers['/']['body'], $match) ? implode(',', array_unique($match[1])) : 'none';
    $answers = $visit();
    bts_expect($wrong($answers) === '' && $theme($answers) === 'profile-split', 'Every page answers, and Home has the active theme');
    foreach ([
        'assets/themes/profile-editorial/assets/css' => ['of a theme that isn\'t active', 'profile-split'],
        '_bonumark_stream/themes/profile-editorial/layouts' => ['of a theme that isn\'t active', 'profile-split'],
        'assets/themes/profile-split/assets/images' => ['of the active theme', 'default'],
        '_bonumark_stream/themes/profile-split/layouts' => ['of the active theme', 'default'],
        '_bonumark_stream/themes/profile-split' => ['the active theme\'s own', 'default'],
    ] as $folder => [$whose, $shows]) {
        chmod($root . '/' . $folder, 0);
        clearstatcache();
        $answers = $visit();
        chmod($root . '/' . $folder, 0755);
        $slug = explode('/', str_replace('_bonumark_stream/', 'x/', $folder))[2];
        if (str_ends_with($folder, '/' . $slug)) {
            // Nothing says what the theme is, so there are no details of it.
            bts_check($answers['/admin/theme-details.php?slug=' . $slug]['status'] === 404 && count(array_filter($answers, static fn(array $answer): bool => $answer['status'] !== 200)) === 1 && $theme($answers) === $shows, $folder . ', ' . $whose . ', can\'t be read: every page but its Theme Details answers, with Midnight Ledger');
            bts_check(str_contains(html_entity_decode($answers['/admin/theme.php']['body'], ENT_QUOTES, 'UTF-8'), 'The folder ' . $folder . ' can\'t be read.') && str_contains(html_entity_decode($answers['/admin/system-check.php']['body'], ENT_QUOTES, 'UTF-8'), 'Its folder, ' . $folder . ', or its theme.json is missing or can\'t be read.'), 'Themes and System Check name the folder');
            continue;
        }
        bts_check($wrong($answers) === '', $folder . ', ' . $whose . ', can\'t be read: every page answers' . ($wrong($answers) !== '' ? ', but ' . $wrong($answers) : ''));
        bts_check_same($theme($answers), $shows, 'Home\'s theme then');
        $names = array_map(static fn(string $path): bool => str_contains(html_entity_decode($answers[$path]['body'], ENT_QUOTES, 'UTF-8'), 'The folder ' . $folder . ' can\'t be read.'), ['Themes' => '/admin/theme.php', 'Theme Details' => '/admin/theme-details.php?slug=' . $slug, 'System Check' => '/admin/system-check.php']);
        bts_check_same($names, ['Themes' => true, 'Theme Details' => true, 'System Check' => $shows === 'default'], 'Which screens name the folder');
    }
    $answers = $visit();
    bts_check($wrong($answers) === '' && $theme($answers) === 'profile-split', 'Once it can be read again, the theme is back');

    // Such a folder is no hindrance to an update of the theme (Work 93),
    // which System Check asks for: the new one is in place, and what is left
    // of the old one is named in the error log.
    $update = static function (string $version) use ($site): array {
        return (array)bts_run($site, <<<'PHP'
            if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
                posix_setegid(65534);
                posix_seteuid(65534);
            }
            require_once __DIR__ . '/_bonumark_stream/app/theme-installer.php';
            $log = bms_root_path('tmp/theme-update.log');
            @unlink($log);
            ini_set('error_log', $log);
            // As the ZIP is unpacked.
            $unpacked = bms_root_path('tmp/theme-upload-test');
            mkdir($unpacked . '/mine/assets/css', 0755, true);
            file_put_contents($unpacked . '/mine/theme.json', json_encode(['name' => 'Mine', 'slug' => 'mine', 'version' => $arguments['version'], 'author' => 'Bonumark test', 'description' => 'A theme to update.', 'assets' => ['css' => ['assets/css/theme.css']]]));
            file_put_contents($unpacked . '/mine/assets/css/theme.css', 'body { color: #00' . $arguments['version'][0] . "; }\n");
            try {
                $said = bms_theme_installer_install_candidate(bms_theme_installer_find_manifest_candidates($unpacked)[0], true, true)['version'];
            } catch (Throwable $e) {
                $said = $e->getMessage();
            }
            bms_theme_installer_remove_directory($unpacked);
            bts_out([$said, (string)@file_get_contents($log)]);
            PHP, ['version' => $version]);
    };
    [$said] = $update('1.0.0');
    bts_expect($said === '1.0.0' && is_file($root . '/_bonumark_stream/themes/mine/theme.json'), 'A theme is installed (' . $said . ')');
    foreach (['2.0.0' => '_bonumark_stream/themes/mine/extra', '3.0.0' => 'assets/themes/mine/extra'] as $version => $folder) {
        mkdir($root . '/' . $folder);
        file_put_contents($root . '/' . $folder . '/note.txt', 'x');
        if ($asRoot) {
            bts_capture(['chown', '-R', '65534:65534', $root . '/' . $folder]);
        }
        chmod($root . '/' . $folder, 0);
        [$said, $log] = $update((string)$version);
        clearstatcache();
        $installed = json_decode((string)@file_get_contents($root . '/_bonumark_stream/themes/mine/theme.json'), true)['version'] ?? '';
        $left = array_map('basename', glob($root . '/_bonumark_stream/tmp/theme-backup-*') ?: []);
        bts_check($installed === $version && str_contains((string)@file_get_contents($root . '/assets/themes/mine/assets/css/theme.css'), '#00' . $version[0]) && !file_exists($root . '/' . $folder), 'A theme with a folder that can\'t be read, ' . $folder . ', is updated (' . $said . ')');
        bts_check(count($left) === 1 && str_contains($log, 'Delete _bonumark_stream/tmp/' . $left[0] . ' by hand.'), 'What is left of the old one is named in the error log (' . bts_show([$left, $log]) . ')');
        $answers = $visit();
        bts_check($theme($answers) === 'mine' && !str_contains(html_entity_decode($answers['/admin/system-check.php']['body'], ENT_QUOTES, 'UTF-8'), 'can\'t be read'), 'Home shows it, and System Check has nothing to say of it');
        foreach ($left as $name) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/_bonumark_stream/tmp/' . $name, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST, RecursiveIteratorIterator::CATCH_GET_CHILD) as $item) {
                $item->isDir() && chmod($item->getPathname(), 0755);
            }
            bts_remove_tree($root . '/_bonumark_stream/tmp/' . $name);
        }
    }
    bts_site_stop($site);
});

bts_section('A layout file that is gone when the page is made', static function (): void {
    $site = bts_site_start();
    ts_deploy_layout_theme($site);
    $errors = bts_temp_file('errors', '.log');
    $made = bts_run($site, <<<'PHP'
        ini_set('log_errors', '1');
        ini_set('error_log', $arguments['errors']);
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        bms_upsert_database_content(['slug' => 'a-post', 'title' => 'A post', 'description' => '', 'body' => 'A post.', 'date' => date('Y-m-d'), 'stream_created_at' => date('Y-m-d H:i:s')], 'published', 'a-post.md', (int)$pdo->query('SELECT id FROM `' . $prefix . 'users` LIMIT 1')->fetchColumn());
        // The page has read the theme: then the file goes, as while the theme is updated.
        $theme = bms_active_public_theme();
        $data = ['theme' => $theme, 'site_name' => 'Fixture', 'items_html' => '<p>The posts.</p>', 'composer_html' => '', 'pagination_html' => ''];
        $before = bms_render_public_theme_layout_surface('home', $data, $theme);
        unlink(bms_themes_path('profile-editorial/layouts/home.json'));
        $card = bms_render_public_theme_layout_surface('stream-card', ['theme' => $theme], $theme);
        try {
            $after = bms_render_public_theme_layout_surface('home', $data, $theme) ?? 'core\'s own';
            bms_render_public_theme_layout_surface('home', $data, $theme);
            $page = (string)bms_render_public_theme_template('home', $data);
        } catch (Throwable $e) {
            $after = get_class($e) . ': ' . $e->getMessage();
            $page = '';
        }
        bts_out([str_contains((string)$before, 'data-bms-layout="home"'), str_contains((string)$card, 'data-bms-layout="stream-card"'), $after, str_contains($page, '<p>The posts.</p>')]);
        PHP, ['errors' => $errors]);
    bts_check_same($made, [true, true, 'core\'s own', true], 'The theme\'s own Home before, its Stream Card after, what Home gets then, and whether Home holds the posts');
    bts_check_same(substr_count((string)file_get_contents($errors), 'Active theme is missing declared layout file: layouts/home.json.'), 1, 'Times the error log says why');
    bts_site_stop($site);
});

bts_section('A page looks through the installed themes once', static function (): void {
    $site = bts_site_start();
    ts_deploy_layout_theme($site);
    $seen = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        require_once __DIR__ . '/_bonumark_stream/app/theme-installer.php';
        $slugs = static fn(): string => implode(',', array_keys(bms_public_theme_packages()));
        $o = ['at first' => $slugs()];
        // What another request changes meanwhile, this one doesn't look for.
        rename(bms_themes_path('profile-editorial'), bms_themes_path('moved-away'));
        $o['kept for the page'] = $slugs();
        $o['the active theme'] = bms_active_public_theme_slug();
        bms_set_setting('active_public_theme', 'default');
        $o['after the setting changed'] = bms_active_public_theme_slug();
        rename(bms_themes_path('moved-away'), bms_themes_path('profile-editorial'));
        bms_set_setting('active_public_theme', 'profile-editorial');
        // What this request changes, it sees.
        $made = static function (string $slug, string $version, string $css): array {
            $folder = bms_root_path('tmp/ts-' . bin2hex(random_bytes(4)));
            mkdir($folder . '/assets/css', 0755, true);
            file_put_contents($folder . '/theme.json', json_encode(['name' => 'Made', 'slug' => $slug, 'version' => $version, 'author' => 'Someone', 'description' => 'A theme.', 'assets' => ['css' => ['assets/css/theme.css'], 'images' => [], 'fonts' => []]]));
            file_put_contents($folder . '/assets/css/theme.css', $css);
            return ['manifest' => $folder . '/theme.json', 'private_root' => $folder, 'public_root' => $folder, 'package_root' => $folder];
        };
        $state = static fn(): array => [$slugs(), (string)(bms_public_theme_packages()['made']['version'] ?? ''), bms_active_public_theme_slug(), preg_replace('/^.*[?&]/s', '', bms_public_theme_asset_url('assets/css/theme.css', 'made'))];
        bms_theme_installer_install_candidate($made('made', '1.0.0', 'body{}'), false, true);
        $o['installed'] = $state();
        bms_theme_installer_install_candidate($made('made', '2.0.0', 'main{}'), true, true);
        $o['updated'] = $state();
        try {
            bms_theme_installer_install_candidate($made('made', '3.0.0', '@import url(https://fonts.example/a.css);'), true, true);
        } catch (RuntimeException $e) {
        }
        $o['refused update'] = $state();
        bms_set_setting('active_public_theme', 'default');
        bms_delete_public_theme('made');
        $o['deleted'] = $state();
        bts_out($o);
        PHP);
    $print = static fn(string $css): string => 'h=' . substr(hash('sha256', $css), 0, 16);
    bts_check_same($seen, [
        'at first' => 'default,profile-editorial', 'kept for the page' => 'default,profile-editorial', 'the active theme' => 'profile-editorial', 'after the setting changed' => 'default',
        'installed' => ['default,made,profile-editorial', '1.0.0', 'made', $print('body{}')],
        'updated' => ['default,made,profile-editorial', '2.0.0', 'made', $print('main{}')],
        'refused update' => ['default,made,profile-editorial', '2.0.0', 'made', $print('main{}')],
        'deleted' => ['default,profile-editorial', '', 'default', 'v=' . trim((string)file_get_contents(bts_site($site)['root'] . '/VERSION'))],
    ], 'The themes and the version one request sees');
    bts_site_stop($site);
});

bts_section('Theme Settings while the chosen theme can\'t be used', static function () use ($site, &$owner, $save, $setting, $shown): void {
    $css = bts_site($site)['root'] . '/assets/themes/second-fixture/assets/css/theme.css';
    $was = (string)file_get_contents($css);
    file_put_contents($css, '@import url(https://fonts.example/a.css);');
    $said = static function (string $path) use ($site, &$owner): string {
        preg_match_all('#<div class="notice-copy">(.*?)</div>#s', bts_request($site, $path, $owner)['body'], $notices);
        return trim((string)preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(implode(' ', $notices[1])), ENT_QUOTES, 'UTF-8')));
    };
    $reason = 'Second Fixture is chosen, but the site can\'t use it.assets/css/theme.css names an address outside the theme';
    bts_check(str_contains($said('/admin/theme.php'), $reason) && str_contains($said('/admin/theme-settings.php'), $reason), 'Themes and Theme Settings say that the chosen theme can\'t be used, and why (' . $said('/admin/theme-settings.php') . ')');
    bts_check_same($shown()['slug'], 'default', 'The theme whose settings the page shows');
    [$response, $after] = $save('default', ['accent' => 'indigo', 'density' => 'open', 'content_width' => 'standard', 'menu_label' => 'Contents']);
    $saved = json_decode((string)$setting('public_theme_settings_default'), true);
    bts_check_same([str_contains($after, 'Theme settings saved.'), $saved['menu_label'] ?? '', $setting('active_public_theme')], [true, 'Contents', 'second-fixture'], 'What the save says and stores, and the chosen theme after it');
    file_put_contents($css, $was);
    $jar = [];
    bts_check(str_contains(bts_request($site, '/', $jar)['body'], '/assets/themes/second-fixture/') && !str_contains($said('/admin/theme-settings.php'), 'can\'t use it'), 'Once the theme is corrected, the site shows it again, and Theme Settings says nothing');
});

/** Install a theme from a ZIP through Install Theme, as an owner does, and make it active. Returns the notice. */
$installMade = static function (array $manifest, bool $activate = true) use ($site, &$owner): string {
    $path = bts_temp_file('theme', '.zip');
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('theme.json', (string)json_encode($manifest + ['assets' => ['css' => ['assets/css/theme.css'], 'images' => [], 'fonts' => []]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $zip->addFromString('assets/css/theme.css', "body { color: #000; }\n");
    $zip->close();
    $form = bts_form_fields(bts_request($site, '/admin/theme-install.php', $owner)['body'], 'name="theme_zip"') + ($activate ? ['activate_theme' => '1'] : []);
    bts_request($site, '/admin/theme-install.php', $owner, $form, ['files' => ['theme_zip' => ['made.zip', 'application/zip', (string)file_get_contents($path)]]]);
    preg_match('#<div class="notice-copy">(.*?)</div>#s', bts_request($site, '/admin/theme.php', $owner)['body'], $notice);
    return trim((string)preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($notice[1] ?? ''), ENT_QUOTES, 'UTF-8')));
};

bts_section('A theme\'s settings in Russian', static function () use ($site, &$owner, $installMade, $setting): void {
    $long = 'Ширина колонки на главной странице и на странице записи, если меню открыто, а боковая панель закрыта и прокручена вниз до конца';
    $installMade(['name' => 'Русская', 'slug' => 'russian', 'version' => '1.0.0', 'author' => 'Кто-то', 'description' => 'Тема.', 'settings' => [
        'width' => ['type' => 'select', 'label' => $long, 'description' => str_repeat('Описание ', 40), 'default' => $long, 'options' => [$long => $long, 'b' => 'Узкая']],
        'note' => ['type' => 'text', 'label' => 'Текст', 'default' => str_repeat('ж', 300)],
        'ok' => ['type' => 'text', 'label' => 'Plain', 'default' => 'plain'],
    ]]);
    $page = bts_request($site, '/admin/theme-settings.php', $owner)['body'];
    $cut = mb_substr($long, 0, 120, 'UTF-8');
    preg_match_all('#<div class="appearance-setting-copy">\s*<label for="[^"]*">([^<]*)</label>#', $page, $labels);
    bts_check_same($labels[1], [$cut, 'Текст', 'Plain'], 'The labels');
    bts_check(str_contains($page, '<p class="field-help">' . mb_substr(trim(str_repeat('Описание ', 40)), 0, 255, 'UTF-8') . '</p>'), 'The description shows, cut between letters');
    $form = bts_form_fields($page, 'name="theme_settings');
    bts_check_same([$form['theme_settings[width]'] ?? null, $form['theme_settings[note]'] ?? null], [$cut, str_repeat('ж', 255)], 'The values the form shows at first');
    $save = static function (array $changes) use ($site, &$owner): string {
        $form = bts_form_fields(bts_request($site, '/admin/theme-settings.php', $owner)['body'], 'name="theme_settings');
        $answer = bts_request($site, '/admin/theme-settings.php', $owner, array_merge($form, $changes));
        $body = $answer['status'] === 302 ? bts_request($site, '/admin/theme-settings.php', $owner)['body'] : $answer['body'];
        return preg_match('#<div class="notice-copy">(.*?)</div>#s', $body, $notice) === 1 ? strip_tags($notice[1]) : 'no notice';
    };
    $said = $save(['theme_settings[ok]' => 'changed']);
    $stored = json_decode((string)$setting('public_theme_settings_russian'), true);
    bts_check_same([str_contains($said, 'Theme settings saved.'), $stored], [true, ['width' => $cut, 'note' => str_repeat('ж', 255), 'ok' => 'changed']], 'What a save says and stores');
    // An option of 60 letters or more, as v0.8.11 stored it: cut at 120 bytes.
    bts_run($site, "bms_set_setting('public_theme_settings_russian', json_encode(\$arguments));", ['width' => substr($cut, 0, 120), 'note' => 'n', 'ok' => 'o']);
    $kept = bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/themes.php'; bts_out([bms_public_theme_settings('russian')['width'], bms_sanitize_public_theme_setting_value(['type' => 'select', 'default' => 'b', 'options' => [\$arguments['long'] => 'x', 'b' => 'y']], substr(\$arguments['long'], 0, 120))]);", ['long' => $long]);
    bts_check_same($kept, [$cut, $long], 'A long option chosen before the upgrade is still the chosen one');
    bts_run($site, "bms_set_setting('public_theme_settings_russian', json_encode(\$arguments));", $stored);
    $said = $save(['theme_settings[ok]' => "caf\xE9"]);
    bts_check_same([str_contains($said, 'Theme settings were not saved because one of them holds text that is not UTF-8.'), json_decode((string)$setting('public_theme_settings_russian'), true)], [true, $stored], 'What a save that can\'t be written says, and what is stored then');
});

bts_section('A theme that names nothing', static function () use ($site, &$owner, $installMade, $setting): void {
    bts_check(str_starts_with($installMade(['slug' => 'noname']), 'DoneTheme installed: noname, with no version given. It is now active.'), 'It installs, by its slug');
    $text = static fn(string $path): string => trim((string)preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', bts_request($site, $path, $owner)['body'])), ENT_QUOTES, 'UTF-8')));
    preg_match_all('#<h2 class="heading-flush">([^<]*)</h2>#', bts_request($site, '/admin/theme.php', $owner)['body'], $names);
    bts_check_same(array_count_values($names[1])['Midnight Ledger'] ?? 0, 1, 'Themes listed as Midnight Ledger');
    bts_check(in_array('noname', $names[1], true), 'The theme is listed by its slug');
    $details = $text('/admin/theme-details.php?slug=noname');
    bts_check(str_contains($details, 'No description is given.') && str_contains($details, 'Version Not given') && str_contains($details, 'Author Not given'), 'Theme Details says that no version, author or description is given');
    foreach (['name, so the theme goes by its slug', 'version', 'author', 'description'] as $field) {
        bts_check(str_contains($details, 'Warning theme.json gives no ' . $field . '.'), 'Theme Health warns: theme.json gives no ' . $field . '.');
    }
    $jar = [];
    bts_check($setting('active_public_theme') === 'noname' && str_contains(bts_request($site, '/', $jar)['body'], '/assets/themes/noname/'), 'It is in use');
    $manifest = bts_site($site)['root'] . '/_bonumark_stream/themes/default/theme.json';
    rename($manifest, $manifest . '.away');
    preg_match_all('#<h2 class="heading-flush">([^<]*)</h2>#', bts_request($site, '/admin/theme.php', $owner)['body'], $names);
    rename($manifest . '.away', $manifest);
    bts_check(in_array('Midnight Ledger', $names[1], true), 'Midnight Ledger keeps its name while its own theme.json is gone');
});

bts_section('Midnight Ledger\'s settings do what they say, in Chrome', static function (): void {
    if (!bts_node_module('playwright-core')) {
        bts_skip('What Content width and Density change', 'Node.js can\'t load playwright-core');
        return;
    }
    // ActivityPub on, for Following. It answers only for an HTTPS site address.
    $site = bts_site_start(['accounts' => ['reader' => 'commenter'], 'config' => ['base_url' => 'https://stream.example', 'activitypub_enabled' => '1', 'activitypub_paused' => '0', 'activitypub_delivery_suspended' => '0']]);
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $reader = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'reader'")->fetchColumn();
        bms_upsert_database_content(['slug' => 'a-post', 'title' => 'A post', 'description' => '', 'body' => str_repeat('A post with many words. ', 12), 'date' => date('Y-m-d'), 'stream_created_at' => date('Y-m-d H:i:s')], 'published', 'a-post.md', $owner);
        bms_upsert_database_content(['slug' => 'a-page', 'title' => 'A Page', 'content_type' => 'page', 'description' => '', 'body' => str_repeat('A Page with many words. ', 40), 'date' => date('Y-m-d')], 'pages/published', 'a-page.md', $owner);
        $post = (int)$pdo->query('SELECT id FROM `' . $prefix . "posts` WHERE slug = 'a-post'")->fetchColumn();
        $pdo->prepare('INSERT INTO `' . $prefix . "comments` (post_id, post_slug, user_id, body, status, created_at, updated_at) VALUES (?, 'a-post', ?, 'A comment.', 'approved', NOW(), NOW())")->execute([$post, $reader]);
        PHP);
    $pages = ['Home' => '/', 'a post and its comments' => '/stream/a-post/', 'a Page' => '/pages/a-page/', 'a Profile' => '/profile/owner', 'search' => '/search/?q=post', 'the account page' => '/account.php', 'Page not found' => '/stream/no-such-post/', 'Following' => '/following/'];
    $measured = [];
    foreach (['standard' => ['standard', 'comfortable'], 'wide' => ['wide', 'comfortable'], 'compact' => ['standard', 'compact'], 'open' => ['standard', 'open']] as $name => [$width, $density]) {
        bts_run($site, "bms_set_setting('public_theme_settings_default', json_encode(\$arguments));", ['content_width' => $width, 'density' => $density]);
        $result = bts_capture(['node', __DIR__ . '/theme-settings-browser-test.cjs', bts_site($site)['base'], BTS_OWNER_PASSWORD, json_encode($pages)], null, 120);
        $measured[$name] = json_decode(trim($result['stdout']), true);
        bts_expect(is_array($measured[$name]), 'Chrome opened the pages' . (is_array($measured[$name]) ? '' : ' (' . substr($result['stdout'] . $result['stderr'], 0, 800) . ')'));
    }
    $changed = static fn(string $setting, string $part): array => array_values(array_filter(array_keys($pages), static fn(string $page): bool => $measured[$setting][$page][$part] !== $measured['standard'][$page][$part]));
    bts_check_same($changed('wide', 'content'), ['a Page', 'the account page', 'Page not found'], 'The pages Content width widens');
    bts_check_same($changed('wide', 'header'), ['a Page', 'the account page', 'Page not found'], 'The pages whose header it widens');
    bts_check_same($changed('wide', 'footer'), array_keys($pages), 'The pages whose footer it widens');
    bts_check_same([$changed('compact', 'spacing'), $changed('open', 'spacing')], array_fill(0, 2, ['search', 'the account page', 'Page not found']), 'The pages whose panels Density spaces');
    $settings = json_decode((string)file_get_contents(bts_site($site)['root'] . '/_bonumark_stream/themes/default/theme.json'), true)['settings'];
    bts_check_same([$settings['content_width']['description'], $settings['density']['description']], [
        'On wide screens, sets the width of Pages, the account page and Page not found, with their header, and of every page\'s footer. The stream, posts, comments, Profiles, search and Following keep their own width.',
        'Sets the space inside the panels of search, the account page, and notices such as Page not found or an empty stream. Posts, Pages, Profiles, comments and Following keep their own spacing.',
    ], 'What the two settings say');
    bts_site_stop($site);
});

bts_finish('Theme settings test');
