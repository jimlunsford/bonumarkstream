<?php
/**
 * Palette consistency (Work 56): a static check of the shipped source.
 *
 * 1. The installed-app colors default to black. No shipped file names the
 *    old blue-gray defaults, #111827 and #0f172a, except migration 0035,
 *    which replaces them, its test, and the files listed below with the
 *    reason. The install, the default configuration, the getters and the
 *    generated icon's fallback, migration 0005 and config.sample.php all
 *    use #000000, and migration 0035 rewrites only a stored old default.
 *
 * 2. An Admin preview loads only the preview bar's styles: admin-shell.css,
 *    for the bar's color tokens, and admin-preview-bar.css. Every selector in
 *    both is scoped to the Admin body classes or the bar, so neither reaches
 *    the theme page, and admin.css is not loaded.
 *
 * 3. Every custom property the bundled theme's stylesheets use is defined
 *    in them, and Midnight Ledger's version advances to 1.9.7.
 *
 * 4. Every --admin-* token used in shipped CSS, PHP, and JavaScript is
 *    defined in admin-shell.css.
 *
 * 5. No Admin screen uses the unstyled "notice warning" markup, and an info
 *    notice is titled Note.
 *
 * No database or server is used.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

error_reporting(E_ALL);
$root = dirname(__DIR__);
$failures = 0;
$checks = 0;
$expect = static function (bool $condition, string $label) use (&$failures, &$checks): void {
    $checks++;
    fwrite(STDOUT, ($condition ? 'PASS ' : 'FAIL ') . $label . "\n");
    if (!$condition) {
        $failures++;
    }
};

/**
 * Every shipped text file, relative to the root: the repository-only paths
 * that .gitattributes leaves out of a package, and the files an installed
 * site keeps, are skipped.
 *
 * @return list<string>
 */
function bms_palette_shipped_files(string $root): array
{
    $skip = ['.git', '.github', 'CLAUDE.md', 'docs/development', '.gitattributes', 'node_modules',
        '_bonumark_stream/config.php', '_bonumark_stream/installed.lock', '_bonumark_stream/setup-key.php', '_bonumark_stream/data',
        '_bonumark_stream/tmp', '_bonumark_stream/backups', '_bonumark_stream/import-staging', '_bonumark_stream/content', 'media'];
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), static function (SplFileInfo $file) use ($root, $skip): bool {
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1));
        return !$file->isLink() && !in_array($relative, $skip, true);
    }));
    foreach ($iterator as $file) {
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1));
        if (preg_match('/(?:\.(?:php|cjs|js|css|json|md|html|txt|xml|xsl|conf|webmanifest)|\.htaccess|VERSION|LICENSE)$/', $relative) === 1) {
            $files[] = $relative;
        }
    }
    sort($files);
    return $files;
}

// 1. The old installed-app defaults.
$oldDefaults = '/#(?:111827|0f172a)\b/i';
$allowed = [
    '_bonumark_stream/migrations/0035_pwa_default_colors.php' => 'the migration that replaces the old defaults',
    'scripts/pwa-colors-upgrade-test.php' => 'the test of migration 0035, which stores the old defaults',
    '_bonumark_stream/migrations/README.md' => 'the description of migration 0035',
    'docs/UPGRADING.md' => 'the owner note for migration 0035, which names the old defaults',
    'scripts/palette-consistency-test.php' => 'this test',
    // The Save button text of the bundled theme's inline editor, not an
    // installed-app color. Theme CSS is Work 58.
    'assets/themes/default/assets/css/theme.css' => 'theme CSS',
    '_bonumark_stream/themes/default/assets/css/theme.css' => 'theme CSS',
    'scripts/fixtures/declarative-themes/profile-editorial/assets/css/theme.css' => 'theme CSS',
    'scripts/fixtures/declarative-themes/profile-split/assets/css/theme.css' => 'theme CSS',
];
$found = [];
foreach (bms_palette_shipped_files($root) as $relative) {
    if (isset($allowed[$relative])) {
        continue;
    }
    $lines = file($root . '/' . $relative) ?: [];
    foreach ($lines as $index => $line) {
        if (preg_match($oldDefaults, $line) === 1) {
            $found[] = $relative . ':' . ($index + 1);
        }
    }
}
$expect($found === [], 'No shipped file names #111827 or #0f172a outside the listed exceptions' . ($found === [] ? '' : ' (' . implode(', ', $found) . ')'));

