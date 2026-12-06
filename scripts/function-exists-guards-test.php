<?php
/**
 * function_exists() checks, static check (Work 60). No database or server is
 * used.
 *
 * Every function_exists('bms_...') check can be false: when it runs, the
 * function it asks about may not be defined yet. A check can never be false
 * when its own file defines the function outside any condition, or when a
 * file always loaded where the check runs does: such a check only puts a
 * call behind a test that always passes, often with a fallback that never
 * runs. Before Work 60, 389 of the 484 checks could never be false: 14
 * asked about a function their own file defines, 375 about one a file always
 * loaded there defines.
 *
 * What is always loaded at a point is PsaApplication::certainContext() in
 * scripts/fixtures/php-static-analysis.php: the require lines and loader
 * calls that always run before it. A check is kept when:
 *
 * - its function is defined inside a condition;
 * - the file that defines it is loaded on some paths to the check but not on
 *   all of them, for example by a require inside an if. upgrader.php loads
 *   database.php only when no database.php is loaded yet:
 *   scripts/deploy-update.php loads the site's own database.php, which can be
 *   an earlier version's;
 * - no file loaded where the check runs defines its function: whether it is
 *   defined depends on what the request loaded before.
 *
 * BMS_FUNCTION_EXISTS_GUARDS_TEST_SOURCE optionally selects the application
 * tree to test, for example a checkout of an earlier commit. With --list, the
 * checks that are kept are listed with the reason.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

error_reporting(E_ALL);
require __DIR__ . '/fixtures/php-static-analysis.php';

$root = rtrim((string)getenv('BMS_FUNCTION_EXISTS_GUARDS_TEST_SOURCE') ?: dirname(__DIR__), '/');
$list = in_array('--list', array_slice($argv, 1), true);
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

$total = 0;
$never = [];
$kept = [
    'its function is defined inside a condition' => [],
    'the file that defines its function is loaded on some paths to it, not all' => [],
    'no file loaded where it runs defines its function' => [],
    'nothing defines its function' => [],
];
foreach ($app->files as $path => $file) {
    foreach ($file['guards'] as $guard) {
        $total++;
        $name = $guard['name'];
        $scope = $file['scopes'][$guard['scope']];
        $where = $file['relative'] . ':' . $guard['line'] . ' ' . ($guard['negated'] ? '!' : '') . "function_exists('" . $name . "')"
            . ($scope['kind'] === 'file' ? '' : ' in ' . ($scope['name'] !== '' ? $scope['name'] . '()' : 'a ' . $scope['kind']));
        $definers = $app->definitions[$name] ?? [];
        if ($definers === []) {
            $kept['nothing defines its function'][] = $where;
            continue;
        }
        $conditional = false;
        foreach ($definers as $definer) {
            $conditional = $conditional || $app->files[$definer]['functions'][$name]['conditional'];
        }
        if ($conditional) {
            $kept['its function is defined inside a condition'][] = $where;
            continue;
        }
        if (isset($file['functions'][$name])) {
            $never[] = $where . ': this file defines it';
            continue;
        }
        if ($app->definedIn($name, $app->certainContext($path, $guard['pos'], $guard['scope']))) {
            $never[] = $where . ': ' . implode(', ', array_map([$app, 'relative'], $definers)) . ' is always loaded there';
            continue;
        }
        $key = $app->definedIn($name, $app->context($path, $guard['pos'], $guard['scope']))
            ? 'the file that defines its function is loaded on some paths to it, not all'
            : 'no file loaded where it runs defines its function';
        $kept[$key][] = $where . ' [' . implode(', ', array_map([$app, 'relative'], $definers)) . ']';
    }
}

$keptCount = array_sum(array_map('count', $kept));
fwrite(STDOUT, sprintf("     %d function_exists() checks: %d can never be false, %d kept (%s)\n", $total, count($never), $keptCount,
    implode(', ', array_map(static fn(string $reason, array $checks): string => count($checks) . ' ' . $reason, array_keys($kept), $kept))));
if ($list) {
    foreach ($kept as $reason => $checks) {
        if ($checks !== []) {
            fwrite(STDOUT, "     Kept: {$reason}\n");
            foreach ($checks as $check) {
                fwrite(STDOUT, '       ' . $check . "\n");
            }
        }
    }
}
$expect($never === [], 'Every function_exists() check can be false', $never);

if ($failures > 0) {
    fwrite(STDERR, "function_exists() checks test failed: {$failures} check(s).\n");
    exit(1);
}
fwrite(STDOUT, "function_exists() checks test passed.\n");
