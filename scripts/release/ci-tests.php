<?php
/**
 * Run the database tests of CI in parts, or one of them the way CI runs it.
 *
 *   php scripts/release/ci-tests.php list --setup SETUP [--parts N] [--json] [--list FILE]
 *   php scripts/release/ci-tests.php plan --setup SETUP --part N --parts N [--github-output FILE] [--list FILE]
 *   php scripts/release/ci-tests.php run --setup SETUP (--part N --parts N | --test TEST...) [--tree TREE] [--results FOLDER] [--list FILE]
 *   php scripts/release/ci-tests.php verify --setup SETUP --name NAME RESULTS [--expect-strict] [--github-output FILE] [--list FILE]
 *   php scripts/release/ci-tests.php release-zips FOLDER
 *   php scripts/release/ci-tests.php check [--list FILE] [--workflow FILE]
 *
 * scripts/release/ci-tests.json is the one list of the tests each database
 * setup of .github/workflows/compatibility.yml runs: for each test, its
 * name, its commands, where it runs, what its part must prepare, and how
 * long it takes. A test runs in every setup unless it names some. Its
 * commands run as a workflow step's did: in bash --noprofile --norc -euo
 * pipefail, in the test tree that scripts/release/test-tree.php builds, or,
 * where the list says checkout, in this repository's checkout, with the
 * list's variables added; ${RUNNER_TEMP} in a variable is the runner's
 * temporary folder. BMS_SOURCE_CHECKOUT names the checkout, whose Git
 * objects the release tools test reads from the test tree.
 *
 * The parts. A setup's list is cut into N parts, by the time each test
 * took in that setup. Each test goes, the longest first, to the part with
 * the least time so far, the lower-numbered of two with the same; a test
 * that runs on the strict release path instead of others goes with them,
 * as one. The times counted are those off the strict path, the path of
 * every pull request: on the strict path, the part with the strict
 * upgrades takes a few minutes more. A part runs its tests in the list's
 * order.
 * The cut depends only on the list and N, so every part, and the setup's
 * check, find the same parts, and each test of the setup is in exactly one.
 *
 * list prints a setup's tests, with the part of each when --parts is given.
 *
 * plan prints the tests of one part and, for the steps that prepare it,
 * writes to GITHUB_OUTPUT (or --github-output): chrome, earlier_sources and
 * release_zips, each true or false, and artifacts, the evidence its tests
 * leave, as ,name,name,.
 *
 * run runs the tests of one part, or the tests named with --test, one at a
 * time. A test that fails does not stop the others. A test the list keeps
 * for the strict release path runs only when BMS_STRICT is 1, and one it
 * keeps off that path only when it is not; either is reported as not on
 * this path. In GitHub Actions the output of each test is a group of the
 * log, and a failed test is named in an error annotation. At the end it
 * prints every test with its result and time, and the last lines of each
 * failed test's output again. TEST is a test's name, or any part of its
 * name or of its commands, such as a script's file name, that matches one
 * test only. TREE is --tree, or BMS_TEST_TREE, which test-tree.php writes.
 * RUNNER_TEMP is a new temporary folder where it is not set. With
 * --results, it writes FOLDER/part.json: the part, the path, the package
 * tested, and each test with its result and time. Exit 0 when every test
 * that ran passed.
 *
 * verify checks the results of every part of a setup, each in a folder of
 * RESULTS, as actions/download-artifact puts them: part.json and
 * job-status, the status the part's job had at its end. It passes when
 * parts 1 to N are each there once, every part's job succeeded, every part
 * ran exactly the tests the cut gives it, so that every test of the
 * setup's list ran in exactly one part, and every test passed or was not
 * on this path. NAME, the check's name, must be the setup's name in the
 * list. With --expect-strict, which a run that rehearses the strict release
 * steps passes, every part must also have run on the strict release path.
 * It writes strict, 1 or 0, and package_sha256, the SHA-256 of the
 * package every part tested, or nothing when they differ, to GITHUB_OUTPUT.
 *
 * release-zips puts in FOLDER every release ZIP of BUILDS.json that no
 * build commit reproduces and that a GitHub release carries, as
 * scripts/release/upgrade-from.php reads them from BMS_RELEASE_ZIPS:
 * downloaded where FOLDER lacks it or holds other bytes, and checked
 * against the SHA-256 and size the ledger records.
 *
 * check checks the list: every field, names unique within each setup,
 * each test's instead of, and, for 1 to 8 parts, that every setup's parts
 * hold each of its tests once. It also checks the workflow: its parts run
 * the list's setups, in the list's order, each in parts 1 to parts, and it
 * describes each setup once for its parts and once for its check.
 *
 * Run one test locally the way CI runs it: build a test tree, set the
 * BMS_DB_* variables of a disposable database, and name the test.
 *
 *   php scripts/release/test-tree.php /tmp/bms-package /tmp/bms-test-tree
 *   php scripts/release/ci-tests.php run --setup php83-mysql --tree /tmp/bms-test-tree --test import-memory-runtime-test.php
 *
 * Exit codes: 0 done or passed, 1 failed, 2 usage.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
    }
    exit('CLI only.');
}

require __DIR__ . '/lib.php';

const BMR_CI_USAGE = "Usage:\n"
    . "  php scripts/release/ci-tests.php list --setup SETUP [--parts N] [--json] [--list FILE]\n"
    . "  php scripts/release/ci-tests.php plan --setup SETUP --part N --parts N [--github-output FILE] [--list FILE]\n"
    . "  php scripts/release/ci-tests.php run --setup SETUP (--part N --parts N | --test TEST...) [--tree TREE] [--results FOLDER] [--list FILE]\n"
    . "  php scripts/release/ci-tests.php verify --setup SETUP --name NAME RESULTS [--expect-strict] [--github-output FILE] [--list FILE]\n"
    . "  php scripts/release/ci-tests.php release-zips FOLDER\n"
    . "  php scripts/release/ci-tests.php check [--list FILE] [--workflow FILE]";
/** What a part can prepare for its tests. */
const BMR_CI_NEEDS = ['chrome', 'earlier sources', 'release ZIPs'];
/** The fields of a test, in the order the list writes them. */
const BMR_CI_FIELDS = ['name', 'seconds', 'setups', 'strict', 'instead of', 'needs', 'directory', 'env', 'artifact', 'note', 'run'];
/** How many lines of a failed test's output the end of a run shows again. */
const BMR_CI_TAIL = 300;
const BMR_CI_DOWNLOADS = 'https://github.com/jimlunsford/bonumarkstream/releases/download/';

