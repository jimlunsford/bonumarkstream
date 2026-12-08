<?php
/**
 * Palette consistency regression test (Work 56).
 *
 * The Admin palette is black, white, and neutral gray, with hue only for
 * status, and every Admin color comes from the --admin-* tokens in
 * assets/admin-shell.css. Disposable installs are opened in Chrome, which
 * records every color each state renders that is not the value of an
 * --admin-* token where it is used:
 *
 * - the installer: the setup key, a wrong key, the welcome screen, the
 *   database step with and without a connection error, site setup with and
 *   without an error, and the installer's error page.
 *
 * - the Bonumark Preview bar on Admin previews of a published post and Page.
 *
 * An Admin preview must draw the theme page as its live page does: it keeps
 * the live page's body classes and adds only the preview classes, every
 * element of the site header (its width included), the content, and the site
 * footer has the same computed layout and look, and the preview bar keeps its
 * look.
 *
 * - the warning notices on a trashed image with unconfirmed metadata, an
 *   unavailable revision and its comparison, and your own account, and an
 *   info notice, which is titled Note.
 *
 * Midnight Ledger defines --ledger-text-strong, and the Profile headline and
 * featured item titles that use it meet WCAG AA.
 *
 * - the editor in Visual, Markdown, and Preview mode, the media picker, the
 *   keyboard shortcuts dialog, Screen Controls, a chosen place and the Add a
 *   place dialog in Location, and the autosave recovery banner. Behind the
 *   Add a place dialog is the editor under the --admin-overlay token.
 *
 * - the media picker in the Stream Post editor and the Page editor, whose
 *   upload drop zones have a --admin-border-strong border at 3:1 or more.
 *
 * The record lists of Stream posts, Pages and Comments: Select all checks
 * every record of its own list and clears them; an Actions menu opens below
 * its button, lined up with it, without changing its record's height, in
 * front of the record after it, and closes when another opens, on Escape
 * (focus returns to its button) and on a click outside. Each status filter of
 * Comments and Accounts is a row at least 44px tall with its label, then its
 * count at the row's gap, in bold tabular figures.
 *
 * It also checks that the Visual pane of the editor uses the Admin font, and
 * that the installed-app colors default to black: the
 * installer stores #000000, and the theme-color meta tag, the manifest, and
 * the icons generated from a Site Identity favicon use it. A new background
 * color gives the generated icons new addresses.
 *
 * BMS_PALETTE_TEST_SOURCE optionally selects the application tree to test,
 * for example a checkout of an earlier commit. Requires Chrome and the
 * playwright-core module (NODE_PATH), and BMS_DB_* with
 * BMS_DB_DANGER_RESET=1. BMS_PALETTE_REPORT optionally names a directory to
 * keep the browser log, the recorded colors, and a screenshot of every state
 * at 1440 x 900 and 390 x 844.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_PALETTE_TEST_SOURCE') ?: dirname(__DIR__);
$keepReport = (string)getenv('BMS_PALETTE_REPORT') !== '';
$report = $keepReport ? (string)getenv('BMS_PALETTE_REPORT') : sys_get_temp_dir() . '/bms-palette-' . bin2hex(random_bytes(4));
@mkdir($report, 0700, true);

/** Run one browser scenario against a site and return what it recorded. */
function palette_browser(string $scenario, string $site, string $report, array $arguments = []): array
{
    $log = $report . '/browser-' . $scenario . '.log';
    $status = bts_command(['node', __DIR__ . '/palette-browser-test.cjs', $scenario, bts_site($site)['base'], $report, json_encode($arguments, JSON_UNESCAPED_SLASHES)], $log)['status'];
    $results = json_decode((string)@file_get_contents($report . '/results-' . $scenario . '.json'), true);
    if ($status !== 0 || !is_array($results)) {
        fwrite(STDOUT, (string)@file_get_contents($log));
    }
    bts_check($status === 0 && is_array($results), 'Chrome completed the ' . $scenario . ' scenario (' . implode(', ', (array)($results['steps'] ?? [])) . ')');
    return is_array($results) ? $results : [];
}

/** Check that a recorded state renders only --admin-* token colors at both sizes. */
function palette_expect_tokens(array $results, string $state, string $label): void
{
    $entry = $results['states'][$state] ?? null;
    $problems = [];
    foreach (['desktop', 'phone'] as $size) {
        $scan = $entry['sizes'][$size] ?? null;
        if (!is_array($scan) || isset($scan['missing']) || (int)($scan['checked'] ?? 0) === 0) {
            $problems[] = $size . ': not rendered' . (isset($scan['missing']) ? ' (' . $scan['missing'] . ')' : '');
            continue;
        }
        foreach ((array)$scan['violations'] as $violation) {
            $problems[] = $size . ': ' . $violation;
        }
    }
    $count = count($problems);
    bts_check($count === 0, $label . ($count === 0 ? '' : ' (' . $count . ' outside the palette, such as ' . implode('; ', array_slice($problems, 0, 4)) . ')'));
}

function palette_node_ready(): bool
{
    return bts_check(bts_node_module('playwright-core'), 'Node.js can load playwright-core (set NODE_PATH)');
}

if (!palette_node_ready()) {
    bts_finish('Palette consistency test');
}