$sources = [
    'install.php' => ["'pwa_theme_color' => '#000000'", "'pwa_background_color' => '#000000'"],
    '_bonumark_stream/app/functions.php' => ["'pwa_theme_color' => '#000000'", "'pwa_background_color' => '#000000'"],
    '_bonumark_stream/config.sample.php' => ["'pwa_theme_color' => '#000000'", "'pwa_background_color' => '#000000'"],
    '_bonumark_stream/migrations/0005_pwa_mobile_share.php' => ["('pwa_theme_color', '#000000', NOW())", "('pwa_background_color', '#000000', NOW())"],
    '_bonumark_stream/app/pwa.php' => ["bms_setting_or_config('pwa_theme_color', '#000000')", "bms_setting_or_config('pwa_background_color', '#000000')", "\$color = '000000';"],
];
foreach ($sources as $relative => $needles) {
    $source = (string)@file_get_contents($root . '/' . $relative);
    $missing = array_values(array_filter($needles, static fn(string $needle): bool => !str_contains($source, $needle)));
    $expect($missing === [], $relative . ' uses #000000 for both installed-app colors' . ($missing === [] ? '' : ' (missing ' . implode(', ', $missing) . ')'));
}
$pwa = (string)@file_get_contents($root . '/_bonumark_stream/app/pwa.php');
$expect(preg_match("/return preg_match\\('\\/\\^#\\[0-9a-fA-F\\]\\{6\\}\\$\\/', \\\$color\\) === 1 \\? \\\$color : '#000000';/", $pwa) === 1
    && substr_count($pwa, ": '#000000';") === 2, 'An invalid stored color falls back to #000000');

$migration = $root . '/_bonumark_stream/migrations/0035_pwa_default_colors.php';
$steps = is_file($migration) ? require $migration : [];
$expect(is_array($steps) && count($steps) === 2
    && str_contains((string)($steps[0] ?? ''), "`setting_key` = 'pwa_theme_color' AND CAST(LOWER(`setting_value`) AS BINARY) = '#111827'")
    && str_contains((string)($steps[1] ?? ''), "`setting_key` = 'pwa_background_color' AND CAST(LOWER(`setting_value`) AS BINARY) = '#0f172a'"),
    'Migration 0035 rewrites each color only while it equals its old default, in any letter case');

// The bundled icons, used when no Site Identity favicon is set, are drawn on
// the installed-app background: #000000 at every edge, and no pixel of the
// old #111827.
foreach (['assets/icons/bonumark-icon-192.png' => 192, 'assets/icons/bonumark-icon-512.png' => 512] as $relative => $size) {
    $image = function_exists('imagecreatefrompng') ? @imagecreatefrompng($root . '/' . $relative) : false;
    $problems = [];
    if ($image === false || imagesx($image) !== $size || imagesy($image) !== $size) {
        $problems[] = 'not a ' . $size . ' x ' . $size . ' PNG';
    } else {
        $hex = static function (int $x, int $y) use ($image): string {
            $rgb = imagecolorsforindex($image, imagecolorat($image, $x, $y));
            return sprintf('#%02x%02x%02x', $rgb['red'], $rgb['green'], $rgb['blue']);
        };
        $last = $size - 1;
        foreach ([[0, 0], [$last, 0], [0, $last], [$last, $last], [intdiv($size, 2), 0], [0, intdiv($size, 2)]] as [$x, $y]) {
            if ($hex($x, $y) !== '#000000') {
                $problems[] = $x . ',' . $y . ' is ' . $hex($x, $y);
            }
        }
        $old = 0;
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                $old += $hex($x, $y) === '#111827' ? 1 : 0;
            }
        }
        if ($old > 0) {
            $problems[] = $old . ' pixels of #111827';
        }
    }
    $expect($problems === [], $relative . ' is drawn on #000000' . ($problems === [] ? '' : ' (' . implode(', ', array_slice($problems, 0, 4)) . ')'));
}

// 2. An Admin preview loads admin-shell.css and admin-preview-bar.css on a
// public theme page, so neither may hold a rule that reaches theme markup.
$scopes = [
    'assets/admin-shell.css' => '/^(?:html(?:\.[\w-]+|:not\(\.[\w-]+\))* )?(?:body\.bonumark-admin(?:-login)?|\.bonumark-preview-bar)(?![\w-])/',
    'assets/admin-preview-bar.css' => '/^(?:html body )?\.bonumark-preview-bar(?![\w-])/',
];
foreach ($scopes as $relative => $scope) {
    $css = (string)@file_get_contents($root . '/' . $relative);
    $css = (string)preg_replace('#/\*.*?\*/#s', '', $css);
    $unscoped = [];
    $selectors = 0;
    if (preg_match_all('/([^{}]+)\{/', $css, $blocks) > 0) {
        foreach ($blocks[1] as $prelude) {
            $prelude = trim($prelude);
            if ($prelude === '' || str_starts_with($prelude, '@') || preg_match('/^(?:from|to|\d+(?:\.\d+)?%)(?:\s*,\s*(?:from|to|\d+(?:\.\d+)?%))*$/', $prelude) === 1) {
                continue;
            }
            // Split at the commas outside :is() and other parentheses.
            foreach (array_map('trim', preg_split('/,(?![^()]*\))/', $prelude) ?: []) as $selector) {
                $selectors++;
                if (preg_match($scope, $selector) !== 1) {
                    $unscoped[] = $selector;
                }
            }
        }
    }
    $expect($selectors > 0 && $unscoped === [], $relative . ' scopes all ' . $selectors . ' selectors to ' . ($relative === 'assets/admin-shell.css' ? 'the Admin body classes or the preview bar' : 'the preview bar')
        . ($unscoped === [] ? '' : ' (unscoped: ' . implode(', ', array_slice(array_unique($unscoped), 0, 5)) . ')'));
}
$preview = (string)@file_get_contents($root . '/_bonumark_stream/app/preview.php');
$admin = (string)@file_get_contents($root . '/assets/admin.css');
$expect(!str_contains($preview, "assets/admin.css'") && str_contains($preview, "bms_asset_url('assets/admin-shell.css')") && str_contains($preview, "bms_asset_url('assets/admin-preview-bar.css')")
    && !str_contains($admin, '.bonumark-preview-bar'), 'An Admin preview links the preview bar\'s stylesheets, not admin.css, and admin.css holds no preview bar rule');