/**
 * The list in $file, checked: its setups, key => name, and its tests.
 *
 * @return array{setups:array<string,string>,tests:list<array<string,mixed>>}
 */
function bmr_ci_load(string $file): array
{
    $data = json_decode((string)@file_get_contents($file), true);
    if (!is_array($data) || !is_array($data['setups'] ?? null) || !array_is_list($data['tests'] ?? null)) {
        bmr_fail($file . ' is not a list of tests: it needs setups, an object, and tests, an array.');
    }
    $problems = [];
    foreach ($data['setups'] as $key => $name) {
        if (!is_string($key) || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $key) !== 1 || !is_string($name) || trim($name) === '') {
            $problems[] = 'setup ' . json_encode($key) . ' needs a key of lowercase letters, digits and hyphens, and a name';
        }
    }
    foreach ($data['tests'] as $index => $test) {
        $label = 'test ' . ($index + 1) . (is_array($test) && is_string($test['name'] ?? null) ? ' (' . $test['name'] . ')' : '');
        if (!is_array($test) || array_is_list($test)) {
            $problems[] = $label . ' is not an object';
            continue;
        }
        foreach (array_diff(array_keys($test), BMR_CI_FIELDS) as $field) {
            $problems[] = $label . ' has a field the list does not know: ' . $field;
        }
        if (!is_string($test['name'] ?? null) || trim($test['name']) === '' || trim($test['name']) !== $test['name']) {
            $problems[] = $label . ' needs a name';
        }
        $testSetups = is_array($test['setups'] ?? null) ? $test['setups'] : array_keys($data['setups']);
        if (!is_array($test['seconds'] ?? null) || array_keys($test['seconds']) !== array_values($testSetups)
            || array_filter($test['seconds'], static fn($seconds): bool => !is_int($seconds) || $seconds < 1) !== []) {
            $problems[] = $label . ' needs seconds: for each setup it runs in, in the order of its setups or the list\'s, a whole number of 1 or more';
        }
        if (!array_is_list($test['run'] ?? null) || $test['run'] === [] || array_filter($test['run'], static fn($line): bool => !is_string($line)) !== []) {
            $problems[] = $label . ' needs run, a list of command lines';
        }
        if (isset($test['setups']) && (!array_is_list($test['setups']) || $test['setups'] === [] || array_diff($test['setups'], array_keys($data['setups'])) !== [])) {
            $problems[] = $label . ' names setups the list does not have';
        }
        if (array_key_exists('strict', $test) && !is_bool($test['strict'])) {
            $problems[] = $label . ': strict is true or false';
        }
        if (isset($test['instead of']) && (!array_is_list($test['instead of']) || $test['instead of'] === [] || ($test['strict'] ?? null) !== true)) {
            $problems[] = $label . ': instead of is a list of test names, on a test that runs only on the strict path';
        }
        if (isset($test['needs']) && (!array_is_list($test['needs']) || array_diff($test['needs'], BMR_CI_NEEDS) !== [])) {
            $problems[] = $label . ': needs holds only ' . implode(', ', BMR_CI_NEEDS);
        }
        if (isset($test['directory']) && $test['directory'] !== 'checkout') {
            $problems[] = $label . ': directory is checkout, or not given for the test tree';
        }
        if (isset($test['env']) && (!is_array($test['env']) || array_is_list($test['env']) && $test['env'] !== []
            || array_filter($test['env'], static fn($value, $key): bool => !is_string($value) || preg_match('/^[A-Z][A-Z0-9_]*$/D', (string)$key) !== 1, ARRAY_FILTER_USE_BOTH) !== [])) {
            $problems[] = $label . ': env maps variable names to text';
        }
        if (isset($test['artifact']) && (!is_string($test['artifact']) || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $test['artifact']) !== 1)) {
            $problems[] = $label . ': artifact is a name of lowercase letters, digits and hyphens';
        }
        if (isset($test['note']) && !is_string($test['note'])) {
            $problems[] = $label . ': note is text';
        }
    }
    if ($problems === []) {
        foreach (array_keys($data['setups']) as $setup) {
            $tests = bmr_ci_setup_tests(['setups' => $data['setups'], 'tests' => $data['tests']], $setup);
            $names = array_column($tests, 'name');
            foreach (array_unique(array_diff_assoc($names, array_unique($names))) as $twice) {
                $problems[] = $setup . ' has two tests named ' . $twice;
            }
            foreach ($tests as $test) {
                foreach ($test['instead of'] ?? [] as $other) {
                    $found = array_values(array_filter($tests, static fn(array $each): bool => $each['name'] === $other));
                    if ($found === [] || ($found[0]['strict'] ?? null) !== false) {
                        $problems[] = $setup . ': ' . $test['name'] . ' runs instead of ' . $other . ', which is not a test of the setup that runs only off the strict path';
                    }
                }
            }
        }
    }
    if ($problems !== []) {
        bmr_fail($file . ":\n  " . implode("\n  ", $problems));
    }
    return ['setups' => $data['setups'], 'tests' => $data['tests']];
}