bts_section('Installer (K3)', static function () use ($source, $report): void {
    $site = bts_site_start(['source' => $source, 'install' => false]);
    $root = bts_site($site)['root'];
    $cookies = [];
    bts_request($site, '/install.php', $cookies);
    $keyFile = (string)@file_get_contents($root . '/_bonumark_stream/setup-key.php');
    $key = preg_match('/^ \* Setup key: ([A-Za-z0-9-]+)\s*$/m', $keyFile, $match) === 1 ? $match[1] : '';
    if (!bts_check($key !== '', 'The installer wrote a setup key')) {
        return;
    }
    $results = palette_browser('installer', $site, $report, [
        'key' => $key,
        'password' => BTS_OWNER_PASSWORD,
        'db' => ['host' => (string)getenv('BMS_DB_HOST') . ((string)getenv('BMS_DB_PORT') !== '' ? ':' . getenv('BMS_DB_PORT') : ''), 'name' => (string)getenv('BMS_DB_NAME'),
            'user' => (string)getenv('BMS_DB_USER'), 'password' => (string)getenv('BMS_DB_PASS'), 'prefix' => bts_site($site)['prefix']],
    ]);
    foreach ([
        'installer-setup-key' => 'The setup key screen',
        'installer-setup-key-error' => 'The setup key screen with a wrong key',
        'installer-welcome' => 'The welcome screen',
        'installer-database' => 'The database step',
        'installer-database-error' => 'The database step with a connection error',
        'installer-setup' => 'The site setup step',
        'installer-setup-error' => 'The site setup step with an error',
    ] as $state => $label) {
        palette_expect_tokens($results, $state, $label . ' renders only --admin-* token colors');
    }
    bts_check(preg_match('#/admin(?:/|$)#', (string)($results['values']['installedUrl'] ?? '')) === 1, 'The install completes and opens Admin');
    // K4: a fresh install stores black installed-app colors.
    $stored = [];
    $setting = bts_pdo()->prepare('SELECT setting_value FROM `' . bts_site($site)['prefix'] . 'settings` WHERE setting_key = ?');
    foreach (['pwa_theme_color', 'pwa_background_color'] as $key) {
        $setting->execute([$key]);
        $stored[$key] = (string)$setting->fetchColumn();
    }
    bts_check($stored === ['pwa_theme_color' => '#000000', 'pwa_background_color' => '#000000'], 'The installer stores #000000 for the installed-app theme and background colors (' . json_encode($stored) . ')');

    // The installer's error page, shown when it cannot write its setup key.
    $broken = bts_site_start(['source' => $source, 'install' => false]);
    mkdir(bts_site($broken)['root'] . '/_bonumark_stream/setup-key.php', 0700);
    $error = palette_browser('installer-error', $broken, $report);
    bts_check((int)($error['values']['status'] ?? 0) === 503, 'The installer shows its error page when it cannot write the setup key (HTTP ' . (int)($error['values']['status'] ?? 0) . ')');
    palette_expect_tokens($error, 'installer-error-page', 'The installer error page renders only --admin-* token colors');
});

bts_section('Installed-app colors (K4)', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'config' => ['pwa_enabled' => '1']]);
    $root = bts_site($site)['root'];
    $cookies = [];
    $meta = static function () use ($site, &$cookies): array {
        $home = bts_request($site, '/', $cookies);
        preg_match('/<meta name="theme-color" content="([^"]*)">/', $home['body'], $theme);
        preg_match('/<link rel="apple-touch-icon" href="([^"]*)">/', $home['body'], $touch);
        $manifest = json_decode(bts_request($site, '/manifest.php', $cookies)['body'], true);
        return ['theme' => $theme[1] ?? '', 'touch' => html_entity_decode($touch[1] ?? '', ENT_QUOTES, 'UTF-8'), 'manifest' => is_array($manifest) ? $manifest : []];
    };
    /** The color of an icon's top left pixel, as #rrggbb. */
    $corner = static function (string $url) use ($site, &$cookies): string {
        $path = substr($url, strlen(bts_site($site)['path']));
        $icon = bts_request($site, $path, $cookies);
        $image = $icon['status'] === 200 ? @imagecreatefromstring($icon['body']) : false;
        if ($image === false) {
            return 'HTTP ' . $icon['status'];
        }
        $rgb = imagecolorsforindex($image, imagecolorat($image, 0, 0));
        return sprintf('#%02x%02x%02x', $rgb['red'], $rgb['green'], $rgb['blue']);
    };

    $fresh = $meta();
    bts_check($fresh['theme'] === '#000000', 'The theme-color meta tag of a fresh install is #000000 (' . $fresh['theme'] . ')');
    bts_check(($fresh['manifest']['theme_color'] ?? '') === '#000000' && ($fresh['manifest']['background_color'] ?? '') === '#000000',
        'The manifest of a fresh install has theme_color and background_color #000000 (' . ($fresh['manifest']['theme_color'] ?? '') . ', ' . ($fresh['manifest']['background_color'] ?? '') . ')');

    // A Site Identity favicon with a transparent corner: the generated icon
    // shows the background color there.
    $favicon = imagecreatetruecolor(64, 64);
    imagesavealpha($favicon, true);
    imagealphablending($favicon, false);
    imagefill($favicon, 0, 0, imagecolorallocatealpha($favicon, 0, 0, 0, 127));
    imagefilledrectangle($favicon, 16, 16, 47, 47, imagecolorallocatealpha($favicon, 255, 255, 255, 0));
    @mkdir($root . '/media/site', 0700, true);
    imagepng($favicon, $root . '/media/site/palette-icon.png');
    bts_run($site, <<<'PHP'
        $pdo->prepare('INSERT INTO `' . $prefix . "settings` (setting_key, setting_value, updated_at) VALUES ('site_favicon_path', 'media/site/palette-icon.png', UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute();
        PHP);
    $withIcon = $meta();
    $icons = array_column((array)($withIcon['manifest']['icons'] ?? []), 'src');
    $generated = array_values(array_filter($icons, static fn(string $src): bool => str_contains($src, 'pwa-icon.php')));
    $colors = array_map($corner, array_merge($generated, [$withIcon['touch']]));
    bts_check(count($generated) === 2 && str_contains($withIcon['touch'], 'pwa-icon.php') && array_unique($colors) === ['#000000'],
        'The generated 192, 512, and Apple touch icons are drawn on #000000 (' . implode(', ', $colors) . ')');

    // A new background color gives the generated icons new addresses, so a
    // browser that kept an icon for a year under its address fetches it again.
    bts_run($site, <<<'PHP'
        $pdo->prepare('INSERT INTO `' . $prefix . "settings` (setting_key, setting_value, updated_at) VALUES ('pwa_background_color', '#336699', UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute();
        PHP);
    $recolored = $meta();
    $newIcons = array_values(array_filter(array_column((array)($recolored['manifest']['icons'] ?? []), 'src'), static fn(string $src): bool => str_contains($src, 'pwa-icon.php')));
    $newColors = array_map($corner, array_merge($newIcons, [$recolored['touch']]));
    bts_check(count($newIcons) === 2 && array_intersect($newIcons, $generated) === [] && $recolored['touch'] !== $withIcon['touch'] && array_unique($newColors) === ['#336699'],
        'A new background color gives the generated icons new addresses, drawn on it (' . implode(', ', $newColors) . ')');
});

