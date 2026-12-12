<?php
/**
 * The list of the database tests of CI.
 *
 *   php scripts/release/ci-tests.php list --setup SETUP [--json] [--list FILE]
 *
 * scripts/release/ci-tests.json is the one list of the tests each database
 * setup of .github/workflows/compatibility.yml runs: for each test, its
 * name, its commands, where it runs, what must be prepared for it, and how
 * long it takes. A test runs in every setup unless it names some. Its
 * commands run as a workflow step's did: in bash --noprofile --norc -euo
 * pipefail, in the test tree that scripts/release/test-tree.php builds, or,
 * where the list says checkout, in this repository's checkout, with the
 * list's variables added; ${RUNNER_TEMP} in a variable is the runner's
 * temporary folder.
 *
 * list prints a setup's tests.
 *
 * Exit codes: 0 done, 1 failed, 2 usage.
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
    . "  php scripts/release/ci-tests.php list --setup SETUP [--json] [--list FILE]";
/** What can be prepared for a test. */
const BMR_CI_NEEDS = ['chrome', 'earlier sources'];
/** The fields of a test, in the order the list writes them. */
const BMR_CI_FIELDS = ['name', 'seconds', 'setups', 'strict', 'instead of', 'needs', 'directory', 'env', 'artifact', 'note', 'run'];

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

/** $seconds as minutes and seconds. */
function bmr_ci_time(float $seconds): string
{
    $seconds = (int)round($seconds);
    return $seconds >= 60 ? intdiv($seconds, 60) . ' min ' . ($seconds % 60) . ' s' : $seconds . ' s';
}

// ------------------------------------------------------------------- Main

$arguments = array_slice($argv, 1);
$command = (string)array_shift($arguments);
$options = ['setup' => '', 'list' => bmr_root() . '/scripts/release/ci-tests.json'];
$json = false;
while ($arguments !== []) {
    $argument = (string)array_shift($arguments);
    if ($argument === '--json') {
        $json = true;
    } elseif (str_starts_with($argument, '--') && array_key_exists(substr($argument, 2), $options) && $arguments !== []) {
        $options[substr($argument, 2)] = (string)array_shift($arguments);
    } else {
        bmr_fail(BMR_CI_USAGE, 2);
    }
}

if ($command !== 'list') {
    bmr_fail(BMR_CI_USAGE, 2);
}
$list = bmr_ci_load($options['list']);

$setup = $options['setup'];
if (!isset($list['setups'][$setup])) {
    bmr_fail(($setup === '' ? 'Name a setup with --setup' : 'No setup ' . $setup . ' in ' . $options['list']) . '. The setups: ' . implode(', ', array_keys($list['setups'])) . '.', 2);
}
$setupName = $list['setups'][$setup];
$setupTests = bmr_ci_setup_tests($list, $setup);

if ($command === 'list') {
    if ($json) {
        $out = [];
        foreach ($setupTests as $test) {
            $out[] = ['seconds' => $test['seconds'][$setup]] + $test;
        }
        fwrite(STDOUT, json_encode(['setup' => $setup, 'name' => $setupName, 'tests' => $out], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        exit(0);
    }
    fwrite(STDOUT, $setupName . ' (' . $setup . '): ' . count($setupTests) . ' tests, ' . bmr_ci_times($setupTests, $setup) . " measured\n");
    foreach ($setupTests as $test) {
        fwrite(STDOUT, sprintf('  %8s  %s%s', bmr_ci_time($test['seconds'][$setup]), $test['name'],
            array_key_exists('strict', $test) ? ' (' . ($test['strict'] ? 'strict path only' : 'not on the strict path') . ')' : '') . "\n");
    }
    exit(0);
}