/**
 * The tests of $setup, in the list's order.
 *
 * @return list<array<string,mixed>>
 */
function bmr_ci_setup_tests(array $list, string $setup): array
{
    return array_values(array_filter($list['tests'], static fn(array $test): bool => !isset($test['setups']) || in_array($setup, $test['setups'], true)));
}

/**
 * Cut $tests, the tests of $setup, into $parts parts.
 *
 * @return list<list<int>> for each part, the indexes of its tests in $tests, in order
 */
function bmr_ci_cut(array $tests, int $parts, string $setup): array
{
    // A strict test and the tests it runs instead of form one unit.
    $unit = array_keys($tests);
    $find = static function (int $index) use (&$unit): int {
        while ($unit[$index] !== $index) {
            $index = $unit[$index];
        }
        return $index;
    };
    $byName = array_flip(array_column($tests, 'name'));
    foreach ($tests as $index => $test) {
        foreach ($test['instead of'] ?? [] as $other) {
            if (isset($byName[$other])) {
                $a = $find($index);
                $b = $find($byName[$other]);
                $unit[max($a, $b)] = min($a, $b);
            }
        }
    }
    $units = [];
    foreach (array_keys($tests) as $index) {
        $units[$find($index)][] = $index;
    }
    // A unit counts as its time off the strict release path, the path of
    // every pull request.
    $weights = [];
    foreach ($units as $first => $members) {
        $weights[$first] = bmr_ci_seconds(array_map(static fn(int $index): array => $tests[$index], $members), $setup, false);
    }
    $order = array_keys($units);
    usort($order, static fn(int $a, int $b): int => [$weights[$b], $a] <=> [$weights[$a], $b]);
    $loads = array_fill(0, $parts, 0);
    $cut = array_fill(0, $parts, []);
    foreach ($order as $first) {
        $part = (int)array_search(min($loads), $loads, true);
        $loads[$part] += $weights[$first];
        $cut[$part] = array_merge($cut[$part], $units[$first]);
    }
    foreach ($cut as &$indexes) {
        sort($indexes);
    }
    unset($indexes);
    return $cut;
}

/** The measured time of those of $tests that run in $setup on the strict release path, or off it. */
function bmr_ci_seconds(array $tests, string $setup, bool $strict): int
{
    $seconds = 0;
    foreach ($tests as $test) {
        $seconds += bmr_ci_on_path($test, $strict) ? $test['seconds'][$setup] : 0;
    }
    return $seconds;
}

/** The measured time of $tests in $setup off the strict release path, and on it where that differs. */
function bmr_ci_times(array $tests, string $setup): string
{
    $other = bmr_ci_seconds($tests, $setup, false);
    $strict = bmr_ci_seconds($tests, $setup, true);
    return bmr_ci_time($other) . ($strict === $other ? '' : ' (' . bmr_ci_time($strict) . ' on the strict release path)');
}

/** Whether $test runs on the path BMS_STRICT names. */
function bmr_ci_on_path(array $test, bool $strict): bool
{
    return !array_key_exists('strict', $test) || $test['strict'] === $strict;
}

/** Why $test does not run on this path. */
function bmr_ci_off_path(array $test): string
{
    return $test['strict'] ? 'it runs only on the strict release path' : 'it runs only off the strict release path';
}

/** $seconds as minutes and seconds. */
function bmr_ci_time(float $seconds): string
{
    $seconds = (int)round($seconds);
    return $seconds >= 60 ? intdiv($seconds, 60) . ' min ' . ($seconds % 60) . ' s' : $seconds . ' s';
}

/** Text for a workflow command's message, or, with $property, for one of its properties. */
function bmr_ci_escape(string $text, bool $property = false): string
{
    $text = str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], $text);
    return $property ? str_replace([':', ','], ['%3A', '%2C'], $text) : $text;
}

/** Append "$name=$value" lines to the GitHub output file, if there is one. */
function bmr_ci_output(string $file, array $values): void
{
    if ($file === '') {
        return;
    }
    $lines = '';
    foreach ($values as $name => $value) {
        $lines .= $name . '=' . $value . "\n";
    }
    if (file_put_contents($file, $lines, FILE_APPEND) === false) {
        bmr_fail('Could not write ' . $file . '.');
    }
}

/** A whole number of 1 or more given as an option, or a usage failure. */
function bmr_ci_count(?string $value): int
{
    if ($value === null || preg_match('/^[1-9][0-9]*$/D', $value) !== 1) {
        bmr_fail(BMR_CI_USAGE, 2);
    }
    return (int)$value;
}