bts_section('Editor (K5, L26)', static function () use ($source, $report): void {
    $site = bts_site_start(['source' => $source]);
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $body = "\nA first paragraph in the Visual pane.\n\n## A heading\n\nA second paragraph with **bold** text.\n\n- One item\n- Another item\n";
        $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, 'Palette Post', 'palette-post', 'published', 'stream', '', ?, '{}', 'Stream', 'stream', 'content/published/palette-post.md', NULL, '2026-01-05', NULL, ?, '2026-01-05 09:00:00', '2026-01-05 09:00:00', '2026-01-05 09:00:00')")
            ->execute([$owner, $body, hash('sha256', $body)]);
        bms_stream_sort_keys_fill_missing();
        $pdo->exec('INSERT INTO `' . $prefix . "places` (name, category, area_label, locality, region, country, latitude, longitude, default_display_mode, created_at, updated_at) VALUES ('Palette Park', 'park', 'Downtown', 'Phoenix', 'Arizona', 'United States', 33.4484000, -112.0740000, 'exact', NOW(), NOW())");
        PHP);
    $results = palette_browser('editor', $site, $report, ['password' => BTS_OWNER_PASSWORD, 'post' => 'palette-post', 'states' => true]);
    $fonts = (array)($results['values']['fonts'] ?? []);
    $admin = (string)($fonts['admin'] ?? '');
    $text = array_unique(array_merge([(string)($fonts['visual'] ?? '')], (array)($fonts['visualText'] ?? [])));
    bts_check($admin !== '' && count((array)($fonts['visualText'] ?? [])) >= 4 && $text === [$admin],
        'The Visual pane and its paragraphs and list items use the Admin font (' . $admin . ' / ' . implode(' | ', $text) . ')');
    $states = [
        'editor-visual' => 'The editor in Visual mode',
        'editor-markdown' => 'The editor in Markdown mode',
        'editor-preview' => 'The editor in Preview mode',
        'editor-media-picker' => 'The media picker',
        'editor-shortcuts' => 'The keyboard shortcuts dialog',
        'editor-screen-controls' => 'Screen Controls',
        'editor-place-selected' => 'A chosen place in Location',
        'editor-place-dialog' => 'The Add a place dialog',
        'editor-autosave-banner' => 'The autosave recovery banner',
    ];
    foreach ($states as $state => $label) {
        palette_expect_tokens($results, $state, $label . ' draws only --admin-* token colors');
    }

    // Behind the Add a place dialog is the editor under the --admin-overlay
    // token, with the pointer on the dialog and on the backdrop: the backdrop
    // has that color, and no pixel outside the dialog is brighter than white
    // under it.
    $backdrop = (array)($results['values']['placeBackdrop'] ?? []);
    $scale = max(1, (int)($backdrop['scale'] ?? 1));
    $problems = [];
    $checked = 0;
    foreach (['desktop', 'phone'] as $size) {
        $entry = (array)($backdrop[$size] ?? []);
        $dialog = (array)($entry['dialog'] ?? []);
        foreach (['rest', 'hover'] as $state) {
            $probe = (array)($entry[$state] ?? []);
            $background = (string)($probe['background'] ?? '');
            $overlay = (string)($probe['overlay'] ?? '');
            if ($background === '' || $background !== $overlay) {
                $problems[] = $size . ' ' . $state . ': backdrop ' . ($background ?: 'missing') . ', --admin-overlay ' . ($overlay ?: 'missing');
            }
            $image = isset($probe['screenshot']) ? @imagecreatefrompng($report . '/' . $probe['screenshot']) : false;
            if ($image === false || $dialog === [] || preg_match('/rgba?\(([\d.]+), ([\d.]+), ([\d.]+)(?:, ([\d.]+))?\)/', $overlay, $color) !== 1) {
                $problems[] = $size . ' ' . $state . ': no screenshot or overlay to measure';
                continue;
            }
            $alpha = (float)($color[4] ?? 1);
            $limit = (int)ceil(max((float)$color[1], (float)$color[2], (float)$color[3]) * $alpha + 255 * (1 - $alpha)) + 1;
            $left = (int)floor($dialog['x'] * $scale) - 1;
            $top = (int)floor($dialog['y'] * $scale) - 1;
            $right = (int)ceil(($dialog['x'] + $dialog['width']) * $scale) + 1;
            $bottom = (int)ceil(($dialog['y'] + $dialog['height']) * $scale) + 1;
            $brightest = 0;
            for ($y = 0; $y < imagesy($image); $y += $scale) {
                for ($x = 0; $x < imagesx($image); $x += $scale) {
                    if ($x >= $left && $x <= $right && $y >= $top && $y <= $bottom) {
                        continue;
                    }
                    $rgb = imagecolorat($image, $x, $y);
                    $brightest = max($brightest, ($rgb >> 16) & 255, ($rgb >> 8) & 255, $rgb & 255);
                    $checked++;
                }
            }
            if ($brightest > $limit) {
                $problems[] = $size . ' ' . $state . ': a pixel outside the dialog has a channel of ' . $brightest . ', above ' . $limit;
            }
        }
    }
    bts_check($problems === [] && $checked > 0, 'Behind the Add a place dialog is the editor under --admin-overlay, with the pointer on the dialog and on the backdrop (' . ($problems === [] ? $checked . ' pixels checked' : implode('; ', $problems)) . ')');
});

