<?php
/**
 * Theme stylesheet checks for the public theme CSS (Work 58), with the
 * analyzer Work 57 built for the Admin (scripts/fixtures/admin-css.php).
 *
 * btc_dead_candidates() returns the rules of a theme stylesheet that no
 * runtime markup can match and whose custom properties nothing uses. A rule
 * is provably dead only if Chrome's CSS coverage also never sees it match on
 * any public page (scripts/theme-css-runtime-test.php).
 */
declare(strict_types=1);

require_once __DIR__ . '/admin-css.php';

/** The bundled theme's stylesheets, as its theme.json declares them, by served path. */
function btc_theme_stylesheets(string $root, string $slug = 'default'): array
{
    $manifest = json_decode((string)@file_get_contents($root . '/_bonumark_stream/themes/' . $slug . '/theme.json'), true);
    $files = [];
    foreach ((array)($manifest['assets']['css'] ?? []) as $asset) {
        $files[] = 'assets/themes/' . $slug . '/' . ltrim((string)$asset, '/');
    }
    return $files;
}

/**
 * The rules of the stylesheet $file (a path under $root) that are statically
 * unmatched and whose custom properties nothing uses, keyed "file:line".
 */
function btc_dead_candidates(string $root, string $file, ?array $index = null, ?array $properties = null): array
{
    $index ??= bac_markup_index($root);
    $properties ??= bac_custom_property_index($root);
    $candidates = [];
    foreach (bac_parse((string)file_get_contents($root . '/' . $file)) as $rule) {
        $reasons = [];
        foreach ($rule['selectors'] as $selector) {
            $missing = bac_selector_unmatched($index, $selector);
            if ($missing === null) {
                continue 2;
            }
            $reasons[] = $missing;
        }
        foreach ($rule['declarations'] as $declaration) {
            if (str_starts_with($declaration['property'], '--') && isset($properties[$declaration['property']])) {
                continue 2;
            }
        }
        $rule['file'] = $file;
        $rule['missing'] = $reasons;
        $candidates[$file . ':' . $rule['line']] = $rule;
    }
    return $candidates;
}

/**
 * What a coverage tour of the public pages found
 * (scripts/theme-css-runtime-test.php) for the stylesheet $file: the number
 * of states, the provably dead rules (statically unmatched, their custom
 * properties unused, never matched in Chrome), and any rule Chrome matched
 * that the static scan finds no markup for. $results are the tour results by
 * configuration.
 */
function btc_runtime_findings(string $source, string $file, array $results): array
{
    $covered = [];
    $states = 0;
    foreach ($results as $result) {
        if (!is_array($result)) {
            continue;
        }
        $states += count($result['states']);
        foreach ((array)($result['coverage'][$file] ?? []) as $line) {
            $covered[(int)$line] = true;
        }
    }
    $dead = [];
    $unsound = [];
    foreach (btc_dead_candidates($source, $file) as $rule) {
        $label = $file . ':' . $rule['line'] . ' ' . substr(bac_squash($rule['selector_text']), 0, 90);
        // Coverage reports a rule at the line where its selector starts.
        if (isset($covered[$rule['line']])) {
            $unsound[] = $label;
        } else {
            $dead[] = $label;
        }
    }
    return ['states' => $states, 'covered' => count($covered), 'dead' => $dead, 'unsound' => $unsound];
}