/** The last $count lines of the file at $path. */
function bmr_ci_tail(string $path, int $count): string
{
    $lines = preg_split('/\r?\n/', rtrim((string)@file_get_contents($path), "\n")) ?: [];
    return implode("\n", array_slice($lines, -$count));
}

/**
 * Run $tests one at a time; returns each with its result.
 *
 * @param list<array<string,mixed>> $tests
 * @return list<array{name:string,result:string,exit:int,seconds:float,log:string,note:string}>
 */
function bmr_ci_run(array $tests, string $title, string $tree, string $checkout, bool $strict, bool $actions, string $logs): array
{
    $runnerTemp = (string)getenv('RUNNER_TEMP');
    $results = [];
    foreach ($tests as $number => $test) {
        $name = $test['name'];
        if (!bmr_ci_on_path($test, $strict)) {
            fwrite(STDOUT, "\nNot on this path: " . $name . ': ' . bmr_ci_off_path($test) . ".\n");
            $results[] = ['name' => $name, 'result' => 'not on this path', 'exit' => 0, 'seconds' => 0.0, 'log' => '', 'note' => bmr_ci_off_path($test)];
            continue;
        }
        $environment = getenv();
        $environment['BMS_SOURCE_CHECKOUT'] = $checkout;
        foreach ($test['env'] ?? [] as $variable => $value) {
            $environment[$variable] = str_replace('${RUNNER_TEMP}', $runnerTemp, $value);
        }
        $directory = ($test['directory'] ?? '') === 'checkout' ? $checkout : $tree;
        $script = implode("\n", $test['run']) . "\n";
        $log = $logs . '/' . sprintf('%03d', $number + 1) . '.log';
        fwrite(STDOUT, ($actions ? '::group::' : "\n== ") . $name . "\n"
            . 'In ' . (($test['directory'] ?? '') === 'checkout' ? 'the repository checkout' : 'the test tree') . ', ' . $directory . "\n"
            . implode('', array_map(static fn(string $variable, string $value): string => '  ' . $variable . '=' . $value . "\n", array_keys($test['env'] ?? []),
                array_map(static fn(string $value): string => str_replace('${RUNNER_TEMP}', $runnerTemp, $value), array_values($test['env'] ?? []))))
            . '  ' . str_replace("\n", "\n  ", rtrim($script)) . "\n\n");
        $started = microtime(true);
        $handle = fopen($log, 'wb');
        $process = proc_open(['bash', '--noprofile', '--norc', '-euo', 'pipefail', '-c', $script], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $directory, $environment);
        $code = 127;
        $last = "\n";
        if (is_resource($process)) {
            while (!feof($pipes[1])) {
                $chunk = fread($pipes[1], 65536);
                if ($chunk === false) {
                    break;
                }
                if ($chunk === '') {
                    continue;
                }
                fwrite(STDOUT, $chunk);
                if ($handle !== false) {
                    fwrite($handle, $chunk);
                }
                $last = substr($chunk, -1);
            }
            fclose($pipes[1]);
            $code = proc_close($process);
        } else {
            fwrite(STDOUT, "Could not start bash.\n");
        }
        if ($handle !== false) {
            fclose($handle);
        }
        $seconds = microtime(true) - $started;
        fwrite(STDOUT, ($last === "\n" ? '' : "\n") . ($actions ? "::endgroup::\n" : ''));
        if ($code === 0) {
            fwrite(STDOUT, 'Passed: ' . $name . ', in ' . bmr_ci_time($seconds) . ".\n");
        } else {
            $message = $name . ' failed, with exit code ' . $code . ', after ' . bmr_ci_time($seconds) . '. Its output is in its group above, and its last lines at the end of this step.';
            fwrite(STDOUT, $actions ? '::error title=' . bmr_ci_escape($title, true) . '::' . bmr_ci_escape($message) . "\n" : 'FAILED: ' . $message . "\n");
        }
        $results[] = ['name' => $name, 'result' => $code === 0 ? 'passed' : 'failed', 'exit' => $code, 'seconds' => round($seconds, 1), 'log' => $log, 'note' => ''];
    }
    return $results;
}

/** Print the results of a run, and write them to the step summary. */
function bmr_ci_report(array $results, string $title): void
{
    $counts = array_count_values(array_column($results, 'result'));
    $time = array_sum(array_column($results, 'seconds'));
    $summary = $title . ': ' . count($results) . ' tests, ' . ($counts['passed'] ?? 0) . ' passed, ' . ($counts['failed'] ?? 0) . ' failed'
        . (isset($counts['not on this path']) ? ', ' . $counts['not on this path'] . ' not on this path' : '') . ', in ' . bmr_ci_time($time) . '.';
    $text = "\n" . $summary . "\n";
    foreach ($results as $result) {
        $text .= sprintf("  %-16s %10s  %s\n", match ($result['result']) {
            'passed' => 'passed',
            'failed' => 'FAILED',
            default => 'not on this path',
        }, $result['result'] === 'not on this path' ? '' : bmr_ci_time($result['seconds']), $result['name']);
    }
    foreach ($results as $result) {
        if ($result['result'] === 'failed') {
            $text .= "\n== " . $result['name'] . ' failed, with exit code ' . $result['exit'] . '. The last ' . BMR_CI_TAIL . " lines of its output, at most:\n"
                . bmr_ci_tail($result['log'], BMR_CI_TAIL) . "\n";
        }
    }
    fwrite(STDOUT, $text);
    $stepSummary = (string)getenv('GITHUB_STEP_SUMMARY');
    if ($stepSummary !== '') {
        $markdown = '### ' . $title . "\n\n" . $summary . "\n\n| Result | Time | Test |\n|---|---|---|\n";
        $rows = $results;
        usort($rows, static fn(array $a, array $b): int => ($a['result'] === 'failed' ? 0 : 1) <=> ($b['result'] === 'failed' ? 0 : 1));
        foreach ($rows as $result) {
            $markdown .= '| ' . ($result['result'] === 'failed' ? '**failed**' : $result['result']) . ' | '
                . ($result['result'] === 'not on this path' ? '' : bmr_ci_time($result['seconds'])) . ' | ' . str_replace('|', '\\|', $result['name']) . " |\n";
        }
        @file_put_contents($stepSummary, $markdown . "\n", FILE_APPEND);
    }
}