bts_section('Drop zones (L26)', static function () use ($source, $report): void {
    $site = bts_site_start(['source' => $source]);
    // A saved Stream Post: new posts start in the composer, not the editor.
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $body = "A post with media to add.\n";
        $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, 'Drop Zone Post', 'dropzone-post', 'draft', 'stream', '', ?, '{}', 'Stream', 'stream', 'content/drafts/dropzone-post.md', NULL, '2026-01-06', NULL, ?, '2026-01-06 09:00:00', '2026-01-06 09:00:00', NULL)")
            ->execute([$owner, $body, hash('sha256', $body)]);
        bms_stream_sort_keys_fill_missing();
        PHP);
    $targets = [
        ['name' => 'post', 'label' => 'the Stream Post editor', 'url' => '/admin/edit.php?type=draft&file=dropzone-post.md', 'record' => 'dropzone-post'],
        ['name' => 'page', 'label' => 'the Page editor', 'url' => '/admin/page-new.php', 'record' => 'dropzone-page'],
    ];
    $results = palette_browser('dropzones', $site, $report, ['password' => BTS_OWNER_PASSWORD, 'targets' => $targets]);
    /** The WCAG contrast ratio of two rgb() colors. */
    $contrast = static function (string $first, string $second): float {
        $luminance = static function (string $color): float {
            preg_match('/rgba?\(([\d.]+), ([\d.]+), ([\d.]+)/', $color, $parts);
            $channels = array_map(static function (string $value): float {
                $value = (float)$value / 255;
                return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
            }, array_slice($parts + ['0', '0', '0', '0'], 1, 3));
            return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
        };
        $values = [$luminance($first), $luminance($second)];
        return (max($values) + 0.05) / (min($values) + 0.05);
    };
    foreach ($targets as $target) {
        $zone = (array)($results['values']['dropzones'][$target['name']] ?? []);
        $borders = array_unique((array)($zone['border'] ?? []));
        $border = count($borders) === 1 ? (string)$borders[0] : '';
        $ratio = $border !== '' ? $contrast($border, (string)($zone['background'] ?? '')) : 0.0;
        bts_check($border !== '' && ($zone['style'] ?? '') === 'dashed' && $ratio >= 3.0 && $border === ($zone['token'] ?? null),
            'The upload drop zone in ' . $target['label'] . ' has a dashed --admin-border-strong border at 3:1 or more against its background (' . ($border ?: implode(' / ', $borders)) . ' on ' . ($zone['background'] ?? '') . ', ' . number_format($ratio, 2) . ':1)');
        palette_expect_tokens($results, $target['record'], 'The media picker in ' . $target['label'] . ' draws only --admin-* token colors');
    }
});

