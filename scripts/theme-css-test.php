<?php
/**
 * Bundled theme CSS, static checks (Work 58). No database or server is used.
 *
 * 1. Midnight Ledger's stylesheet and screenshot exist once, in the public
 *    theme folder browsers load them from (assets/themes/default/assets/).
 *    The private folder (_bonumark_stream/themes/default/) keeps theme.json,
 *    the docs and layouts/. Theme Health passes, and every stylesheet the
 *    theme declares is served from a file that exists. No file names the
 *    retired private copies.
 *
 * 2. The two declarative regression fixtures under
 *    scripts/fixtures/declarative-themes/ hold only the CSS their tests need:
 *    the presentation of their own Profile, Stream Card, Site Header and Home
 *    compositions, and the tokens it uses. Every rule styles a declarative
 *    layout or sets tokens, and every custom property used is defined.
 *
 * 3. No rule of Midnight Ledger's stylesheet is statically unmatched while
 *    nothing uses the custom properties it defines. With Chrome's CSS
 *    coverage (scripts/theme-css-runtime-test.php), such a rule is provably
 *    dead.
 *
 * 4. No declaration of Midnight Ledger's stylesheet always loses to a later
 *    one: in the same rule, or in a later rule with the same selector under
 *    the same conditions or fewer, with a value every browser that keeps the
 *    earlier value keeps too. The tokens are declared in one block, each
 *    once, and no custom property is declared twice for the same selector.
 *    The declarations kept only for browsers without a newer CSS feature,
 *    such as clamp(), are the listed ones.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

error_reporting(E_ALL);
$root = dirname(__DIR__);
require_once $root . '/_bonumark_stream/app/themes.php';
require_once __DIR__ . '/fixtures/theme-css.php';
$failures = 0;
$checks = 0;
$expect = static function (bool $condition, string $label) use (&$failures, &$checks): void {
    $checks++;
    fwrite(STDOUT, ($condition ? 'PASS ' : 'FAIL ') . $label . "\n");
    if (!$condition) {
        $failures++;
    }
};

/** The repository files, as paths relative to $root, without .git and node_modules. */
function btc_test_files(string $root): array
{
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
        if ($file->isFile() && preg_match('#^(?:\.git|node_modules)/#', $relative) !== 1) {
            $files[] = $relative;
        }
    }
    sort($files);
    return $files;
}

// 1. One copy of Midnight Ledger's stylesheet and screenshot.
$private = $root . '/_bonumark_stream/themes/default';
$public = $root . '/assets/themes/default';
$expect(!file_exists($private . '/assets/css/theme.css') && !file_exists($private . '/assets/images/screenshot.png') && !file_exists($private . '/assets'),
    'The private Midnight Ledger folder holds no stylesheet, screenshot or assets folder');
$expect(is_file($private . '/theme.json') && (glob($private . '/layouts/*.json') ?: []) !== [], 'The private Midnight Ledger folder keeps theme.json and layouts/');
$expect(is_file($public . '/assets/css/theme.css') && is_file($public . '/assets/images/screenshot.png'), 'The public Midnight Ledger folder has the stylesheet and the screenshot');
$manifest = bms_read_theme_manifest('default');
$health = is_array($manifest) ? bms_public_theme_package_health($manifest) : [];
$expect(!empty($health['valid']) && ($health['errors'] ?? ['x']) === [] && ($health['warnings'] ?? ['x']) === [], 'Midnight Ledger passes Theme Health with no error or warning'
    . (($health['errors'] ?? []) === [] && ($health['warnings'] ?? []) === [] ? '' : ' (' . implode('; ', array_merge((array)($health['errors'] ?? []), (array)($health['warnings'] ?? []))) . ')'));
$served = [];
foreach ((array)($manifest['assets']['css'] ?? []) as $asset) {
    $path = (string)parse_url(bms_public_theme_asset_url((string)$asset, 'default'), PHP_URL_PATH);
    $served[$path] = is_file($root . '/' . ltrim($path, '/'));
}
$expect($served !== [] && !in_array(false, $served, true), 'Every stylesheet Midnight Ledger declares is served from a file that exists (' . implode(', ', array_keys($served)) . ')');
$screenshot = (string)parse_url(bms_public_theme_screenshot_url('default'), PHP_URL_PATH);
$expect($screenshot !== '' && is_file($root . '/' . ltrim($screenshot, '/')), 'Midnight Ledger\'s screenshot is served from a file that exists (' . $screenshot . ')');
$naming = [];
foreach (btc_test_files($root) as $relative) {
    // Documentation may tell their history. The release manifest is
    // regenerated when a build is made.
    if (str_ends_with($relative, '.md') || $relative === '_bonumark_stream/RELEASE-MANIFEST.json' || $relative === 'scripts/theme-css-test.php') {
        continue;
    }
    if (str_contains((string)file_get_contents($root . '/' . $relative), '_bonumark_stream/themes/default/assets')) {
        $naming[] = $relative;
    }
}
$expect($naming === [], 'No code, configuration or test names the retired private copies' . ($naming === [] ? '' : ' (' . implode(', ', array_slice($naming, 0, 8)) . ')'));

