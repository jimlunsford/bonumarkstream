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
 * 1a. Theme Health warns about a theme that declares no stylesheet, since
 *    Install Theme copies only the files theme.json declares and a page
 *    loads only the declared stylesheets; the theme can still be activated.
 *    The example manifest in docs/THEMING.md declares a stylesheet and the
 *    metadata Theme Health requires (Work 66D).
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
 *    dead. No selector in a rule names a class or other markup that core
 *    never emits either (Work 66D), such as .stream-page-content.
 *
 * 3a. Midnight Ledger's current-page links take their colors from its
 *    tokens, so they follow the accent (Work 66D).
 *
 * 4. No declaration of Midnight Ledger's stylesheet always loses to a later
 *    one: in the same rule, or in a later rule with the same selector under
 *    the same conditions or fewer, with a value every browser that keeps the
 *    earlier value keeps too. The tokens are declared in one block, each
 *    once, and no custom property is declared twice for the same selector.
 *    No declaration is kept only for browsers without a newer CSS feature,
 *    such as clamp(): docs/COMPATIBILITY.md names the browsers the
 *    stylesheet requires.
 *
 * 5. A theme's asset URLs carry a fingerprint of the file's bytes, so a
 *    browser that keeps theme CSS for a year fetches an edited stylesheet:
 *    the URL changes when the bytes change, and only then, for Midnight
 *    Ledger and for an installed theme (a copy of a declarative fixture).
 *    The bundled app-icon fallback URLs carry a fingerprint too. Each URL is
 *    read in a new PHP process, as a page request would.
 *
 * 6. There is no second way into the bundled theme's CSS: the compatibility
 *    stylesheet assets/stream.css, which only imported it and which no page
 *    linked, is gone, and no file names it. Every file the service worker
 *    precaches exists, so the worker still installs
 *    (scripts/service-worker-runtime-test.php installs it in Chrome).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

error_reporting(E_ALL);
require __DIR__ . '/fixtures/disposable-site.php';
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

/** Copy a folder. */
function btc_test_copy(string $source, string $destination): void
{
    @mkdir($destination, 0700, true);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $item) {
        $target = $destination . '/' . substr($item->getPathname(), strlen($source) + 1);
        if ($item->isDir()) {
            @mkdir($target, 0700, true);
        } else {
            copy($item->getPathname(), $target);
        }
    }
}

/** Remove a folder. */
function btc_test_remove(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($path);
}

/** Run PHP code with the application of $tree loaded, in a new process, and return what it prints. */
function btc_test_child(string $tree, string $code): string
{
    return trim(bts_capture([PHP_BINARY, '-r', 'require ' . var_export($tree . '/_bonumark_stream/app/themes.php', true) . '; ' . $code])['stdout']);
}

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
    // regenerated when a build is made. release-files.php lists the files
    // earlier releases shipped, so that an upgrade removes them.
    if (str_ends_with($relative, '.md') || $relative === '_bonumark_stream/app/release-files.php' || $relative === '_bonumark_stream/RELEASE-MANIFEST.json' || $relative === 'scripts/theme-css-test.php') {
        continue;
    }
    if (str_contains((string)file_get_contents($root . '/' . $relative), '_bonumark_stream/themes/default/assets')) {
        $naming[] = $relative;
    }
}
$expect($naming === [], 'No code, configuration or test names the retired private copies' . ($naming === [] ? '' : ' (' . implode(', ', array_slice($naming, 0, 8)) . ')'));

// 1a. A theme that declares no stylesheet gets a warning, and the docs' example declares one.
$noStylesheet = static fn(array $health): array => array_values(array_filter((array)($health['warnings'] ?? []),
    static fn($warning): bool => str_contains((string)$warning, 'declares no stylesheet')));