/**
 * The tests $selectors name among $tests: each a test's name, or a part of
 * its name or its commands that matches one test only.
 *
 * @param list<array<string,mixed>> $tests
 * @param list<string> $selectors
 * @return list<int>
 */
function bmr_ci_select(array $tests, array $selectors, string $setup): array
{
    $chosen = [];
    foreach ($selectors as $selector) {
        $needle = strtolower($selector);
        $exact = array_keys(array_filter($tests, static fn(array $test): bool => strtolower($test['name']) === $needle));
        $matches = $exact !== [] ? $exact : array_keys(array_filter($tests, static fn(array $test): bool => str_contains(strtolower($test['name']), $needle)
            || str_contains(strtolower(implode("\n", $test['run'])), $needle)));
        if ($matches === []) {
            bmr_fail('No test of ' . $setup . ' matches ' . $selector . '. php scripts/release/ci-tests.php list --setup ' . $setup . ' lists them.', 2);
        }
        if (count($matches) > 1) {
            bmr_fail($selector . ' matches ' . count($matches) . " tests of " . $setup . "; name one:\n  " . implode("\n  ", array_map(static fn(int $index): string => $tests[$index]['name'], $matches)), 2);
        }
        $chosen[] = $matches[0];
    }
    $chosen = array_values(array_unique($chosen));
    sort($chosen);
    return $chosen;
}

/** The SHA-256 and name of the package BMS_PACKAGE_ZIP names, if any. */
function bmr_ci_package(): array
{
    $zip = (string)getenv('BMS_PACKAGE_ZIP');
    return is_file($zip) ? ['name' => (string)getenv('BMS_PACKAGE_NAME'), 'sha256' => (string)hash_file('sha256', $zip)] : ['name' => '', 'sha256' => ''];
}

// ------------------------------------------------------------------- Main

$arguments = array_slice($argv, 1);
$command = (string)array_shift($arguments);
$options = ['setup' => '', 'name' => '', 'part' => null, 'parts' => null, 'tree' => '', 'results' => '', 'github-output' => (string)getenv('GITHUB_OUTPUT'),
    'list' => bmr_root() . '/scripts/release/ci-tests.json', 'workflow' => bmr_root() . '/.github/workflows/compatibility.yml'];
$tests = [];
$json = false;
$expectStrict = false;
$positional = [];
while ($arguments !== []) {
    $argument = (string)array_shift($arguments);
    if ($argument === '--json') {
        $json = true;
    } elseif ($argument === '--expect-strict') {
        $expectStrict = true;
    } elseif ($argument === '--test' && $arguments !== []) {
        $tests[] = (string)array_shift($arguments);
    } elseif (str_starts_with($argument, '--') && array_key_exists(substr($argument, 2), $options) && $arguments !== []) {
        $options[substr($argument, 2)] = (string)array_shift($arguments);
    } elseif ($argument !== '' && !str_starts_with($argument, '-')) {
        $positional[] = $argument;
    } else {
        bmr_fail(BMR_CI_USAGE, 2);
    }
}

if ($command === 'release-zips') {
    if (count($positional) !== 1) {
        bmr_fail(BMR_CI_USAGE, 2);
    }
    $folder = rtrim($positional[0], '/');
    if (!is_dir($folder) && !mkdir($folder, 0755, true)) {
        bmr_fail('Could not create ' . $folder . '.');
    }
    foreach (bmr_ledger_builds(bmr_root() . '/' . BMR_LEDGER) as $entry) {
        $release = '';
        foreach ((array)($entry['delivered_to'] ?? []) as $place) {
            if (preg_match('/^GitHub release (v[0-9A-Za-z.-]+)$/', (string)$place, $match) === 1) {
                $release = $match[1];
                break;
            }
        }
        if ((string)($entry['build_commit'] ?? '') !== '' || $release === '') {
            continue;
        }
        $name = (string)$entry['zip'];
        $zip = $folder . '/' . $name;
        $matches = static fn(string $path): bool => is_file($path) && filesize($path) === (int)$entry['size'] && hash_equals((string)$entry['sha256'], (string)hash_file('sha256', $path));
        if ($matches($zip)) {
            fwrite(STDOUT, 'Kept:       ' . $name . ', the bytes BUILDS.json records' . "\n");
            continue;
        }
        $download = $zip . '.download';
        $url = BMR_CI_DOWNLOADS . rawurlencode($release) . '/' . rawurlencode($name);
        [$code, , $stderr] = bmr_run(['curl', '--fail', '--silent', '--show-error', '--location', '--retry', '3', '--output', $download, $url]);
        if ($code !== 0 || !$matches($download)) {
            @unlink($download);
            bmr_fail('Could not download ' . $name . ' from GitHub release ' . $release . ' with the bytes BUILDS.json records' . ($code !== 0 ? ': ' . trim($stderr) : '') . '.');
        }
        rename($download, $zip);
        fwrite(STDOUT, 'Downloaded: ' . $name . ' from GitHub release ' . $release . ', the bytes BUILDS.json records' . "\n");
    }
    exit(0);
}