bts_section('Preview (L24)', static function () use ($source, $report): void {
    $site = bts_site_start(['source' => $source]);
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $body = "\nA paragraph in a previewed post.\n\n## A heading\n\nA second paragraph with **bold** text and [a link](https://example.com/).\n\n- One item\n- Another item\n";
        $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, 'Preview Post', 'preview-post', 'published', 'stream', '', ?, '{}', 'Stream', 'stream', 'content/published/preview-post.md', NULL, '2026-01-06', NULL, ?, '2026-01-06 09:00:00', '2026-01-06 09:00:00', '2026-01-06 09:00:00')")
            ->execute([$owner, $body, hash('sha256', $body)]);
        bms_stream_sort_keys_fill_missing();
        bms_upsert_database_content(['slug' => 'preview-page', 'title' => 'Preview Page', 'description' => '', 'date' => '2026-01-06',
            'body' => "A paragraph in a previewed Page.\n\n## A heading\n\nA second paragraph with **bold** text and [a link](https://example.com/).\n"], 'pages/published', 'preview-page.md', $owner);
        PHP);
    $targets = [
        ['name' => 'post', 'label' => 'Stream Post', 'permalink' => '/stream/preview-post/', 'preview' => '/admin/preview.php?type=published&file=preview-post.md', 'content' => '.stream-card-content', 'record' => 'preview'],
        ['name' => 'page', 'label' => 'Page', 'permalink' => '/pages/preview-page/', 'preview' => '/admin/preview.php?type=page-published&file=preview-page.md', 'content' => '.site-page-card', 'record' => 'preview-page'],
    ];
    $results = palette_browser('preview', $site, $report, ['password' => BTS_OWNER_PASSWORD, 'targets' => $targets]);
    $added = array_values(array_diff((array)($results['values']['stylesheets'] ?? []), (array)($results['values']['liveStylesheets'] ?? [])));
    bts_check($added === ['/assets/admin-shell.css', '/assets/admin-preview-bar.css'], 'The preview adds only the preview bar\'s stylesheets to the theme page (' . implode(', ', $added) . ')');
    /**
     * Compare two recorded layouts of a region at both sizes, matching each
     * element by its tag, classes, and place. Returns the elements compared and
     * the differences.
     */
    $compare = static function (array $layout, string $from, string $to, string $region): array {
        $differences = [];
        $matched = 0;
        foreach (['desktop', 'phone'] as $size) {
            $before = (array)($layout[$size][$from][$region] ?? []);
            $after = (array)($layout[$size][$to][$region] ?? []);
            foreach (array_intersect_key($before, $after) as $key => $styles) {
                $matched++;
                $changed = [];
                foreach ((array)$styles as $property => $value) {
                    if (($after[$key][$property] ?? null) !== $value) {
                        $changed[] = $property . ' ' . $value . ' -> ' . ($after[$key][$property] ?? '(none)');
                    }
                }
                if ($changed !== []) {
                    $differences[] = $size . ' ' . $key . ': ' . implode(', ', array_slice($changed, 0, 3)) . (count($changed) > 3 ? ' (+' . (count($changed) - 3) . ')' : '');
                }
            }
        }
        return [$matched, $differences];
    };
    $summary = static fn(int $matched, array $differences): string => $matched . ' elements compared'
        . ($differences === [] ? '' : '; ' . count($differences) . ' differ, such as ' . implode('; ', array_slice($differences, 0, 4)));

    foreach ($targets as $target) {
        $layout = (array)($results['values']['layout'][$target['name']] ?? []);
        // The stylesheets the preview adds for its bar change nothing else.
        [$matched, $differences] = $compare($layout, 'bare', 'preview', 'page');
        bts_check($matched > 0 && $differences === [], 'The preview bar\'s stylesheets change no element of the ' . $target['label'] . ' preview (' . $summary($matched, $differences) . ')');

        // A preview keeps the live page's body classes and adds the preview's.
        $classes = (array)($results['values']['bodyClasses'][$target['name']] ?? []);
        $live = (array)($classes['live'] ?? []);
        $preview = (array)($classes['preview'] ?? []);
        $missing = array_values(array_diff($live, $preview));
        $added = array_values(array_diff($preview, $live));
        sort($added);
        bts_check($live !== [] && $missing === [] && $added === ['bonumark-preview-mode', 'is-preview-mode'],
            'A ' . $target['label'] . ' preview keeps every body class of its live page and adds only the preview classes (missing: ' . (implode(' ', $missing) ?: 'none') . '; added: ' . (implode(' ', $added) ?: 'none') . ')');

        // The preview draws what it shares with the live page as the live
        // page does, the masthead's width included. A preview leaves out the
        // owner's controls and renders the comments without them.
        foreach (['header' => 'the site header', 'content' => 'the content', 'footer' => 'the site footer'] as $region => $name) {
            [$matched, $differences] = $compare($layout, 'live', 'preview', $region);
            bts_check($matched > 0 && $differences === [], 'The ' . $target['label'] . ' preview draws ' . $name . ' as its live page does (' . $summary($matched, $differences) . ')');
        }
    }
    palette_expect_tokens($results, 'preview', 'The preview bar draws only --admin-* token colors');
    palette_expect_tokens($results, 'preview-page', 'The preview bar of a Page draws only --admin-* token colors');
    // The bar as cd6c308 drew it, before the preview stopped loading admin.css.
    $font = 'system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif';
    $expected = [
        'bar' => ['display' => 'flex', 'position' => 'sticky', 'top' => '0px', 'z-index' => '9999', 'box-sizing' => 'border-box', 'align-items' => 'center',
            'justify-content' => 'space-between', 'flex-direction' => 'row', 'row-gap' => '16px', 'column-gap' => '16px',
            'padding-top' => '11.2px', 'padding-right' => '16px', 'padding-bottom' => '11.2px', 'padding-left' => '16px', 'margin-top' => '0px', 'margin-bottom' => '0px',
            'background-color' => 'rgb(0, 0, 0)', 'color' => 'rgb(255, 255, 255)', 'border-top-width' => '0px',
            'border-bottom-width' => '1px', 'border-bottom-style' => 'solid', 'border-bottom-color' => 'rgb(38, 38, 38)',
            'font-family' => $font, 'font-size' => '14px', 'line-height' => '19.6px', 'font-weight' => '400'],
        'strong' => ['color' => 'rgb(255, 255, 255)', 'font-weight' => '700', 'font-size' => '14px', 'letter-spacing' => '0.28px', 'font-family' => $font],
        'label' => ['color' => 'rgb(163, 163, 163)', 'font-size' => '14px', 'font-family' => $font],
        'link' => ['color' => 'rgb(255, 255, 255)', 'background-color' => 'rgba(0, 0, 0, 0)', 'text-decoration-line' => 'none',
            'border-top-width' => '1px', 'border-top-style' => 'solid', 'border-top-color' => 'rgb(115, 115, 115)', 'border-top-left-radius' => '999px',
            'padding-top' => '5.6px', 'padding-right' => '11.2px', 'padding-bottom' => '5.6px', 'padding-left' => '11.2px',
            'font-size' => '14px', 'font-weight' => '400', 'font-family' => $font, 'display' => 'block'],
    ];
    $problems = [];
    foreach (['desktop', 'phone'] as $size) {
        $bar = (array)($results['values']['bar'][$size] ?? []);
        foreach ($expected as $part => $styles) {
            foreach ($styles as $property => $value) {
                // At phone width the bar stacks its label over the link.
                $allowed = match (true) {
                    $size === 'phone' && $part === 'bar' && $property === 'flex-direction' => ['column'],
                    // Chrome writes flex-start as flow-start from version 158.
                    $size === 'phone' && $part === 'bar' && $property === 'align-items' => ['flex-start', 'flow-start'],
                    default => [$value],
                };
                $actual = (string)($bar[$part][$property] ?? '(none)');
                if (!in_array($actual, $allowed, true)) {
                    $problems[] = $size . ' ' . $part . ' ' . $property . ' ' . $actual;
                }
            }
        }
    }
    bts_check($problems === [], 'The preview bar keeps its look: a sticky black bar with white text, a gray label, and an outlined Back to Editor link' . ($problems === [] ? '' : ' (' . implode('; ', array_slice($problems, 0, 6)) . ')'));
});

