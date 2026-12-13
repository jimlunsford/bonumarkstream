<?php
/**
 * JavaScript cleanup, static checks (Work 59B). No database or server is
 * used.
 *
 * 1. The dead code Work 59B removed stays gone: in assets/stream.js, and
 *    in assets/stream-owner.js and assets/profile-editor.js, which hold code
 *    it held before Work 65G, the unused clearPreview, the copy-link buttons
 *    for data-copy-url and the data-stream-counter counter, which no
 *    template emits; in
 *    assets/editor.js the select-all handler that assets/admin.js replaced.
 *    No template emits the markup they served, and admin.js still serves
 *    data-select-all.
 *
 * 2. No function declared in the core scripts (assets/*.js and sw.js) goes
 *    unreferenced: its name occurs in code somewhere besides its
 *    declaration, not counting comments or strings.
 *
 * 3. One of each helper the scripts shared by copying (Work 59B): the CSRF
 *    reader, setStatus, and the scheduled-post heartbeat's ping are defined
 *    once, in assets/shared.js, and no other script reads a form's
 *    csrf_token field itself. Each helper assets/shared.js offers is used by
 *    another script.
 *
 * BMS_JAVASCRIPT_CLEANUP_TEST_SOURCE optionally selects the application tree
 * to test, for example a checkout of an earlier commit.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

error_reporting(E_ALL);
$root = rtrim((string)getenv('BMS_JAVASCRIPT_CLEANUP_TEST_SOURCE') ?: dirname(__DIR__), '/');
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
 * $source without comments and, unless $keepStrings, without the text of its
 * strings, template literals and regular expressions: the code alone. A
 * small tokenizer: a slash starts a regular expression where an operand is
 * expected, and ${...} in a template literal is code.
 */
function cleanup_code(string $source, bool $keepStrings): string
{
    $position = 0;
    return cleanup_code_until($source, $position, $keepStrings, false);
}

/** Reads code from $position to the end, or to the } that closes a ${. */
function cleanup_code_until(string $source, int &$position, bool $keepStrings, bool $inTemplate): string
{
    $out = '';
    $length = strlen($source);
    $depth = 0;
    $last = '';
    $word = '';
    while ($position < $length) {
        $char = $source[$position];
        $next = $source[$position + 1] ?? '';
        if ($char === '/' && $next === '/') {
            $end = strpos($source, "\n", $position);
            $position = $end === false ? $length : $end;
            continue;
        }
        if ($char === '/' && $next === '*') {
            $end = strpos($source, '*/', $position + 2);
            $position = $end === false ? $length : $end + 2;
            $out .= ' ';
            continue;
        }
        if ($char === "'" || $char === '"') {
            $start = $position++;
            while ($position < $length && $source[$position] !== $char && $source[$position] !== "\n") {
                $position += $source[$position] === '\\' ? 2 : 1;
            }
            $position++;
            $out .= $keepStrings ? substr($source, $start, $position - $start) : $char . $char;
            $last = $char;
            $word = '';
            continue;
        }
        if ($char === '`') {
            $out .= '`';
            $position++;
            while ($position < $length && $source[$position] !== '`') {
                if ($source[$position] === '\\') {
                    $out .= $keepStrings ? substr($source, $position, 2) : '';
                    $position += 2;
                } elseif ($source[$position] === '$' && ($source[$position + 1] ?? '') === '{') {
                    $position += 2;
                    $out .= '${' . cleanup_code_until($source, $position, $keepStrings, true) . '}';
                } else {
                    $out .= $keepStrings ? $source[$position] : '';
                    $position++;
                }
            }
            $position++;
            $out .= '`';
            $last = '`';
            $word = '';
            continue;
        }
        if ($char === '/' && ($last === '' || str_contains('(,=:[!&|?{};+-*%<>~^', $last) || in_array($word, ['return', 'typeof', 'case', 'do', 'else', 'in', 'of', 'new', 'delete', 'void', 'throw', 'instanceof', 'yield', 'await'], true))) {
            // A regular expression literal, to the closing slash on this line.
            $scan = $position + 1;
            $class = false;
            while ($scan < $length && $source[$scan] !== "\n" && ($class || $source[$scan] !== '/')) {
                if ($source[$scan] === '\\') {
                    $scan++;
                } elseif ($source[$scan] === '[') {
                    $class = true;
                } elseif ($source[$scan] === ']') {
                    $class = false;
                }
                $scan++;
            }
            if ($scan < $length && $source[$scan] === '/') {
                $scan++;
                while ($scan < $length && ctype_alpha($source[$scan])) {
                    $scan++;
                }
                $out .= $keepStrings ? substr($source, $position, $scan - $position) : '/r/';
                $position = $scan;
                $last = '/';
                $word = '';
                continue;
            }
        }
        if ($inTemplate && $char === '{') {
            $depth++;
        } elseif ($inTemplate && $char === '}') {
            if ($depth === 0) {
                $position++;
                return $out;
            }
            $depth--;
        }
        $out .= $char;
        $position++;
        if (preg_match('/[\w$]/', $char)) {
            $word = ($last !== '' && preg_match('/[\w$]/', $last) ? $word : '') . $char;
            $last = $char;
        } elseif (!ctype_space($char)) {
            $last = $char;
            $word = '';
        }
    }
    return $out;
}

