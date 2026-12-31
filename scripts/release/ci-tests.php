<?php
/**
 * Run the database tests of CI in parts, or one of them the way CI runs it.
 *
 *   php scripts/release/ci-tests.php list --setup SETUP [--run RUN] [--parts N] [--json] [--list FILE]
 *   php scripts/release/ci-tests.php plan --setup SETUP [--run RUN] --part N --parts N [--github-output FILE] [--list FILE]
 *   php scripts/release/ci-tests.php run --setup SETUP [--run RUN] (--part N --parts N | --test TEST...) [--tree TREE] [--results FOLDER] [--list FILE]
 *   php scripts/release/ci-tests.php verify --setup SETUP [--run RUN] --name NAME RESULTS [--expect-strict] [--github-output FILE] [--list FILE]
 *   php scripts/release/ci-tests.php release-zips FOLDER
 *   php scripts/release/ci-tests.php check [--list FILE] [--workflow FILE]
 *
 * scripts/release/ci-tests.json is the one list of the tests each database
 * setup of .github/workflows/compatibility.yml runs: for each test, its
 * name, its commands, where it runs, what its part must prepare, and how
 * long it takes. A test runs in every setup unless it names some. The list
 * also says what the workflow gives each setup's jobs.
 *
 * RUN is the word that names what the CI run holds, as scripts/release/
 * path-filter.php decides it: all, unless it is given, or a pull request's,
 * such as pull-request+pages (scripts/release/ci-runs.php). A pull request
 * runs three of the setups, and leaves out a test that is only for files it
 * doesn't change. Each command names the tests that are left out.
 *
 * A test's commands run as a workflow step's did: in bash --noprofile --norc -euo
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
 * The cut depends only on the list, RUN and N, so every part, and the setup's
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
 * --results, it writes FOLDER/part.json: RUN, the part, the path, the
 * package tested, and each test with its result and time. Exit 0 when every
 * test that ran passed.
 *
 * verify checks the results of every part of a setup, each in a folder of
 * RESULTS, as actions/download-artifact puts them: part.json and
 * job-status, the status the part's job had at its end. It passes when
 * parts 1 to N are each there once, N being how many the list gives the
 * setup in RUN, every part's job succeeded, every part was given the same
 * RUN and ran exactly the tests the cut gives it, so that every test of the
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
 * check checks the list: every field, names unique within each setup, each
 * test's instead of, that each pattern of a group of files names a file that
 * is there, that a pull request which changes files of every group runs each
 * test in one of its setups or more, and, for every RUN and 1 to 8 parts,
 * that every setup's parts hold each of its tests once. It also checks the
 * workflow: its parts and its setups' checks are the ones the path filter
 * gives it, and every step that cuts or checks a part is given RUN.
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

require __DIR__ . '/ci-runs.php';

const BMR_CI_USAGE = "Usage:\n"
    . "  php scripts/release/ci-tests.php list --setup SETUP [--run RUN] [--parts N] [--json] [--list FILE]\n"
    . "  php scripts/release/ci-tests.php plan --setup SETUP [--run RUN] --part N --parts N [--github-output FILE] [--list FILE]\n"
    . "  php scripts/release/ci-tests.php run --setup SETUP [--run RUN] (--part N --parts N | --test TEST...) [--tree TREE] [--results FOLDER] [--list FILE]\n"
    . "  php scripts/release/ci-tests.php verify --setup SETUP [--run RUN] --name NAME RESULTS [--expect-strict] [--github-output FILE] [--list FILE]\n"
    . "  php scripts/release/ci-tests.php release-zips FOLDER\n"
    . "  php scripts/release/ci-tests.php check [--list FILE] [--workflow FILE]";
/** How many lines of a failed test's output the end of a run shows again. */
const BMR_CI_TAIL = 300;
const BMR_CI_DOWNLOADS = 'https://github.com/jimlunsford/bonumarkstream/releases/download/';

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

/**
 * What a run leaves out of a setup, for the tool's output: each test and the
 * files it is for, or '' when nothing is.
 */