bts_section('Profile (L25)', static function () use ($source, $report): void {
    $site = bts_site_start(['source' => $source]);
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $featured = json_encode([['type' => 'external', 'target' => 'https://example.com/', 'title' => 'A featured link', 'description' => '']], JSON_UNESCAPED_SLASHES);
        $pdo->prepare('INSERT INTO `' . $prefix . "user_profiles` (user_id, headline, about_markdown, location, now_text, cover_image_path, links_json, interests_json, featured_items_json, profile_photos_json, show_post_count, show_comment_count, show_member_since, created_at, updated_at) VALUES (?, 'Writes about palettes and contrast', 'About the owner.', '', '', '', '[]', '[]', ?, '[]', 0, 0, 0, NOW(), NOW()) ON DUPLICATE KEY UPDATE headline = VALUES(headline), about_markdown = VALUES(about_markdown), featured_items_json = VALUES(featured_items_json), updated_at = NOW()")
            ->execute([$owner, $featured]);
        PHP);
    $results = palette_browser('profile', $site, $report, ['profile' => '/profile/owner/']);
    $profile = (array)($results['values']['profile'] ?? []);
    $token = (string)($profile['token'] ?? '');
    bts_check(($profile['defined'] ?? '') !== '' && $token !== '' && $token !== 'rgb(1, 2, 3)', 'Midnight Ledger defines --ledger-text-strong (' . ($profile['defined'] ?? '') . ' = ' . $token . ')');
    /** WCAG contrast ratio of two rgb() colors. */
    $contrast = static function (string $first, string $second): float {
        $luminance = static function (string $color): float {
            preg_match_all('/[\d.]+/', $color, $parts);
            $channels = array_map(static function (string $value): float {
                $value = (float)$value / 255;
                return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
            }, array_slice($parts[0], 0, 3));
            return 0.2126 * ($channels[0] ?? 0) + 0.7152 * ($channels[1] ?? 0) + 0.0722 * ($channels[2] ?? 0);
        };
        $light = max($luminance($first), $luminance($second));
        $dark = min($luminance($first), $luminance($second));
        return ($light + 0.05) / ($dark + 0.05);
    };
    foreach (['headline' => 'The Profile headline', 'featured' => 'A featured item title on the Profile'] as $part => $label) {
        $elements = (array)($profile[$part] ?? []);
        $ratios = array_map(static fn(array $element): float => round($contrast((string)$element['color'], (string)$element['background']), 2), $elements);
        $colors = array_unique(array_column($elements, 'color'));
        bts_check($elements !== [] && $colors === [$token] && min($ratios) >= 4.5,
            $label . ' uses --ledger-text-strong and meets WCAG AA (' . implode(', ', $colors) . ' on ' . implode(', ', array_unique(array_column($elements, 'background'))) . ', ' . implode(', ', $ratios) . ':1)');
    }
});