/** The core scripts: path => source. */
function cleanup_scripts(string $root): array
{
    $scripts = [];
    foreach (array_merge(glob($root . '/assets/*.js') ?: [], [$root . '/sw.js']) as $path) {
        if (is_file($path)) {
            $scripts[substr($path, strlen($root) + 1)] = (string)file_get_contents($path);
        }
    }
    ksort($scripts);
    return $scripts;
}

/** Which of $needles occur in $haystack. */
function cleanup_present(string $haystack, array $needles): array
{
    return array_values(array_filter($needles, static fn(string $needle): bool => str_contains($haystack, $needle)));
}

$scripts = cleanup_scripts($root);
$expect(isset($scripts['assets/stream.js'], $scripts['assets/editor.js'], $scripts['assets/admin.js'], $scripts['sw.js']), 'The core scripts are found (' . implode(', ', array_keys($scripts)) . ')');

// The tokenizer: comments go, strings stay or go, and code in a template
// literal and a regular expression with quotes are read as such.
$sample = <<<'JS'
var a = 'x/*y'; // note
var b = /['"]\//g; /* c */ var t = `n ${f({k: 1})} m`; return /a}b/.test(z) ? a / 2 : g('*/');
JS;
$kept = <<<'JS'
var a = 'x/*y'; 
var b = /['"]\//g;   var t = `n ${f({k: 1})} m`; return /a}b/.test(z) ? a / 2 : g('*/');
JS;
$code = <<<'JS'
var a = ''; 
var b = /r/;   var t = `${f({k: 1})}`; return /r/.test(z) ? a / 2 : g('');
JS;
$expect(cleanup_code($sample, true) === $kept, 'The tokenizer removes comments and keeps strings, regular expressions and template code');
$expect(cleanup_code($sample, false) === $code, 'Without strings, the tokenizer keeps only code');

$stream = cleanup_code(($scripts['assets/stream.js'] ?? '') . "\n" . ($scripts['assets/stream-owner.js'] ?? '') . "\n" . ($scripts['assets/profile-editor.js'] ?? ''), true);
$editor = cleanup_code($scripts['assets/editor.js'] ?? '', true);
$admin = cleanup_code($scripts['assets/admin.js'] ?? '', true);

// 1. The removed code.
$left = cleanup_present($stream, ['clearPreview', 'setupCopyLinks', 'data-copy-url', 'copyInitialized', 'data-stream-counter', 'updateCounter', 'near-limit']);
$expect($left === [], 'assets/stream.js, assets/stream-owner.js and assets/profile-editor.js have no clearPreview, copy-link buttons or post counter' . ($left === [] ? '' : ': still ' . implode(', ', $left)));
$left = cleanup_present($editor, ['attachSelectAll', 'data-select-all']);
$expect($left === [], 'assets/editor.js has no select-all handler' . ($left === [] ? '' : ': still ' . implode(', ', $left)));
$expect(str_contains($admin, 'function attachSelectAllControls') && str_contains($admin, "querySelectorAll('[data-select-all]')"), 'assets/admin.js serves the data-select-all controls');

// The markup they served: no template, view or theme emits it.
$emitters = [];
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    $relative = substr((string)$file, strlen($root) + 1);
    if (!preg_match('/\.(php|json|html)$/', $relative) || preg_match('#^(scripts|docs|\.git)/#', $relative)) {
        continue;
    }
    foreach (cleanup_present((string)file_get_contents((string)$file), ['data-copy-url', 'data-stream-counter']) as $needle) {
        $emitters[] = $relative . ' (' . $needle . ')';
    }
}
$expect($emitters === [], 'No template emits data-copy-url or data-stream-counter' . ($emitters === [] ? '' : ': ' . implode(', ', $emitters)));

// 2. No unreferenced function.
$unreferenced = [];
foreach ($scripts as $path => $source) {
    $source = cleanup_code($source, false);
    // Declarations stand where a statement can: not a named function
    // expression such as an immediately invoked (function name() {...}()).
    preg_match_all('/(?:^|[;{}])\s*function\s+([A-Za-z_$][\w$]*)\s*\(/', $source, $declarations);
    foreach (array_unique($declarations[1]) as $name) {
        $uses = preg_match_all('/(?<![\w$])' . preg_quote($name, '/') . '(?![\w$])/', $source);
        $declared = preg_match_all('/\bfunction\s+' . preg_quote($name, '/') . '\s*\(/', $source);
        if ($uses <= $declared) {
            $unreferenced[] = $path . ': ' . $name;
        }
    }
}
$expect($unreferenced === [], 'Every function declared in the core scripts is referenced' . ($unreferenced === [] ? '' : ': not ' . implode(', ', $unreferenced)));

// 3. One of each helper.
$helpers = [
    'The CSRF reader' => '/\bfunction\s+csrfToken\s*\(|\bcsrfToken\s*=\s*function\b/',
    'setStatus' => '/\bfunction\s+setStatus\s*\(|\bsetStatus\s*=\s*function\b/',
    'The heartbeat\'s ping' => '/\bfunction\s+ping\s*\(|\bping\s*=\s*function\b/',
];
foreach ($helpers as $label => $pattern) {
    $found = [];
    foreach ($scripts as $path => $source) {
        $count = preg_match_all($pattern, cleanup_code($source, false));
        if ($count > 0) {
            $found[] = $path . ($count > 1 ? ' (' . $count . ')' : '');
        }
    }
    $expect($found === ['assets/shared.js'], $label . ' is defined once, in assets/shared.js (' . ($found === [] ? 'nowhere' : implode(', ', $found)) . ')');
}
$readers = [];
foreach ($scripts as $path => $source) {
    if ($path !== 'assets/shared.js' && preg_match('/name=["\x27]?csrf_token\b/', cleanup_code($source, true)) === 1) {
        $readers[] = $path;
    }
}
$expect($readers === [], 'No other script reads a form\'s csrf_token field itself' . ($readers === [] ? '' : ': ' . implode(', ', $readers)));
$offered = [];
if (preg_match('/window\.BonumarkShared\s*=\s*\{(.*?)\}/s', cleanup_code($scripts['assets/shared.js'] ?? '', false), $exports) === 1) {
    preg_match_all('/([A-Za-z_$][\w$]*)\s*:/', $exports[1], $keys);
    $offered = $keys[1];
}
$unused = [];
foreach ($offered as $name) {
    $users = array_filter($scripts, static fn(string $source, string $path): bool => $path !== 'assets/shared.js' && preg_match('/\.' . preg_quote($name, '/') . '\b/', cleanup_code($source, false)) === 1, ARRAY_FILTER_USE_BOTH);
    if ($users === []) {
        $unused[] = $name;
    }
}
$expect(in_array('csrfToken', $offered, true) && in_array('setStatus', $offered, true) && in_array('startHeartbeat', $offered, true) && $unused === [], 'Another script uses each helper assets/shared.js offers (' . implode(', ', $offered) . ($unused === [] ? '' : '; unused: ' . implode(', ', $unused)) . ')');

fwrite(STDOUT, "\nJavaScript cleanup test: " . ($checks - $failures) . ' passed, ' . $failures . " failed.\n");
exit($failures === 0 ? 0 : 1);
