<?php
/**
 * Code that cannot change what happens, static check (Work 66D). No
 * database or server is used.
 *
 * - No if, elseif, or else block in the application is empty. A block
 *   with no code and no comment does nothing. A block that holds only a
 *   comment is kept: it says why nothing is done. Before Work 66D, three if
 *   blocks were empty: two in admin/content.php, one in
 *   admin/page-delete.php.
 * - bms_slugify() never returns '': for text with no letter or digit it
 *   gives untitled- and the date and time. So no code compares what it
 *   returns with '': such a comparison always gives the same answer, often
 *   with a fallback that never runs. Before Work 66D, 46 comparisons did, in
 *   25 files.
 * - No function_exists() check asks about a bms_require_ function, such as
 *   an access check: each always runs where it is called. Before Work 66D,
 *   Restore Over Current asked about bms_require_content_file_access() for
 *   a Stream Post's revision, and not for a Page's.
 *
 * Only the application is read, not scripts/. BMS_CODE_STRUCTURE_TEST_SOURCE
 * optionally selects the application tree to test, for example a checkout
 * of an earlier commit.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

error_reporting(E_ALL);
$root = rtrim((string)getenv('BMS_CODE_STRUCTURE_TEST_SOURCE') ?: dirname(__DIR__), '/');
$failures = 0;
$expect = static function (bool $condition, string $label, array $details = []) use (&$failures): void {
    fwrite(STDOUT, ($condition ? 'PASS ' : 'FAIL ') . $label . "\n");
    if (!$condition) {
        $failures++;
        foreach (array_slice($details, 0, 80) as $detail) {
            fwrite(STDOUT, '    ' . $detail . "\n");
        }
        if (count($details) > 80) {
            fwrite(STDOUT, '    ... and ' . (count($details) - 80) . " more\n");
        }
    }
};

/** The application's PHP files, by path from $root, with their tokens. */
function code_structure_files(string $root): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        static fn(SplFileInfo $file): bool => !in_array($file->getFilename(), ['.git', 'scripts', 'docs', 'node_modules'], true)
    ));
    foreach ($iterator as $file) {
        if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
            $relative = substr($file->getPathname(), strlen($root) + 1);
            $files[$relative] = array_values(array_filter(
                token_get_all((string)file_get_contents($file->getPathname())),
                static fn(mixed $token): bool => !is_array($token) || $token[0] !== T_WHITESPACE
            ));
        }
    }
    ksort($files);
    return $files;
}