bts_section('Notices (L33, L37)', static function () use ($source, $report): void {
    $site = bts_site_start(['source' => $source]);
    $root = bts_site($site)['root'];
    @mkdir($root . '/media/2026/01', 0775, true);
    $png = imagecreatetruecolor(8, 8);
    imagepng($png, $root . '/media/2026/01/palette-notice.png');
    $ids = bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $body = "\nA post with an unavailable revision.\n";
        $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, 'Notice Post', 'notice-post', 'published', 'stream', '', ?, '{}', 'Stream', 'stream', 'content/published/notice-post.md', NULL, '2026-01-07', NULL, ?, '2026-01-07 09:00:00', '2026-01-07 09:00:00', '2026-01-07 09:00:00')")
            ->execute([$owner, $body, hash('sha256', $body)]);
        $post = (int)$pdo->lastInsertId();
        bms_stream_sort_keys_fill_missing();
        // A revision whose content was neither stored nor kept as a file.
        $pdo->prepare('INSERT INTO `' . $prefix . "revisions` (post_id, slug, title, status, original_filename, markdown_path, content_body, content_front_matter, content_source, content_hash, author_id, created_at) VALUES (?, 'notice-post', 'Notice Post', 'published', 'notice-post.md', 'content/revisions/missing-notice-post.md', NULL, NULL, 'database', NULL, ?, '2026-01-07 08:00:00')")
            ->execute([$post, $owner]);
        $revision = (int)$pdo->lastInsertId();
        // A trashed image whose metadata removal was not confirmed.
        $pdo->prepare('INSERT INTO `' . $prefix . "media` (filename, original_filename, public_path, mime_type, file_size, width, height, alt_text, caption, uploaded_by, file_hash, image_variants_json, privacy_status, privacy_note, privacy_checked_at, created_at, updated_at, trashed_at, trashed_by) VALUES ('palette-notice.png', 'notice.png', 'media/2026/01/palette-notice.png', 'image/png', 100, 8, 8, '', '', ?, NULL, NULL, 'unconfirmed', '', NOW(), NOW(), NOW(), NOW(), ?)")
            ->execute([$owner, $owner]);
        bts_out(['owner' => $owner, 'revision' => $revision, 'media' => (int)$pdo->lastInsertId()]);
        PHP);
    $ids = is_array($ids) ? $ids : [];
    // Each selector also finds the earlier unstyled markup, so a run against
    // an earlier tree records what it drew.
    $warnings = [
        'notice-media-trash' => ['Media in trash (media-edit.php)', '/admin/media-edit.php?id=' . ($ids['media'] ?? 0), '.media-edit-panel > .notice-stack .flash.notice, .media-edit-panel > .notice.warning', 'Warning', 'This media item is in trash.'],
        'notice-media-metadata' => ['Unconfirmed image metadata (media-edit.php)', '/admin/media-edit.php?id=' . ($ids['media'] ?? 0), '.media-privacy-notice .flash.notice, .notice.warning.media-privacy-notice', 'Metadata warning', 'This image may still contain camera'],
        'notice-revision' => ['An unavailable revision (revisions.php)', '/admin/revisions.php?slug=notice-post&view=' . ($ids['revision'] ?? 0), '.flash.notice, .notice.warning', 'Warning', 'This revision content is unavailable.'],
        'notice-compare' => ['A comparison with a missing side (compare-revision.php)', '/admin/compare-revision.php?id=' . ($ids['revision'] ?? 0), '.flash.notice, .notice.warning', 'Warning', 'One side of the comparison is missing.'],
        'notice-own-account' => ['Deleting your own account (user-edit.php)', '/admin/user-edit.php?id=' . ($ids['owner'] ?? 0), '.danger-zone .flash.notice, .danger-zone .notice.warning', 'Warning', 'You cannot delete your own account while signed in.'],
    ];
    $results = palette_browser('notices', $site, $report, ['password' => BTS_OWNER_PASSWORD, 'notices' => array_map(
        static fn(string $name, array $notice): array => ['name' => $name, 'url' => $notice[1], 'selector' => $notice[2]],
        array_keys($warnings),
        $warnings
    )]);
    $notices = (array)($results['values']['notices'] ?? []);
    // The flash notice component: a 3px left border in the status color on
    // the --admin-surface-2 panel.
    $styled = static fn(array $notice, string $color): bool => ($notice['borderLeft'] ?? '') === '3px solid ' . $color && ($notice['background'] ?? '') === 'rgb(13, 13, 13)';
    foreach ($warnings as $name => [$label, , , $title, $text]) {
        $notice = (array)($notices[$name] ?? []);
        bts_check(str_contains((string)($notice['classes'] ?? ''), 'flash') && ($notice['title'] ?? '') === $title && str_contains((string)($notice['text'] ?? ''), $text) && $styled($notice, 'rgb(250, 204, 21)'),
            $label . ' is a styled warning notice titled ' . $title . ' (' . ($notice['title'] ?? '') . '; ' . ($notice['borderLeft'] ?? 'not rendered') . ' on ' . ($notice['background'] ?? '') . ')');
        palette_expect_tokens($results, $name, $label . ' draws only --admin-* token colors');
    }
    $info = (array)($notices['notice-info'] ?? []);
    bts_check(($info['title'] ?? '') === 'Note' && str_contains((string)($info['text'] ?? ''), 'Nothing changed. Choose a bulk action first.') && $styled($info, 'rgb(255, 255, 255)'),
        'An info notice is titled Note (' . ($info['title'] ?? 'not rendered') . ')');
    palette_expect_tokens($results, 'notice-info', 'An info notice draws only --admin-* token colors');
});

