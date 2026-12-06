<?php
/**
 * Include closure, static check (Work 60). No database or server is used.
 *
 * Every call to a bms_ function in the application's PHP is made where the
 * file that defines the function is loaded by the calling file itself: by
 * its require lines and the files those load (its require closure). Before
 * Work 60, 936 calls in 40 files relied on some other file having loaded
 * what they call. Most were in the ActivityPub files, which only
 * database.php loaded; in a request that loads such a file another way, a
 * call like that stops the request with a fatal error, as
 * bms_markdown_to_html() did in Work 49.
 *
 * scripts/fixtures/php-static-analysis.php says what a call can rely on. In
 * short: the calling file's require closure; what a require line, or a call
 * to a function whose body is only require lines, loaded before the call in
 * the same function; for a view (theme templates and components,
 * migrations, admin/_activitypub-view.php), what every file that includes
 * it had loaded; and a function a function_exists() check has found.
 *
 * The CLI tools in scripts/ are left out: they load the files of a site
 * root they work out ($root), which this check cannot read.
 * scripts/entry-points-runtime-test.php runs three of them.
 *
 * Also checked: every bms_ function the application calls is defined, and
 * no two files define the same one.
 *
 * BMS_INCLUDE_CLOSURE_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

error_reporting(E_ALL);
require __DIR__ . '/fixtures/php-static-analysis.php';

$root = rtrim((string)getenv('BMS_INCLUDE_CLOSURE_TEST_SOURCE') ?: dirname(__DIR__), '/');
$failures = 0;
$expect = static function (bool $condition, string $label, array $details = []) use (&$failures): void {
    fwrite(STDOUT, ($condition ? 'PASS ' : 'FAIL ') . $label . "\n");
    if (!$condition) {
        $failures++;
        foreach (array_slice($details, 0, 60) as $detail) {
            fwrite(STDOUT, '    ' . $detail . "\n");
        }
        if (count($details) > 60) {
            fwrite(STDOUT, '    ... and ' . (count($details) - 60) . " more\n");
        }
    }
};

$app = new PsaApplication($root);

$duplicates = [];
foreach ($app->definitions as $name => $definers) {
    if (count($definers) > 1) {
        $duplicates[] = $name . ': ' . implode(', ', array_map([$app, 'relative'], $definers));
    }
}
$expect($duplicates === [], 'No two files define the same bms_ function', $duplicates);

$checked = 0;
$inside = 0;
$guarded = 0;
$undefined = [];
$outside = [];
$outsideFiles = [];
foreach ($app->files as $path => $file) {
    if (str_starts_with($file['relative'], 'scripts/')) {
        continue;
    }
    foreach ($file['calls'] as $call) {
        if (!isset($app->definitions[$call['name']])) {
            if ($app->guardFor($path, $call) === null) {
                $undefined[] = $file['relative'] . ':' . $call['line'] . ' calls ' . $call['name'] . '(), which no file defines';
            }
            continue;
        }
        $checked++;
        if ($app->definedIn($call['name'], $app->context($path, $call['pos'], $call['scope']))) {
            $inside++;
        } elseif ($app->guardFor($path, $call) !== null) {
            $guarded++;
        } else {
            $outside[] = $file['relative'] . ':' . $call['line'] . ' calls ' . $call['name'] . '(), defined in '
                . implode(', ', array_map([$app, 'relative'], $app->definitions[$call['name']])) . ', which it does not load';
            $outsideFiles[$file['relative']] = true;
        }
    }
}
$expect($undefined === [], 'Every bms_ function the application calls is defined', $undefined);
fwrite(STDOUT, sprintf("     %d calls to bms_ functions: %d where the calling file loads the function, %d after a function_exists() check, %d in %d files where it does not\n",
    $checked, $inside, $guarded, count($outside), count($outsideFiles)));
$expect($outside === [], 'Every call to a bms_ function is made where the calling file loads the function', $outside);

if ($failures > 0) {
    fwrite(STDERR, "Include closure test failed: {$failures} check(s).\n");
    exit(1);
}
fwrite(STDOUT, "Include closure test passed.\n");
