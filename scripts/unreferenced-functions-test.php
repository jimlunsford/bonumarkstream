<?php
/**
 * Unreferenced functions, static check (Work 60). No database or server is
 * used.
 *
 * Every bms_ function is in use: something that runs calls it or names it
 * in a string (a callback such as 'bms_database_row_to_content_page'). A
 * function is in use when code outside every bms_ function refers to it, or
 * another function in use does. Code outside every bms_ function is a
 * file's own code, methods, closures written outside a function, and the
 * installer's bm_ functions. A function that refers only to itself is not
 * in use. Before Work 60, 48 functions were not: 43 nothing referred to,
 * and 5 only those referred to.
 *
 * The tests in scripts/ do not count: a function only a test calls is code
 * production never runs, and its test should test the code that does. The
 * one exception is named below: bms_db_insert_initial_data(), the helper
 * that writes a disposable install's first rows. It counts while a test
 * calls it, including in PHP a test writes into a string to run in a
 * disposable site.
 *
 * scripts/fixtures/php-static-analysis.php reads the application's PHP.
 *
 * BMS_UNREFERENCED_FUNCTIONS_TEST_SOURCE optionally selects the application
 * tree to test, for example a checkout of an earlier commit.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

error_reporting(E_ALL);
require __DIR__ . '/fixtures/php-static-analysis.php';

$root = rtrim((string)getenv('BMS_UNREFERENCED_FUNCTIONS_TEST_SOURCE') ?: dirname(__DIR__), '/');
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

$app = new PsaApplication($root);

/** The bms_ function whose body holds code in $scope, or '' for code outside every bms_ function. */
$referrer = static function (array $file, int $scope): string {
    while ($scope !== 0) {
        $kind = $file['scopes'][$scope]['kind'];
        if ($kind === 'method' || $kind === 'class') {
            return '';
        }
        if ($kind === 'function') {
            $name = strtolower($file['scopes'][$scope]['name']);
            return str_starts_with($name, 'bms_') ? $name : '';
        }
        $scope = (int)$file['scopes'][$scope]['parent'];
    }
    return '';
};

// Who refers to each function: other functions, or '' for code that always
// counts (code outside every bms_ function).
$referredBy = [];
foreach ($app->files as $file) {
    foreach ([...$file['calls'], ...$file['strings']] as $reference) {
        $from = $referrer($file, $reference['scope']);
        if ($from !== $reference['name']) {
            $referredBy[$reference['name']][$from] = true;
        }
    }
}

// The one function only tests may use: the test helper.
$testHelpers = ['bms_db_insert_initial_data'];
$application = array_fill_keys(array_keys($app->files), true);
$tests = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/scripts', FilesystemIterator::SKIP_DOTS));
foreach ($tests as $test) {
    $path = $test->getPathname();
    if (isset($application[$path]) || $path === $root . '/scripts/fixtures/php-static-analysis.php' || !preg_match('/\.(php|js|cjs)$/', $path)) {
        continue;
    }
    if (str_ends_with($path, '.php')) {
        $file = psa_read_file($path, $root);
        $names = array_column([...$file['calls'], ...$file['strings']], 'name');
        $texts = array_map(static fn(PhpToken $token): string => $token->text, array_filter($file['tokens'],
            static fn(PhpToken $token): bool => $token->id === T_CONSTANT_ENCAPSED_STRING || $token->id === T_ENCAPSED_AND_WHITESPACE));
    } else {
        $names = [];
        $texts = [(string)file_get_contents($path)];
    }
    // PHP a test writes into a string, to run in a disposable site.
    foreach ($texts as $text) {
        preg_match_all('/\b(bms_[A-Za-z0-9_]+)\s*\(/', $text, $matches);
        $names = [...$names, ...array_map('strtolower', $matches[1])];
    }
    foreach (array_intersect($testHelpers, $names) as $name) {
        $referredBy[$name][''] = true;
    }
}

// The functions in use: those code that always counts refers to, and
// those a function in use refers to.
$refersTo = [];
foreach ($referredBy as $name => $referrers) {
    foreach (array_keys($referrers) as $from) {
        $refersTo[$from][$name] = true;
    }
}
$inUse = [];
$queue = array_keys($refersTo[''] ?? []);
while ($queue !== []) {
    $name = array_pop($queue);
    if (isset($inUse[$name])) {
        continue;
    }
    $inUse[$name] = true;
    foreach (array_keys($refersTo[$name] ?? []) as $next) {
        if (!isset($inUse[$next])) {
            $queue[] = $next;
        }
    }
}

$never = [];
$onlyUnused = [];
foreach ($app->definitions as $name => $definers) {
    if (isset($inUse[$name])) {
        continue;
    }
    $file = $app->files[$definers[0]];
    $where = $file['relative'] . ':' . $file['functions'][$name]['line'] . ' ' . $file['functions'][$name]['name'] . '()';
    if (!isset($referredBy[$name])) {
        $never[] = $where . ': nothing refers to it';
    } else {
        $onlyUnused[] = $where . ': only ' . implode(', ', array_map(static fn(string $from): string => $from . '()', array_keys($referredBy[$name])))
            . ' ' . (count($referredBy[$name]) === 1 ? 'refers' : 'refer') . ' to it, and nothing uses ' . (count($referredBy[$name]) === 1 ? 'that' : 'those');
    }
}
fwrite(STDOUT, sprintf("     %d bms_ functions: %d in use, %d nothing refers to, %d only unused functions refer to\n",
    count($app->definitions), count($app->definitions) - count($never) - count($onlyUnused), count($never), count($onlyUnused)));
$expect($never === [] && $onlyUnused === [], 'Every bms_ function is in use', [...$never, ...$onlyUnused]);

if ($failures > 0) {
    fwrite(STDERR, "Unreferenced functions test failed: {$failures} check(s).\n");
    exit(1);
}
fwrite(STDOUT, "Unreferenced functions test passed.\n");