foreach (['no css list' => null, 'an empty css list' => []] as $label => $css) {
    $bare = is_array($manifest) ? $manifest : [];
    unset($bare['assets']['css']);
    if ($css !== null) {
        $bare['assets']['css'] = $css;
    }
    $bareHealth = bms_public_theme_package_health($bare);
    $expect(count($noStylesheet($bareHealth)) === 1 && !empty($bareHealth['valid']) && ($bareHealth['errors'] ?? ['x']) === [],
        'Theme Health warns about a theme with ' . $label . ', and the theme can still be activated (' . implode('; ', (array)($bareHealth['warnings'] ?? [])) . ')');
}
$expect($noStylesheet($health) === [], 'Theme Health gives no stylesheet warning for Midnight Ledger, which declares one');
$theming = (string)@file_get_contents($root . '/docs/THEMING.md');
$example = preg_match('/^## Theme manifest\n.*?^```json\n(.*?)^```/ms', $theming, $match) === 1 ? json_decode($match[1], true) : null;
$missing = [];
foreach (['name', 'slug', 'version', 'author', 'description', 'screenshot'] as $field) {
    if (!is_array($example) || trim((string)($example[$field] ?? '')) === '') {
        $missing[] = $field;
    }
}
$exampleCss = is_array($example) ? array_filter((array)($example['assets']['css'] ?? []), static fn($asset): bool => trim((string)$asset) !== '') : [];
$expect(is_array($example) && $missing === [] && $exampleCss !== [],
    'docs/THEMING.md\'s example manifest declares a stylesheet and the metadata Theme Health requires'
    . (is_array($example) ? ($missing === [] ? '' : ' (missing: ' . implode(', ', $missing) . ')') . ($exampleCss !== [] ? '' : ' (no stylesheet)') : ' (no example JSON found)'));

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

// No selector of a rule names markup core never emits (Work 66D).
foreach ($themeStylesheets as $file) {
    $unmatched = [];
    foreach (bac_parse((string)file_get_contents($root . '/' . $file)) as $rule) {
        foreach ($rule['selectors'] as $selector) {
            $missing = bac_selector_unmatched($markup, $selector);
            if ($missing !== null) {
                $unmatched[] = $rule['line'] . ' ' . $selector . ' (' . $missing . ')';
            }
        }
    }
    $expect($unmatched === [], 'No selector of ' . $file . ' names markup core never emits (' . count($unmatched) . ' selectors'
        . ($unmatched === [] ? '' : ', such as ' . implode('; ', array_slice($unmatched, 0, 5))) . ')');
}

// 3a. Current-page links follow the accent (Work 66D).
$current = [];
$literal = [];
foreach (bac_parse((string)file_get_contents($root . '/assets/themes/default/assets/css/theme.css')) as $rule) {
    if (!preg_match('/\[aria-current="page"\]|\.is-active\b/', $rule['selector_text'])) {
        continue;
    }
    $current[] = $rule['line'];
    foreach ($rule['declarations'] as $declaration) {
        if (preg_match('/^(?:color|background|background-color|border-color|outline-color|box-shadow)$/', $declaration['property']) === 1
            && preg_match('/#[0-9a-fA-F]{3,8}\b|rgba?\(|hsla?\(/', (string)preg_replace('/var\([^()]*\)/', '', $declaration['value'])) === 1) {
            $literal[] = $rule['line'] . ' ' . $declaration['property'] . ': ' . $declaration['value'];
        }
    }
}
$expect($current !== [] && $literal === [], 'Midnight Ledger\'s current-page links take their colors from its tokens (' . count($current) . ' rules'
    . ($literal === [] ? '' : '; literal: ' . implode('; ', $literal)) . ')');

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
    $expect($fallbacks === [], 'No declaration of ' . $file . ' is kept only as a fallback for browsers without a newer CSS feature (' . count($fallbacks)
        . ($fallbacks === [] ? '' : ': ' . implode('; ', array_slice($fallbacks, 0, 6))) . ')');
}