// 2. The declarative fixtures hold their own presentation only.
foreach (['profile-editorial', 'profile-split'] as $fixture) {
    $relative = 'scripts/fixtures/declarative-themes/' . $fixture . '/assets/css/theme.css';
    $css = (string)@file_get_contents($root . '/' . $relative);
    $rules = bac_parse($css);
    $other = [];
    foreach ($rules as $rule) {
        $tokens = $rule['selectors'] === ['body.bonumark-public'] && $rule['declarations'] !== [];
        foreach ($rule['declarations'] as $declaration) {
            // A token rule may also paint the page background.
            if (!str_starts_with($declaration['property'], '--') && $declaration['property'] !== 'background') {
                $tokens = false;
            }
        }
        if (!$tokens && preg_match('/\.bms-layout-|\.is-declarative-/', $rule['selector_text']) !== 1) {
            $other[] = $rule['line'] . ' ' . substr(bac_squash($rule['selector_text']), 0, 60);
        }
    }
    $expect($rules !== [] && $other === [], $relative . ' only styles declarative layouts and sets tokens (' . count($rules) . ' rules'
        . ($other === [] ? '' : ', ' . count($other) . ' others, such as ' . implode('; ', array_slice($other, 0, 3))) . ')');
    preg_match_all('/var\(\s*(--[\w-]+)/', $css, $used);
    preg_match_all('/(?<![\w-])(--[\w-]+)\s*:/', $css, $defined);
    $undefined = array_values(array_diff(array_unique($used[1]), $defined[1]));
    $expect($used[1] !== [] && $undefined === [], $relative . ' defines every custom property it uses' . ($undefined === [] ? '' : ' (undefined: ' . implode(', ', $undefined) . ')'));
}

// 3. No statically dead rule.
$themeStylesheets = btc_theme_stylesheets($root);
$expect($themeStylesheets === ['assets/themes/default/assets/css/theme.css'], 'Midnight Ledger declares one stylesheet, the one this test reads');
$markup = bac_markup_index($root);
$customProperties = bac_custom_property_index($root);
foreach ($themeStylesheets as $file) {
    $candidates = btc_dead_candidates($root, $file, $markup, $customProperties);
    $lines = array_sum(array_map(static fn(array $rule): int => $rule['end_line'] - $rule['line'] + 1, $candidates));
    $expect($candidates === [], 'No rule of ' . $file . ' is statically unmatched while nothing uses its custom properties (' . count($candidates) . ' rules, ' . $lines . ' lines'
        . ($candidates === [] ? '' : ', such as ' . implode('; ', array_map(static fn(array $rule): string => $rule['line'] . ' ' . substr(bac_squash($rule['selector_text']), 0, 60), array_slice($candidates, 0, 5)))) . ')');
}

// 4. No declaration always loses, and each token is declared once.
$sample = "a { margin: 1px; margin: 2px; }\n.b { font-size: 2rem; }\n.b { font-size: clamp(1rem, 2vw, 3rem); }\n"
    . ".c { width: clamp(1px, 2px, 3px); }\n.c { width: clamp(2px, 3px, 4px); }\n.d { gap: clamp(1px, 2px, 3px); }\n.d { gap: min(1px, 2px); }\n.e { color: red; }\n.e { color: var(--x); }\n";
$sampleLines = array_map(static fn(array $entry): int => $entry['declaration']['line'], array_values(btc_overridden('sample.css', $sample)));
sort($sampleLines);
$expect($sampleLines === [1, 4, 8], 'A declaration loses when the later value needs no CSS feature the earlier one lacks, and a value needing more, such as clamp(), leaves the earlier one as a fallback');
foreach ($themeStylesheets as $file) {
    $css = (string)file_get_contents($root . '/' . $file);
    $overridden = btc_overridden($file, $css);
    $expect($overridden === [], 'No declaration of ' . $file . ' always loses to a later one (' . count($overridden)
        . ($overridden === [] ? '' : ', such as ' . implode('; ', array_map(static fn(array $entry): string => $entry['declaration']['line'] . ' ' . $entry['declaration']['property'], array_slice(array_values($overridden), 0, 6)))) . ')');
    $blocks = btc_token_blocks($css);
    $expect(count($blocks) === 1, $file . ' declares its tokens in one block (' . implode(', ', $blocks) . ')');
    $repeated = btc_repeated_custom_properties($css);
    $expect($repeated === [], $file . ' declares each custom property once for each selector (' . count($repeated)
        . ($repeated === [] ? '' : ' repeated, such as ' . implode('; ', array_map(static fn(string $key, array $lines): string => $key . ' at ' . implode(', ', $lines), array_slice(array_keys($repeated), 0, 4), array_slice($repeated, 0, 4)))) . ')');
    // Kept for browsers without a newer CSS feature: each would lose in a
    // browser with every feature.
    $fallbacks = [];
    foreach (bac_overridden([$file => bac_parse($css)], static fn(string $later, string $earlier): bool => true) as $entry) {
        $fallbacks[] = bac_squash($entry['rule']['selector_text']) . ' | ' . $entry['declaration']['property'] . ': ' . $entry['declaration']['value']
            . ($entry['rule']['context'] === [] ? '' : ' [' . implode(' ', $entry['rule']['context']) . ']');
    }
    sort($fallbacks);
    $expect($fallbacks === [
        'body.bonumark-public .stream-site-wrapper | padding-left: 0.55rem [@media (max-width: 520px)]',
        'body.bonumark-public .stream-site-wrapper | padding-left: 0.55rem [@media (max-width: 640px)]',
        'body.bonumark-public .stream-site-wrapper | padding-right: 0.55rem [@media (max-width: 520px)]',
        'body.bonumark-public .stream-site-wrapper | padding-right: 0.55rem [@media (max-width: 640px)]',
    ], 'The declarations of ' . $file . ' kept only as fallbacks for browsers without clamp() are the listed ones (' . count($fallbacks) . ')');
}

fwrite(STDOUT, "\nBundled theme CSS static test: {$checks} checks, {$failures} failed.\n");
exit($failures === 0 ? 0 : 1);