// 3. Every custom property the bundled theme's stylesheets use is defined in
// them (L25: --ledger-text-strong was used five times and defined nowhere).
foreach (['assets/themes/default/assets/css/theme.css', '_bonumark_stream/themes/default/assets/css/theme.css'] as $relative) {
    $css = (string)@file_get_contents($root . '/' . $relative);
    preg_match_all('/var\(\s*(--[\w-]+)/', $css, $used);
    preg_match_all('/(?<![\w-])(--[\w-]+)\s*:/', $css, $defined);
    $undefined = array_values(array_diff(array_unique($used[1]), $defined[1]));
    $expect($used[1] !== [] && $undefined === [], $relative . ' defines every custom property it uses' . ($undefined === [] ? '' : ' (undefined: ' . implode(', ', $undefined) . ')'));
}
$manifest = json_decode((string)@file_get_contents($root . '/_bonumark_stream/themes/default/theme.json'), true);
$expect(is_array($manifest) && ($manifest['version'] ?? '') === '1.9.7', 'Midnight Ledger is version 1.9.7, so browsers fetch its corrected stylesheet');

// 4. Every --admin-* token that shipped CSS, PHP, or JavaScript uses is
// defined in admin-shell.css (L26: --admin-line, --admin-panel, and
// --admin-panel-soft were used and defined nowhere).
$shell = (string)@file_get_contents($root . '/assets/admin-shell.css');
preg_match_all('/(?<![\w-])(--admin-[\w-]+)\s*:/', $shell, $tokens);
$undefined = [];
foreach (bms_palette_shipped_files($root) as $relative) {
    if (!preg_match('/\.(?:css|php|js)$/', $relative) || str_starts_with($relative, 'scripts/')) {
        continue;
    }
    preg_match_all('/var\(\s*(--admin-[\w-]+)/', (string)@file_get_contents($root . '/' . $relative), $used);
    foreach (array_diff(array_unique($used[1]), $tokens[1]) as $token) {
        $undefined[] = $relative . ' ' . $token;
    }
}
$expect($tokens[1] !== [] && $undefined === [], 'Every --admin-* token used in shipped CSS, PHP, and JavaScript is defined in admin-shell.css' . ($undefined === [] ? '' : ' (' . implode(', ', $undefined) . ')'));

// 5. No Admin screen uses the unstyled "notice warning" markup: each of the
// six warnings is the flash notice component (L33), and an info notice is
// titled Note (L37). The second user-edit.php warning shows only when no
// other active account exists, which cannot happen while an owner is signed
// in, so its markup is checked here.
$unstyled = [];
foreach (bms_palette_shipped_files($root) as $relative) {
    if (str_ends_with($relative, '.php') && !str_starts_with($relative, 'scripts/') && preg_match('/class="notice warning/', (string)@file_get_contents($root . '/' . $relative)) === 1) {
        $unstyled[] = $relative;
    }
}
$expect($unstyled === [], 'No Admin screen uses the unstyled "notice warning" markup' . ($unstyled === [] ? '' : ' (' . implode(', ', $unstyled) . ')'));
$userEdit = (string)@file_get_contents($root . '/admin/user-edit.php');
$expect(str_contains($userEdit, '<div class="notice-stack"><div class="flash notice warning" role="status"><span class="notice-icon" aria-hidden="true">!</span><div class="notice-copy"><strong>Warning</strong><p>Create or activate another admin before deleting this account so owned records have somewhere safe to go.</p></div></div></div>'),
    'The warning about deleting the only other account is a styled warning notice');
$layout = (string)@file_get_contents($root . '/admin/_layout.php');
$expect(str_contains($layout, "default => 'Note',") && !str_contains($layout, "'Item'"), 'An info notice is titled Note');

fwrite(STDOUT, "\nPalette consistency test: " . ($checks - $failures) . ' passed, ' . $failures . " failed.\n");
exit($failures === 0 ? 0 : 1);