/** The index of the token that closes the bracket opened at $open. */
function code_structure_close(array $tokens, int $open): int
{
    $pairs = ['(' => ')', '{' => '}', '[' => ']'];
    $opening = is_array($tokens[$open]) ? '{' : $tokens[$open];
    $depth = 0;
    for ($i = $open, $count = count($tokens); $i < $count; $i++) {
        $text = is_array($tokens[$i]) ? (in_array($tokens[$i][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true) ? '{' : '') : $tokens[$i];
        if ($text === $opening) {
            $depth++;
        } elseif ($text === $pairs[$opening]) {
            $depth--;
            if ($depth === 0) {
                return $i;
            }
        }
    }
    return count($tokens) - 1;
}

function code_structure_line(array $tokens, int $index): int
{
    for ($i = $index; $i >= 0; $i--) {
        if (is_array($tokens[$i])) {
            return $tokens[$i][2];
        }
    }
    return 0;
}

/** Whether the token at $index is '' or "". */
function code_structure_empty_string(array $tokens, int $index): bool
{
    return is_array($tokens[$index] ?? null) && $tokens[$index][0] === T_CONSTANT_ENCAPSED_STRING && in_array($tokens[$index][1], ["''", '""'], true);
}

function code_structure_comparison(array $tokens, int $index): bool
{
    return is_array($tokens[$index] ?? null) && in_array($tokens[$index][0], [T_IS_IDENTICAL, T_IS_NOT_IDENTICAL, T_IS_EQUAL, T_IS_NOT_EQUAL], true);
}

/** The end of the function, method, or closure whose body holds $index, or of the file. */
function code_structure_scope_end(array $tokens, int $index): int
{
    $end = count($tokens) - 1;
    foreach ($tokens as $i => $token) {
        if ($i >= $index) {
            break;
        }
        if (is_array($token) && $token[0] === T_FUNCTION) {
            for ($open = $i + 1; isset($tokens[$open]) && $tokens[$open] !== '{' && $tokens[$open] !== ';'; $open++) {
            }
            if (($tokens[$open] ?? null) === '{') {
                $close = code_structure_close($tokens, $open);
                if ($open < $index && $close > $index && $close < $end) {
                    $end = $close;
                }
            }
        }
    }
    return $end;
}

$files = code_structure_files($root);

// Empty blocks.
$empty = [];
foreach ($files as $relative => $tokens) {
    foreach ($tokens as $i => $token) {
        if (!is_array($token) || !in_array($token[0], [T_IF, T_ELSEIF, T_ELSE], true)) {
            continue;
        }
        $open = $token[0] === T_ELSE ? $i + 1 : code_structure_close($tokens, $i + 1) + 1;
        if (($tokens[$open] ?? null) === '{' && ($tokens[$open + 1] ?? null) === '}') {
            $empty[] = $relative . ':' . $token[2] . ' ' . strtolower(substr(token_name($token[0]), 2));
        }
    }
}
$expect($empty === [], 'No if, elseif, or else block is empty', $empty);

// bms_slugify() and ''.
require_once $root . '/_bonumark_stream/app/functions-text.php';
$slugs = [];
foreach (['', '   ', '---', '!?!', 'Ünï', "\u{00A0}"] as $text) {
    $slugs[] = bms_slugify($text);
}
$expect(!in_array('', $slugs, true), 'bms_slugify() never returns \'\', even for text with no letter or digit (' . implode(', ', $slugs) . ')');

$compared = [];
foreach ($files as $relative => $tokens) {
    foreach ($tokens as $i => $token) {
        if (!is_array($token) || $token[0] !== T_STRING || strtolower($token[1]) !== 'bms_slugify' || ($tokens[$i + 1] ?? null) !== '(') {
            continue;
        }
        $previous = $tokens[$i - 1] ?? null;
        if (is_array($previous) && in_array($previous[0], [T_FUNCTION, T_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) {
            continue;
        }
        $close = code_structure_close($tokens, $i + 1);
        // bms_slugify(...) === '' and '' === bms_slugify(...).
        if ((code_structure_comparison($tokens, $close + 1) && code_structure_empty_string($tokens, $close + 2))
            || (code_structure_comparison($tokens, $i - 1) && code_structure_empty_string($tokens, $i - 2))) {
            $compared[] = $relative . ':' . $token[2] . ' bms_slugify(...) is compared with \'\'';
            continue;
        }
        // $slug = bms_slugify(...); then $slug === '' before $slug is set again.
        $variable = $tokens[$i - 2] ?? null;
        if (($tokens[$i - 1] ?? null) !== '=' || !is_array($variable) || $variable[0] !== T_VARIABLE
            || (is_array($tokens[$i - 3] ?? null) && in_array($tokens[$i - 3][0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) || ($tokens[$i - 3] ?? null) === ']') {
            continue;
        }
        $end = code_structure_scope_end($tokens, $i);
        for ($j = $close + 1; $j <= $end; $j++) {
            if (!is_array($tokens[$j]) || $tokens[$j][0] !== T_VARIABLE || $tokens[$j][1] !== $variable[1]) {
                continue;
            }
            if (($tokens[$j + 1] ?? null) === '=' && ($tokens[$j - 1] ?? null) !== '&') {
                break;
            }
            if ((code_structure_comparison($tokens, $j + 1) && code_structure_empty_string($tokens, $j + 2))
                || (code_structure_comparison($tokens, $j - 1) && code_structure_empty_string($tokens, $j - 2))) {
                $compared[] = $relative . ':' . code_structure_line($tokens, $j) . ' ' . $variable[1] . ', set by bms_slugify() on line ' . $token[2] . ', is compared with \'\'';
            }
        }
    }
}
$expect($compared === [], 'No code compares what bms_slugify() returns with \'\'', $compared);

// function_exists() and bms_require_ functions.
$guarded = [];
foreach ($files as $relative => $tokens) {
    foreach ($tokens as $i => $token) {
        if (is_array($token) && $token[0] === T_STRING && strtolower($token[1]) === 'function_exists' && ($tokens[$i + 1] ?? null) === '('
            && is_array($tokens[$i + 2] ?? null) && $tokens[$i + 2][0] === T_CONSTANT_ENCAPSED_STRING
            && str_starts_with(strtolower(trim($tokens[$i + 2][1], '\'"')), 'bms_require_')) {
            $guarded[] = $relative . ':' . $token[2] . ' function_exists(' . $tokens[$i + 2][1] . ')';
        }
    }
}
$expect($guarded === [], 'No function_exists() check asks about a bms_require_ function', $guarded);

if ($failures > 0) {
    fwrite(STDERR, "Code structure test failed: {$failures} check(s).\n");
    exit(1);
}
fwrite(STDOUT, "Code structure test passed.\n");