function bmr_ci_left_out_text(array $list, string $setup, string $run): string
{
    $text = '';
    foreach (bmr_ci_left_out($list, $setup, $run) as $name => $what) {
        $text .= 'Left out of this run: ' . $name . '. The change touches none of the files it is for: ' . $what . ".\n";
    }
    return $text;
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
$options = ['setup' => '', 'run' => 'all', 'name' => '', 'part' => null, 'parts' => null, 'tree' => '', 'results' => '', 'github-output' => (string)getenv('GITHUB_OUTPUT'),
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
    $runs = bmr_ci_all_runs($list);
    foreach ($runs as $run) {
        foreach (array_keys(bmr_ci_setups($list, $run)) as $setup) {
            $setupTests = bmr_ci_setup_tests($list, $setup, $run);
            foreach (range(1, 8) as $parts) {
                $all = array_merge(...bmr_ci_cut($setupTests, $parts, $setup));
                sort($all);
                if ($all !== array_keys($setupTests)) {
                    $problems[] = $setup . ' in ' . $parts . ' parts does not hold each of its ' . count($setupTests) . ' tests once, in the run ' . $run;
                }
            }
        }
    }
    // A pull request that changes files of every group leaves out no test.
    $whole = bmr_ci_pull_request_run(array_keys($list['files']));
    $ran = array_merge(...array_map(static fn(string $setup): array => array_column(bmr_ci_setup_tests($list, $setup, $whole), 'name'), array_keys(bmr_ci_setups($list, $whole))), ...[[]]);
    foreach (bmr_ci_setups($list, $whole) === [] ? [] : array_diff(array_column($list['tests'], 'name'), $ran) as $name) {
        $problems[] = 'no setup of a pull request runs ' . $name . ', whatever the pull request changes';
    }
    foreach ($list['files'] as $key => $group) {
        foreach ($group['paths'] as $pattern) {
            $folder = str_ends_with($pattern, '/');
            $found = array_filter(glob(bmr_root() . '/' . $pattern . ($folder ? '*' : '')) ?: [], static fn(string $there): bool => ($folder || is_file($there)) && bmr_ci_path_matches($pattern, substr((string)realpath($there), strlen(bmr_root()) + 1)));
            if ($found === []) {
                $problems[] = 'files ' . $key . ' names ' . $pattern . ', and no path that a change could name matches it. A folder is named from the top one, with a slash at its end';
            }
        }
    }
    // A pull request that changes such a test runs it.
    foreach ($list['tests'] as $test) {
        preg_match_all('~(?<![\w/.-])scripts/[\w/.-]+\.(?:php|c?js|sh)\b~', isset($test['when']) ? implode("\n", $test['run']) : '', $scripts);
        foreach (array_unique($scripts[0]) as $script) {
            if (!in_array($test['when'], bmr_ci_groups_of($list, [$script]), true)) {
                $problems[] = $test['name'] . ' runs ' . $script . ', and files ' . $test['when'] . ', which it is for, does not name that';
            }
        }
    }
    if (is_file($options['workflow'])) {
        // The path filter gives the workflow its parts and its checks, and
        // the word that names the run, which every step needs that cuts a
        // setup's list or checks its parts.
        $workflow = (string)file_get_contents($options['workflow']);
        foreach (['parts', 'setups'] as $output) {
            $count = preg_match_all('/^ +matrix: \$\{\{ fromJSON\(needs\.path-filter\.outputs\.' . $output . '\) \}\} *$/m', $workflow);
            if ($count !== 1) {
                $problems[] = 'the workflow has ' . $count . ' jobs whose matrix is the ' . $output . ' the path filter gives, not one';
            }
        }
        preg_match_all("/ --test '([^']+)'/", $workflow, $named);
        if (array_diff($named[1], array_column($list['tests'], 'name')) !== [] || array_diff(BMR_CI_JIT_TESTS, $named[1]) !== []) {
            $problems[] = 'the workflow\'s JIT jobs have to run ' . implode(' and ', BMR_CI_JIT_TESTS) . ', by the names the list gives them, and it names ' . (implode(' and ', $named[1]) ?: 'none');
        }
        foreach (['plan', 'run', 'verify'] as $each) {
            preg_match_all('/^ +run: php scripts\/release\/ci-tests\.php ' . $each . ' [^\n]*/m', $workflow, $steps);
            // A step that names its tests one by one cuts nothing.
            $cuts = array_filter($steps[0], static fn(string $step): bool => !str_contains($step, ' --test '));
            if (count($cuts) !== 1 || !str_contains((string)reset($cuts), ' --run "$BMS_CI_RUN"')) {
                $problems[] = 'the workflow does not run ci-tests.php ' . $each . ' once, with --run "$BMS_CI_RUN"';
            }
        }
    }
    if ($problems !== []) {
        bmr_fail("The list of CI tests does not check out:\n  " . implode("\n  ", $problems));
    }
    fwrite(STDOUT, 'The list holds ' . count($list['tests']) . ' tests for ' . count($list['setups']) . ' setups; in each of the ' . count($runs) . ' kinds of run every setup\'s parts hold each of its tests once, for 1 to 8 parts'
        . (is_file($options['workflow']) ? ', and the workflow runs the setups and parts the path filter gives it' : '') . ".\n");
    exit(0);
}

$setup = $options['setup'];
if (!isset($list['setups'][$setup])) {
    bmr_fail(($setup === '' ? 'Name a setup with --setup' : 'No setup ' . $setup . ' in ' . $options['list']) . '. The setups: ' . implode(', ', array_keys($list['setups'])) . '.', 2);
}
$run = $options['run'];
if (!isset(bmr_ci_setups($list, $run)[$setup])) {
    // The word is checked first, so a wrong one is named as such.
    bmr_ci_run_groups($list, $run);
    bmr_fail('The run ' . $run . ' does not have the setup ' . $setup . '. Its setups: ' . (implode(', ', array_keys(bmr_ci_setups($list, $run))) ?: 'none') . '.', 2);
}
$setupName = bmr_ci_setup_name($list, $setup);
$setupTests = bmr_ci_setup_tests($list, $setup, $run);
$leftOut = bmr_ci_left_out_text($list, $setup, $run);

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
        fwrite(STDOUT, json_encode(['setup' => $setup, 'name' => $setupName, 'run' => $run, 'tests' => $out], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        exit(0);
    }
    fwrite(STDOUT, $setupName . ' (' . $setup . '): ' . count($setupTests) . ' tests, ' . bmr_ci_times($setupTests, $setup) . ' measured' . ($parts === 0 ? '' : ', in ' . $parts . ' parts') . "\n");
    foreach ($setupTests as $index => $test) {
        fwrite(STDOUT, sprintf('  %s%8s  %s%s', $parts === 0 ? '' : 'part ' . $partOf[$index] . '  ', bmr_ci_time($test['seconds'][$setup]), $test['name'],
            array_key_exists('strict', $test) ? ' (' . ($test['strict'] ? 'strict path only' : 'not on the strict path') . ')' : '') . "\n");
    }
    fwrite(STDOUT, $leftOut);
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
    $given = bmr_ci_setups($list, $run)[$setup];
    if ($records !== [] && $partCount < 1) {
        $problems[] = 'The parts do not agree on how many parts ' . $setupName . ' has: ' . implode(', ', $parts) . '.';
    } elseif ($records !== [] && $partCount !== $given) {
        $problems[] = 'The parts say that ' . $setupName . ' has ' . $partCount . ', and the list gives it ' . $given . ' in the run ' . $run . '.';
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
        if (($record['run'] ?? '') !== $run) {
            $problems[] = $label . ' ran the tests of ' . json_encode($record['run'] ?? null) . ', and this check is of the run ' . $run . '.';
        }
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
    fwrite(STDOUT, $setupName . ': ' . count($records) . ' parts left results, for ' . count($setupTests) . ' tests' . ($strict === '1' ? ', on the strict release path' : '') . ', in the run ' . $run . ".\n" . $leftOut
        . implode("\n", $lines) . "\n"
        . ($package !== '' ? 'Every part tested the package with SHA-256 ' . $package . ".\n" : ($packages === [] ? '' : 'The parts tested packages with different SHA-256s, as a rehearsal makes each its own commit: ' . implode(', ', array_unique($packages)) . ".\n")));
    bmr_ci_output($options['github-output'], ['strict' => $strict, 'package_sha256' => $package]);
    if ($problems !== []) {
        bmr_fail("Failed:\n  " . implode("\n  ", $problems));
    }
    fwrite(STDOUT, 'Passed: every part passed, and each of the ' . count($setupTests) . ' tests of ' . $setupName . ' ran in exactly one part' . ($leftOut === '' ? '' : '. ' . substr_count($leftOut, "\n") . ' left out of this run, as named above') . ".\n");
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
    fwrite(STDOUT, $leftOut . 'Prepares: ' . (array_unique($needs) === [] ? 'nothing more' : implode(', ', array_unique($needs))) . "\n");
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
    $record = ['setup' => $setup, 'name' => $setupName, 'run' => $run, 'part' => $part, 'parts' => $partCount, 'strict' => $strict, 'php' => PHP_VERSION,
        'package' => bmr_ci_package(), 'tests' => array_map(static fn(array $result): array => array_diff_key($result, ['log' => true]), $results)];
    if (file_put_contents($options['results'] . '/part.json', json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n") === false) {
        bmr_fail('Could not write ' . $options['results'] . '/part.json.');
    }
}
exit(in_array('failed', array_column($results, 'result'), true) ? 1 : 0);