// The record lists of Stream posts, Pages and Comments: Select all checks
// the records of its own list, and an Actions menu opens below its button,
// in front of the record after it, and closes again. The status filters of
// Comments and Accounts lay out each label and its count side by side.
bts_section('Record lists', static function () use ($source, $report): void {
    $site = bts_site_start(['source' => $source]);
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        foreach (['first', 'second', 'third'] as $n => $word) {
            $date = '2026-01-0' . ($n + 1);
            bms_upsert_database_content(['slug' => 'records-' . $word, 'title' => 'Records ' . $word, 'description' => '', 'body' => 'Records fixture ' . $word . '.', 'date' => $date, 'stream_created_at' => $date . ' 12:00:00'], 'published', 'records-' . $word . '.md', $owner);
            bms_upsert_database_content(['slug' => 'records-page-' . $word, 'title' => 'Records page ' . $word, 'description' => '', 'body' => 'Records page ' . $word . '.', 'date' => $date], 'pages/published', 'records-page-' . $word . '.md', $owner);
        }
        $post = (int)$pdo->query('SELECT id FROM `' . $prefix . "posts` WHERE slug = 'records-first'")->fetchColumn();
        $comment = $pdo->prepare('INSERT INTO `' . $prefix . "comments` (post_slug, post_id, user_id, body, status, created_at, updated_at, approved_at) VALUES ('records-first', ?, ?, ?, 'trash', ?, ?, NULL)");
        foreach (['first', 'second', 'third'] as $n => $word) {
            $date = '2026-01-0' . ($n + 1) . ' 13:00:00';
            $comment->execute([$post, $owner, 'Records comment ' . $word . '.', $date, $date]);
        }
        PHP);
    $lists = [
        'posts' => ['Stream posts', '/admin/content.php?q=' . rawurlencode('Records fixture'), 'Stream posts', 'Select this page', 'right'],
        'pages' => ['Pages', '/admin/pages.php?q=' . rawurlencode('Records page'), 'Pages', null, 'right'],
        'comments' => ['Comments in Trash', '/admin/comments.php?status=trash', 'Trash comments', 'Select all shown', 'left'],
    ];
    $results = palette_browser('records', $site, $report, [
        'password' => BTS_OWNER_PASSWORD,
        'lists' => array_map(static fn(string $name, array $list): array => ['name' => $name, 'url' => $list[1], 'list' => $list[2], 'selectAll' => $list[3]], array_keys($lists), $lists),
        'filters' => [['name' => 'comments', 'url' => '/admin/comments.php', 'nav' => 'Comment status filters'], ['name' => 'accounts', 'url' => '/admin/users.php', 'nav' => 'Account status filters']],
    ]);
    foreach ($lists as $name => [$label, , , $selectAll, $side]) {
        $entry = (array)($results['values']['lists'][$name] ?? []);
        $count = (int)($entry['records'] ?? 0);
        if ($selectAll === null) {
            bts_expect($count === 3, $label . ': the list shows its three records (' . $count . ')');
        } else {
            bts_check($count === 3 && ($entry['before'] ?? null) === array_fill(0, 3, false) && ($entry['all'] ?? null) === array_fill(0, 3, true) && ($entry['none'] ?? null) === array_fill(0, 3, false),
                $label . ': ' . $selectAll . ' checks every record of the list, and clearing it clears them (' . bts_show([$entry['all'] ?? null, $entry['none'] ?? null]) . ')');
        }
        $closed = (array)($entry['closed'] ?? []);
        $opened = (array)($entry['opened'] ?? []);
        $edge = $side === 'right' ? 'right' : 'left';
        $below = (float)($opened['panel']['top'] ?? 0) - (float)($opened['summary']['bottom'] ?? 0);
        $aligned = abs((float)($opened['panel'][$edge] ?? 0) - (float)($opened['details'][$edge] ?? -99));
        $moved = abs((float)($opened['record']['height'] ?? 0) - (float)($closed['record']['height'] ?? -99));
        bts_check(empty($closed['shown']) && !empty($opened['shown']) && ($opened['position'] ?? '') === 'absolute' && $below >= 2 && $below <= 12 && $aligned <= 1 && $moved < 1,
            $label . ': an Actions menu opens below its button, lined up with its ' . $edge . ' edge, without changing the height of its record (' . ($opened['position'] ?? 'not shown') . ', ' . round($below, 1) . 'px below, ' . round($aligned, 1) . 'px off, ' . round($moved, 1) . 'px taller)');
        bts_check(!empty($opened['front']['overNext']) && !empty($opened['front']['inPanel']), $label . ': the open Actions menu is drawn in front of the record after it (' . bts_show($opened['front'] ?? null) . ')');
        bts_check(($entry['other'] ?? null) === ['opened' => true, 'before' => false], $label . ': opening another Actions menu closes the open one (' . bts_show($entry['other'] ?? null) . ')');
        bts_check(($entry['escape'] ?? null) === ['open' => false, 'focus' => true], $label . ': Escape closes an Actions menu and gives focus back to its button (' . bts_show($entry['escape'] ?? null) . ')');
        bts_check(($entry['outside'] ?? null) === false, $label . ': a click outside an Actions menu closes it');
    }
    foreach (['comments' => 'Comments', 'accounts' => 'Accounts'] as $name => $label) {
        $links = (array)($results['values']['filters'][$name] ?? []);
        $off = array_filter($links, static fn(array $link): bool => ($link['parts'] ?? 0) !== 2 || ($link['label'] ?? '') === '' || preg_match('/^\d+$/', (string)($link['count'] ?? '')) !== 1
            || !in_array($link['display'] ?? '', ['flex', 'inline-flex'], true) || (float)($link['rowGap'] ?? 0) < 4 || abs((float)($link['gap'] ?? 0) - (float)($link['rowGap'] ?? 0)) > 0.5
            || (float)($link['height'] ?? 0) < 44 || (float)($link['line'] ?? 99) > 1
            || ($link['countWeight'] ?? '') !== '800' || ($link['labelWeight'] ?? '') === '800' || !str_contains((string)($link['numeric'] ?? ''), 'tabular-nums'));
        bts_check(count($links) >= 3 && $off === [], $label . ': each status filter is a row at least 44px tall with its label, then its count at the row\'s gap, in bold tabular figures ('
            . implode('; ', array_map(static fn(array $link): string => ($link['label'] ?? '') . ' | ' . ($link['count'] ?? '') . ' ' . ($link['display'] ?? '') . ' ' . ($link['height'] ?? '') . 'px tall, gap ' . ($link['gap'] ?? '') . '/' . ($link['rowGap'] ?? '') . 'px, '
                . ($link['countWeight'] ?? '') . ' ' . ($link['numeric'] ?? ''), $links)) . ')');
    }
});

if (!$keepReport) {
    bts_remove_tree($report);
}
bts_finish('Palette consistency test');