// 5. Asset URLs that change with the file's bytes, and only then.
$tree = sys_get_temp_dir() . '/bms-theme-css-test-' . bin2hex(random_bytes(4));
try {
    btc_test_copy($root . '/_bonumark_stream/app', $tree . '/_bonumark_stream/app');
    btc_test_copy($root . '/_bonumark_stream/themes/default', $tree . '/_bonumark_stream/themes/default');
    btc_test_copy($root . '/assets/themes/default', $tree . '/assets/themes/default');
    // An installed theme: a declarative fixture in the two theme folders.
    $fixture = $root . '/scripts/fixtures/declarative-themes/profile-split';
    btc_test_copy($fixture, $tree . '/_bonumark_stream/themes/profile-split');
    btc_test_copy($fixture . '/assets', $tree . '/assets/themes/profile-split/assets');
    btc_test_copy($root . '/assets/icons', $tree . '/assets/icons');
    foreach (['default', 'profile-split'] as $slug) {
        $cssFile = $tree . '/assets/themes/' . $slug . '/assets/css/theme.css';
        $manifestFile = $tree . '/_bonumark_stream/themes/' . $slug . '/theme.json';
        $url = static fn(): string => btc_test_child($tree, 'echo bms_public_theme_asset_url("assets/css/theme.css", ' . var_export($slug, true) . ');');
        $original = (string)file_get_contents($cssFile);
        $first = $url();
        $expect($first === '/assets/themes/' . $slug . '/assets/css/theme.css?h=' . substr(hash('sha256', $original), 0, 16),
            'The ' . $slug . ' stylesheet URL carries a fingerprint of its bytes (' . $first . ')');
        $expect($url() === $first, 'The ' . $slug . ' stylesheet URL is the same on the next request');
        // A new theme version, a changed screenshot and a changed layout file
        // do not change the stylesheet's address.
        $manifest = json_decode((string)file_get_contents($manifestFile), true);
        $manifest['version'] = (string)($manifest['version'] ?? '1.0.0') . '.1';
        file_put_contents($manifestFile, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        file_put_contents($tree . '/assets/themes/' . $slug . '/assets/images/screenshot.png', 'changed', FILE_APPEND);
        foreach (glob($tree . '/_bonumark_stream/themes/' . $slug . '/layouts/*.json') ?: [] as $layout) {
            file_put_contents($layout, "\n", FILE_APPEND);
        }
        $expect($url() === $first, 'The ' . $slug . ' stylesheet URL stays when only the theme version, screenshot and layouts change');
        file_put_contents($cssFile, $original . "\n/* edited */\n");
        $edited = $url();
        $expect($edited !== $first && str_ends_with($edited, '?h=' . substr((string)hash_file('sha256', $cssFile), 0, 16)), 'The ' . $slug . ' stylesheet URL changes when its bytes change (' . $edited . ')');
        file_put_contents($cssFile, $original);
        $expect($url() === $first, 'The ' . $slug . ' stylesheet URL returns to the first one when its bytes do');
    }
    foreach ([192 => 192, 180 => 192, 512 => 512] as $size => $file) {
        $iconFile = $tree . '/assets/icons/bonumark-icon-' . $file . '.png';
        $iconUrl = static fn(): string => btc_test_child($tree, 'echo bms_pwa_fallback_icon_url(' . $size . ');');
        $first = $iconUrl();
        $expect($first === '/assets/icons/bonumark-icon-' . $file . '.png?h=' . substr((string)hash_file('sha256', $iconFile), 0, 16),
            'The bundled ' . $size . ' px app-icon fallback URL carries a fingerprint of the icon (' . $first . ')');
        $original = (string)file_get_contents($iconFile);
        file_put_contents($iconFile, 'redrawn', FILE_APPEND);
        $expect($iconUrl() !== $first, 'The bundled ' . $size . ' px app-icon fallback URL changes when the icon does');
        file_put_contents($iconFile, $original);
    }
} finally {
    btc_test_remove($tree);
}

// 6. No compatibility stylesheet, and a service worker that installs.
$expect(!file_exists($root . '/assets/stream.css'), 'The compatibility stylesheet assets/stream.css is gone');
$naming = [];
foreach (btc_test_files($root) as $relative) {
    // Documentation may tell its history. The release manifest is
    // regenerated when a build is made. release-files.php lists it among the
    // files earlier releases shipped, so that an upgrade removes it.
    if (str_ends_with($relative, '.md') || $relative === '_bonumark_stream/app/release-files.php' || $relative === '_bonumark_stream/RELEASE-MANIFEST.json' || $relative === 'scripts/theme-css-test.php') {
        continue;
    }
    // Also in a regular expression, as stream\.css.
    if (preg_match('/(?<![\w-])stream\\\\?\.css\b/', (string)file_get_contents($root . '/' . $relative)) === 1) {
        $naming[] = $relative;
    }
}
$expect($naming === [], 'No code, configuration or test names assets/stream.css' . ($naming === [] ? '' : ' (' . implode(', ', $naming) . ')'));
$worker = (string)@file_get_contents($root . '/sw.js');
$precache = [];
if (preg_match('/const BMS_STATIC_ASSETS = \[(.*?)\];/s', $worker, $list) === 1) {
    preg_match_all("/'([^']+)'/", $list[1], $paths);
    $precache = $paths[1];
}
$absent = array_values(array_filter($precache, static fn(string $path): bool => !is_file($root . '/' . $path)));
$expect($precache !== [] && $absent === [], 'Every file the service worker precaches exists, so the worker installs (' . count($precache) . ' files'
    . ($absent === [] ? '' : '; absent: ' . implode(', ', $absent)) . ')');

fwrite(STDOUT, "\nBundled theme CSS static test: {$checks} checks, {$failures} failed.\n");
exit($failures === 0 ? 0 : 1);