if (!in_array($command, ['list', 'plan', 'run', 'verify', 'check'], true)) {
    bmr_fail(BMR_CI_USAGE, 2);
}
$list = bmr_ci_load($options['list']);

if ($command === 'check') {
    $problems = [];
    foreach (array_keys($list['setups']) as $setup) {
        $count = count(bmr_ci_setup_tests($list, $setup));
        foreach (range(1, 8) as $parts) {
            $all = array_merge(...bmr_ci_cut(bmr_ci_setup_tests($list, $setup), $parts, $setup));
            sort($all);
            if ($all !== range(0, $count - 1)) {
                $problems[] = $setup . ' in ' . $parts . ' parts does not hold each of its ' . $count . ' tests once';
            }
        }
    }
    if (is_file($options['workflow'])) {
        // The matrix of the parts: setup: [...], part: [1, ..., N], parts: [N];
        // and each setup described once for its parts and once for its check.
        $workflow = (string)file_get_contents($options['workflow']);
        $keys = array_keys($list['setups']);
        $values = static fn(string $field): array => preg_match('/^ +' . $field . ': \[([^\]]*)\] *$/m', $workflow, $match) === 1
            ? array_map('trim', explode(',', $match[1])) : [];
        if ($values('setup') !== $keys) {
            $problems[] = 'the parts of the workflow run the setups [' . implode(', ', $values('setup')) . '], and the list has [' . implode(', ', $keys) . ']';
        }
        $count = count($values('parts')) === 1 && preg_match('/^[1-9][0-9]*$/D', $values('parts')[0]) === 1 ? (int)$values('parts')[0] : 0;
        if ($count === 0 || $values('part') !== array_map('strval', range(1, $count))) {
            $problems[] = 'the workflow does not number the parts 1 to parts: part [' . implode(', ', $values('part')) . '], parts [' . implode(', ', $values('parts')) . ']';
        }
        preg_match_all('/^ +- setup: (\S+) *$/m', $workflow, $described);
        foreach ($keys as $key) {
            if (count(array_keys($described[1], $key, true)) !== 2) {
                $problems[] = 'the workflow does not describe the setup ' . $key . ' once for its parts and once for its check';
            }
        }
        foreach (array_unique(array_diff($described[1], $keys)) as $other) {
            $problems[] = 'the workflow describes a setup the list does not have: ' . $other;
        }
    }
    if ($problems !== []) {
        bmr_fail("The list of CI tests does not check out:\n  " . implode("\n  ", $problems));
    }
    fwrite(STDOUT, 'The list holds ' . count($list['tests']) . ' tests for ' . count($list['setups']) . ' setups; every setup\'s parts hold each of its tests once, for 1 to 8 parts'
        . (is_file($options['workflow']) ? ', and the workflow runs the list\'s setups' : '') . ".\n");
    exit(0);
}

$setup = $options['setup'];
if (!isset($list['setups'][$setup])) {
    bmr_fail(($setup === '' ? 'Name a setup with --setup' : 'No setup ' . $setup . ' in ' . $options['list']) . '. The setups: ' . implode(', ', array_keys($list['setups'])) . '.', 2);
}
$setupName = $list['setups'][$setup];
$setupTests = bmr_ci_setup_tests($list, $setup);

