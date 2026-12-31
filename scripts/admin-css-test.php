<?php
/**
 * Dead Admin CSS, static checks (Work 57). No database or server is used.
 *
 * 1. The analyzer in scripts/fixtures/admin-css.php reads small samples as
 *    it should: rules, conditions and !important; class, id and attribute
 *    names from PHP and JavaScript, including names built from a prefix at
 *    runtime; which selectors no markup can match; and which declarations a
 *    later declaration always overrides.
 *
 * 2. No rule of the Admin stylesheets is statically unmatched while nothing
 *    uses the custom properties it defines. With Chrome's CSS coverage
 *    (scripts/admin-css-runtime-test.php), such a rule is provably dead.
 *
 * 3. No declaration of the Admin stylesheets always loses to a later one: in
 *    the same rule, or in a later rule with the same selector under the same
 *    conditions or fewer, on every page that loads both.
 *
 * 4. The rules and declarations Work 57 retired are gone: each listed in
 *    scripts/fixtures/admin-css-retired.json occurs no more often than the
 *    number it lists as kept (the same selector or declaration elsewhere).
 *
 * 5. No label goes above a heading: no file of the release has an element
 *    with the class eyebrow or a class ending in -kicker, or a style for one.
 *
 * 6. A box that says a list is empty has space at its sides: a rule for one
 *    takes that away only together with the border (Work 95).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

error_reporting(E_ALL);
require __DIR__ . '/fixtures/admin-css.php';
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

// 1. The analyzer.
$sample = bac_parse("/* a { color: red } */\na { color: red; }\n@media (max-width: 10px) {\n  .b,\n  .c { margin: 0; color: #fff !important }\n}\n@keyframes spin { to { transform: rotate(1turn); } }\n");
$expect(count($sample) === 2 && $sample[0]['selector_text'] === 'a' && $sample[0]['line'] === 2, 'The parser skips comments and reads a rule with its line');
$expect(($sample[1]['selectors'] ?? []) === ['.b', '.c'] && ($sample[1]['context'] ?? []) === ['@media (max-width: 10px)'], 'The parser reads a selector list and its @media condition');
$expect(($sample[1]['declarations'][1]['important'] ?? false) === true && ($sample[1]['declarations'][1]['value'] ?? '') === '#fff', 'The parser reads !important apart from the value');

$fixture = sys_get_temp_dir() . '/bms-admin-css-test-' . bin2hex(random_bytes(4));
mkdir($fixture . '/admin', 0700, true);
file_put_contents($fixture . '/admin/sample.php', "<?php\n// <div class=\"commented-out\">\n\$status = 'draft';\necho '<div class=\"known-card status-' . \$status . '\" data-sample-open id=\"sample-panel\">';\n?>\n<span class=\"inline-html\"></span>\n");
file_put_contents($fixture . '/admin/sample.js', "/* <b class=\"js-comment\"> */\nconst kind = 'x';\nelement.className = `js-made is-\${kind}`;\nelement.dataset.sampleState = 'on';\n");
$index = bac_markup_index($fixture);
$matchable = static fn(string $selector): bool => bac_selector_unmatched($index, $selector) === null;
$expect($matchable('.known-card') && $matchable('.inline-html') && $matchable('.js-made') && $matchable('#sample-panel'), 'Classes and ids in PHP strings, inline HTML and JavaScript templates are found');
$expect($matchable('.status-published') && $matchable('.is-anything'), 'A name built at runtime from a prefix counts as present');
$expect(!$matchable('.commented-out') && !$matchable('.js-comment'), 'Names inside comments are not markup');
$expect($matchable('[data-sample-open]') && $matchable('[data-sample-state="on"]') && !$matchable('[data-missing]'), 'Attributes, including dataset names, are found');
$expect(!$matchable('.known-card .missing') && $matchable(':is(.known-card, .missing) a') && $matchable('div:not(.missing)'), 'A compound needs its names; :is() needs one, and :not() none');
bac_remove_fixture($fixture);

$overridden = static function (string $css): array {
    return array_keys(bac_overridden(['assets/admin.css' => bac_parse($css)]));
};
$expect($overridden('.a { color: red; } .a { color: blue; }') === ['assets/admin.css:0:0'], 'A later rule with the same selector overrides an earlier declaration');
$expect($overridden('.a { margin-top: 1px; } .a { margin: 0; }') === ['assets/admin.css:0:0'], 'A later shorthand overrides an earlier longhand');
$expect($overridden('.a { margin: 0; } .a { margin-top: 1px; }') === [], 'A later longhand does not override a shorthand');
$expect($overridden('.a { color: red; } @media (max-width: 10px) { .a { color: blue; } }') === [], 'A later rule under a condition does not always override');
$expect($overridden('.a { color: red !important; } .a { color: blue; }') === [], 'A later declaration without !important does not override an important one');
$expect($overridden('.a, .b { color: red; } .a { color: blue; }') === [], 'Every selector of the rule needs a later override');
$expect($overridden('.a { width: 100%; width: min(10px, 50%); }') === [], 'A value an older browser drops does not override');
$expect($overridden('.a { width: 100%; width: var(--w); }') === ['assets/admin.css:0:0'], 'A var() value always overrides');

// 2. No statically dead rule.
$candidates = bac_dead_candidates($root);
$list = array_map(static fn(array $rule): string => $rule['file'] . ':' . $rule['line'] . ' ' . substr($rule['selector_text'], 0, 70), array_values($candidates));
$expect($candidates === [], 'No Admin rule is unmatched by every runtime file while its custom properties are unused (' . count($candidates)
    . ($list === [] ? '' : ', such as ' . implode('; ', array_slice($list, 0, 8))) . ')');

// 3. No always-overridden declaration.
$sheets = [];
foreach (bac_admin_stylesheets() as $file) {
    $sheets[$file] = bac_parse((string)file_get_contents($root . '/' . $file));
}
$losing = [];
foreach (bac_overridden($sheets) as $entry) {
    $losing[] = $entry['file'] . ':' . $entry['declaration']['line'] . ' ' . substr($entry['rule']['selector_text'], 0, 50) . ' { ' . $entry['declaration']['property'] . ' } <- ' . implode(', ', $entry['by']);
}
$expect($losing === [], 'No Admin declaration always loses to a later one (' . count($losing) . ($losing === [] ? '' : ', such as ' . implode('; ', array_slice($losing, 0, 6))) . ')');

// 4. The retired rules and declarations are gone.
$retired = json_decode((string)file_get_contents(__DIR__ . '/fixtures/admin-css-retired.json'), true);
$expect(is_array($retired) && isset($retired['rules'], $retired['declarations']), 'The list of retired rules and declarations reads');
$ruleCounts = [];
$declarationCounts = [];
foreach ($sheets as $file => $rules) {
    foreach ($rules as $rule) {
        $ruleKey = bac_rule_key($file, $rule);
        $ruleCounts[$ruleKey] = ($ruleCounts[$ruleKey] ?? 0) + 1;
        foreach ($rule['declarations'] as $declaration) {
            $declarationKey = $ruleKey . ' | ' . $declaration['property'] . ': ' . $declaration['value'] . ($declaration['important'] ? ' !important' : '');
            $declarationCounts[$declarationKey] = ($declarationCounts[$declarationKey] ?? 0) + 1;
        }
    }
}
foreach (['rules' => $ruleCounts, 'declarations' => $declarationCounts] as $kind => $counts) {
    $remaining = [];
    $listed = 0;
    foreach ((array)($retired[$kind] ?? []) as $key => $kept) {
        $listed++;
        if (($counts[$key] ?? 0) > (int)$kept) {
            $remaining[] = $key;
        }
    }
    $expect($listed > 0 && $remaining === [], 'Every retired ' . substr($kind, 0, -1) . ' is gone (' . $listed . ' listed, ' . count($remaining) . ' remaining'
        . ($remaining === [] ? '' : ', such as ' . implode('; ', array_slice($remaining, 0, 5))) . ')');
}

// 5. No label above a heading, in any file of the release.
/** The label classes a file of the release names, as markup or as a selector. */
$labelClasses = static function (string $name, string $source): array {
    if (str_ends_with($name, '.css')) {
        preg_match_all('/\.(eyebrow|[A-Za-z0-9_-]*-kicker)(?![A-Za-z0-9_-])/', bac_strip_comments($source), $match);
        return array_values(array_unique($match[1]));
    }
    $pieces = match (pathinfo($name, PATHINFO_EXTENSION)) {
        'php' => bac_php_pieces($source),
        'js' => bac_js_pieces($source),
        'json' => bac_json_pieces($source),
        default => [['text' => $source]],
    };
    $found = [];
    foreach ($pieces as $piece) {
        foreach (preg_split('/[^A-Za-z0-9_-]+/', $piece['text']) ?: [] as $word) {
            if ($word === 'eyebrow' || str_ends_with($word, '-kicker')) {
                $found[$word] = true;
            }
        }
    }
    return array_keys($found);
};
$expect($labelClasses('a.php', '<p class="eyebrow">A</p>') === ['eyebrow'] && $labelClasses('a.php', "<?php echo '<p class=\"card-kicker\">A</p>';") === ['card-kicker']
    && $labelClasses('a.js', "node.className = 'eyebrow';") === ['eyebrow'] && $labelClasses('a.css', '.meta, .eyebrow { color: red; }') === ['eyebrow']
    && $labelClasses('a.css', 'p.page-kicker a { color: red; }') === ['page-kicker'], 'A label class is found in markup, in a script and in a selector');
$expect($labelClasses('a.php', '<?php // class="eyebrow"' . "\n" . '$eyebrow = $_POST["homepage_eyebrow"];') === []
    && $labelClasses('a.css', '/* .eyebrow */ .eyebrows, .kicker-row { color: red; }') === [], 'A comment, a variable, a setting name and a longer name are not one');
$releaseFiles = bac_runtime_files($root, 'php|js|json|css|html|svg');
$labelled = [];
foreach ($releaseFiles as $file) {
    foreach ($labelClasses($file, (string)file_get_contents($root . '/' . $file)) as $class) {
        $labelled[] = $file . ' ' . $class;
    }
}
$expect(in_array('admin/_layout.php', $releaseFiles, true) && in_array('assets/style.css', $releaseFiles, true) && $labelled === [],
    'No file of the release has a label above a heading, or a style for one (' . count($labelled) . ($labelled === [] ? '' : ', such as ' . implode('; ', array_slice($labelled, 0, 8))) . ')');

// 6. The boxes that say a list is empty.
$atTheEdge = [];
$boxes = 0;
foreach ($sheets as $file => $rules) {
    foreach ($rules as $rule) {
        $set = array_column($rule['declarations'], 'value', 'property');
        if (!isset($set['padding']) || preg_match('/\.[a-z-]*-empty(-state)?\)?$/', implode(' ', $rule['selectors'])) !== 1) {
            continue;
        }
        $boxes++;
        $sides = preg_split('/\s+/', trim($set['padding'])) ?: [];
        if (preg_match('/^0(px)?$/', $sides[1] ?? $sides[0]) === 1 && !in_array($set['border'] ?? '', ['0', 'none'], true)) {
            $atTheEdge[] = $file . ':' . $rule['line'] . ' ' . $rule['selector_text'];
        }
    }
}
$expect($boxes >= 8 && $atTheEdge === [], 'A box that says a list is empty has space at its sides (' . $boxes . ' rules' . ($atTheEdge === [] ? '' : ', not ' . implode('; ', $atTheEdge)) . ')');

fwrite(STDOUT, "\nDead Admin CSS static test: {$checks} checks, {$failures} failed.\n");
exit($failures === 0 ? 0 : 1);