if ($command === 'list') {
    $parts = $options['parts'] === null ? 0 : bmr_ci_count($options['parts']);
    $partOf = [];
    foreach ($parts === 0 ? [] : bmr_ci_cut($setupTests, $parts, $setup) as $part => $indexes) {
        foreach ($indexes as $index) {
            $partOf[$index] = $part + 1;
        }
    }
    if ($json) {
        $out = [];
        foreach ($setupTests as $index => $test) {
            $out[] = ($parts === 0 ? [] : ['part' => $partOf[$index]]) + ['seconds' => $test['seconds'][$setup]] + $test;
        }
        fwrite(STDOUT, json_encode(['setup' => $setup, 'name' => $setupName, 'tests' => $out], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        exit(0);
    }
    fwrite(STDOUT, $setupName . ' (' . $setup . '): ' . count($setupTests) . ' tests, ' . bmr_ci_times($setupTests, $setup) . ' measured' . ($parts === 0 ? '' : ', in ' . $parts . ' parts') . "\n");
    foreach ($setupTests as $index => $test) {
        fwrite(STDOUT, sprintf('  %s%8s  %s%s', $parts === 0 ? '' : 'part ' . $partOf[$index] . '  ', bmr_ci_time($test['seconds'][$setup]), $test['name'],
            array_key_exists('strict', $test) ? ' (' . ($test['strict'] ? 'strict path only' : 'not on the strict path') . ')' : '') . "\n");
    }
    exit(0);
}

if ($command === 'verify') {
    if (count($positional) !== 1 || $options['name'] === '') {
        bmr_fail(BMR_CI_USAGE, 2);
    }
    $problems = [];
    if ($options['name'] !== $setupName) {
        $problems[] = 'This check is named ' . $options['name'] . ', and the list names the setup ' . $setup . ' ' . $setupName . '.';
    }
    $records = [];
    foreach (glob(rtrim($positional[0], '/') . '/*', GLOB_ONLYDIR) ?: [] as $folder) {
        $status = trim((string)@file_get_contents($folder . '/job-status'));
        $record = json_decode((string)@file_get_contents($folder . '/part.json'), true);
        $label = basename($folder);
        if (!is_array($record)) {
            $problems[] = $label . ': its tests did not run, or left no results; its job ' . ($status === '' ? 'left no status' : 'ended with ' . $status) . '.';
            continue;
        }
        $records[] = $record + ['folder' => $label, 'status' => $status];
    }
    if ($records === [] && $problems === []) {
        $problems[] = 'No part of ' . $setupName . ' left results in ' . $positional[0] . '.';
    }
    $parts = array_values(array_unique(array_map(static fn(array $record): int => (int)($record['parts'] ?? 0), $records)));
    $partCount = count($parts) === 1 ? $parts[0] : 0;
    if ($records !== [] && $partCount < 1) {
        $problems[] = 'The parts do not agree on how many parts ' . $setupName . ' has: ' . implode(', ', $parts) . '.';
    }
    $seen = [];
    $ran = [];
    $strictValues = [];
    $notStrict = [];
    $packages = [];
    $lines = [];
    foreach ($records as $record) {
        $part = (int)($record['part'] ?? 0);
        $label = 'Part ' . $part . ' of ' . (int)($record['parts'] ?? 0);
        if (($record['setup'] ?? '') !== $setup) {
            $problems[] = $record['folder'] . ' holds the results of ' . json_encode($record['setup'] ?? null) . ', not ' . $setup . '.';
            continue;
        }
        if (isset($seen[$part])) {
            $problems[] = $label . ' left results twice.';
            continue;
        }
        $seen[$part] = true;
        if ($record['status'] !== 'success') {
            $problems[] = $label . '\'s job ' . ($record['status'] === '' ? 'left no status' : 'ended with ' . $record['status']) . '.';
        }
        $strictValues[] = (bool)($record['strict'] ?? false);
        if (empty($record['strict'])) {
            $notStrict[] = $label;
        }
        $packages[] = (string)($record['package']['sha256'] ?? '');
        $names = [];
        $time = 0.0;
        foreach ((array)($record['tests'] ?? []) as $result) {
            $name = (string)($result['name'] ?? '');
            $names[] = $name;
            $ran[$name][] = $part;
            $time += (float)($result['seconds'] ?? 0);
            if (!in_array($result['result'] ?? '', ['passed', 'not on this path'], true)) {
                $problems[] = $label . ': ' . $name . ' ' . (($result['result'] ?? '') === 'failed' ? 'failed' : 'has no result') . '.';
            }
        }
        if ($partCount > 0 && $part >= 1 && $part <= $partCount) {
            $expected = array_map(static fn(int $index): string => $setupTests[$index]['name'], bmr_ci_cut($setupTests, $partCount, $setup)[$part - 1]);
            if ($names !== $expected) {
                $problems[] = $label . ' ran other tests than the cut gives it: ' . implode('; ', array_merge(
                    array_map(static fn(string $name): string => 'not ' . $name, array_diff($expected, $names)),
                    array_map(static fn(string $name): string => 'also ' . $name, array_diff($names, $expected))
                )) . '.';
            }
        } else {
            $problems[] = $record['folder'] . ' calls itself part ' . $part . ' of ' . (int)($record['parts'] ?? 0) . '.';
        }
        $lines[] = sprintf('  %-12s %3d tests  %13s  job %s', $label, count($names), bmr_ci_time($time), $record['status'] === '' ? '(no status)' : $record['status']);
    }
    foreach (range(1, max(1, $partCount)) as $part) {
        if ($partCount > 0 && !isset($seen[$part])) {
            $problems[] = 'Part ' . $part . ' of ' . $partCount . ' left no results.';
        }
    }
    foreach ($setupTests as $test) {
        $count = count($ran[$test['name']] ?? []);
        if ($count === 0) {
            $problems[] = $test['name'] . ' ran in no part.';
        } elseif ($count > 1) {
            $problems[] = $test['name'] . ' ran in ' . $count . ' parts: ' . implode(', ', $ran[$test['name']]) . '.';
        }
    }
    foreach (array_diff(array_keys($ran), array_column($setupTests, 'name')) as $name) {
        $problems[] = $name . ' ran, and is not a test of ' . $setupName . ' in the list.';
    }
    if (count(array_unique($strictValues)) > 1) {
        $problems[] = 'The parts do not agree on whether this is the strict release path.';
    }
    if ($expectStrict && $notStrict !== []) {
        $last = array_pop($notStrict);
        $problems[] = 'This run rehearses the strict release steps, and ' . ($notStrict === [] ? $last : implode(', ', $notStrict) . ' and ' . $last)
            . ' did not decide strict: ' . ($notStrict === [] ? 'its' : 'their') . ' tests ran off the strict release path.';
    }
    $strict = ($strictValues[0] ?? false) ? '1' : '0';
    $package = count(array_unique($packages)) === 1 ? $packages[0] : '';
    fwrite(STDOUT, $setupName . ': ' . count($records) . ' parts left results, for ' . count($setupTests) . ' tests' . ($strict === '1' ? ', on the strict release path' : '') . ".\n"
        . implode("\n", $lines) . "\n"
        . ($package !== '' ? 'Every part tested the package with SHA-256 ' . $package . ".\n" : ($packages === [] ? '' : 'The parts tested packages with different SHA-256s, as a rehearsal makes each its own commit: ' . implode(', ', array_unique($packages)) . ".\n")));
    bmr_ci_output($options['github-output'], ['strict' => $strict, 'package_sha256' => $package]);
    if ($problems !== []) {
        bmr_fail("Failed:\n  " . implode("\n  ", $problems));
    }
    fwrite(STDOUT, 'Passed: every part passed, and each of the ' . count($setupTests) . ' tests of ' . $setupName . ' ran in exactly one part.' . "\n");
    exit(0);
}

// plan and run
$selected = [];
$part = 0;
$partCount = 0;
if ($command === 'run' && $tests !== []) {
    if ($options['part'] !== null || $options['parts'] !== null) {
        bmr_fail(BMR_CI_USAGE, 2);
    }
    $selected = bmr_ci_select($setupTests, $tests, $setup);
    $title = $setupName . ', ' . (count($selected) === 1 ? 'one test' : count($selected) . ' tests');
} else {
    $part = bmr_ci_count($options['part']);
    $partCount = bmr_ci_count($options['parts']);
    if ($part > $partCount) {
        bmr_fail('Part ' . $part . ' of ' . $partCount . ' does not exist.', 2);
    }
    $selected = bmr_ci_cut($setupTests, $partCount, $setup)[$part - 1];
    $title = $setupName . ', part ' . $part . ' of ' . $partCount;
}
$partTests = array_map(static fn(int $index): array => $setupTests[$index], $selected);

if ($command === 'plan') {
    $needs = array_merge(...array_map(static fn(array $test): array => $test['needs'] ?? [], $partTests ?: [[]]));
    $artifacts = array_values(array_filter(array_map(static fn(array $test): string => (string)($test['artifact'] ?? ''), $partTests)));
    fwrite(STDOUT, $title . ': ' . count($partTests) . ' of the ' . count($setupTests) . ' tests, ' . bmr_ci_times($partTests, $setup) . ' measured;'
        . ' the setup, ' . bmr_ci_times($setupTests, $setup) . "\n");
    foreach ($partTests as $test) {
        fwrite(STDOUT, sprintf("  %8s  %s\n", bmr_ci_time($test['seconds'][$setup]), $test['name']));
    }
    fwrite(STDOUT, 'Prepares: ' . (array_unique($needs) === [] ? 'nothing more' : implode(', ', array_unique($needs))) . "\n");
    bmr_ci_output($options['github-output'], [
        'chrome' => in_array('chrome', $needs, true) ? 'true' : 'false',
        'earlier_sources' => in_array('earlier sources', $needs, true) ? 'true' : 'false',
        'release_zips' => in_array('release ZIPs', $needs, true) ? 'true' : 'false',
        'artifacts' => ',' . implode(',', $artifacts) . ($artifacts === [] ? '' : ','),
    ]);
    exit(0);
}

// run
$tree = $options['tree'] !== '' ? $options['tree'] : (string)getenv('BMS_TEST_TREE');
if ($tree === '' || !is_dir($tree)) {
    bmr_fail('Name the test tree with --tree, or set BMS_TEST_TREE: a folder that php scripts/release/test-tree.php built, or a checkout.', 2);
}
$tree = (string)realpath($tree);
if ((string)getenv('RUNNER_TEMP') === '' || !is_dir((string)getenv('RUNNER_TEMP'))) {
    putenv('RUNNER_TEMP=' . bmr_temp_dir('runner-temp'));
}
$logs = (string)getenv('RUNNER_TEMP') . '/bms-ci-logs-' . bin2hex(random_bytes(4));
if (!mkdir($logs, 0700, true)) {
    bmr_fail('Could not create ' . $logs . '.');
}
$strict = getenv('BMS_STRICT') === '1';
$actions = getenv('GITHUB_ACTIONS') === 'true';
fwrite(STDOUT, $title . ': ' . count($partTests) . ' tests, one at a time' . ($strict ? ', on the strict release path' : '') . ".\n");
$results = bmr_ci_run($partTests, $title, $tree, bmr_root(), $strict, $actions, $logs);
bmr_ci_report($results, $title);
if ($options['results'] !== '') {
    if (!is_dir($options['results']) && !mkdir($options['results'], 0755, true)) {
        bmr_fail('Could not create ' . $options['results'] . '.');
    }
    $record = ['setup' => $setup, 'name' => $setupName, 'part' => $part, 'parts' => $partCount, 'strict' => $strict, 'php' => PHP_VERSION,
        'package' => bmr_ci_package(), 'tests' => array_map(static fn(array $result): array => array_diff_key($result, ['log' => true]), $results)];
    if (file_put_contents($options['results'] . '/part.json', json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n") === false) {
        bmr_fail('Could not write ' . $options['results'] . '/part.json.');
    }
}
exit(in_array('failed', array_column($results, 'result'), true) ? 1 : 0);
