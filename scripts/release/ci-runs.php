<?php
/**
 * What each kind of CI run holds: shared by scripts/release/path-filter.php,
 * which decides what kind a run is, and scripts/release/ci-tests.php, which
 * cuts the tests into parts, runs them, and checks the results.
 *
 * One word names what a run holds, and every job of the run is given it:
 *
 *   all           every setup of scripts/release/ci-tests.json, with every
 *                 test of its list
 *   pull-request  the setups that have pull_request_parts. A test with when
 *                 runs only where the word names its group of files, as
 *                 pull-request+pages and pull-request+editor-recovery+pages
 *                 do
 *   none          no database, setup or JIT job: the path filter and the
 *                 lint jobs run alone
 *
 * The two jobs that run Editor Recovery's tests with opcache's JIT in
 * function mode run in all, and where the word names editor-recovery.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
    }
    exit('CLI only.');
}

require_once __DIR__ . '/lib.php';

/** The list, in the repository. */
const BMR_CI_LIST = 'scripts/release/ci-tests.json';
/** What a part can prepare for its tests. */
const BMR_CI_NEEDS = ['chrome', 'earlier sources', 'release ZIPs'];
/** The fields of a setup, a group of files, and a test. */
const BMR_CI_SETUP_FIELDS = ['php' => true, 'database_image' => true, 'database_label' => true, 'database_time_zone' => false, 'opcache_jit' => false, 'parts' => true, 'pull_request_parts' => false, 'release_candidate' => false, 'note' => false];
const BMR_CI_FILES_FIELDS = ['what', 'paths'];
const BMR_CI_FIELDS = ['name', 'seconds', 'setups', 'pull_request_setups', 'when', 'strict', 'instead of', 'needs', 'directory', 'env', 'artifact', 'note', 'run'];
/** The group of files that runs the two JIT jobs in a pull request, the tests they run, and their names. */
const BMR_CI_JIT_FILES = 'editor-recovery';
const BMR_CI_JIT_TESTS = ['Run editor recovery HTTP regression test', 'Run editor recovery differential browser test'];
const BMR_CI_JIT_JOBS = ['PHP 8.4 / Editor Recovery with the JIT in function mode', 'PHP 8.5 / Editor Recovery with the JIT in function mode'];

/** Whether $list is a list, not empty, of texts that $matches. */
function bmr_ci_texts(mixed $list, string $matches = '/./s'): bool
{
    return is_array($list) && $list !== [] && array_is_list($list) && array_filter($list, static fn(mixed $text): bool => !is_string($text) || preg_match($matches, $text) !== 1) === [];
}

/**
 * The list in $file, checked: its setups, key => what the workflow gives
 * their jobs, its groups of files, and its tests.
 *
 * @return array{setups:array<string,array<string,mixed>>,files:array<string,array{what:string,paths:list<string>}>,tests:list<array<string,mixed>>}
 */
function bmr_ci_load(string $file): array
{
    $data = json_decode((string)@file_get_contents($file), true);
    if (!is_array($data) || !is_array($data['setups'] ?? null) || $data['setups'] === [] || !is_array($data['tests'] ?? null) || !array_is_list($data['tests'])
        || !is_array($data['files'] ?? [])) {
        bmr_fail($file . ' is not a list of tests: it needs setups, an object, and tests, an array, and files, if it has any, is an object.');
    }
    $list = ['setups' => $data['setups'], 'files' => $data['files'] ?? [], 'tests' => $data['tests']];
    $problems = [];
    foreach ($list['setups'] as $key => $setup) {
        $label = 'setup ' . json_encode($key);
        if (!is_string($key) || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $key) !== 1 || !is_array($setup)) {
            $problems[] = $label . ' needs a key of lowercase letters, digits and hyphens, and an object';
            continue;
        }
        foreach (array_diff(array_keys($setup), array_keys(BMR_CI_SETUP_FIELDS)) as $field) {
            $problems[] = $label . ' has a field the list does not know: ' . $field;
        }
        foreach (BMR_CI_SETUP_FIELDS as $field => $needed) {
            $value = $setup[$field] ?? null;
            $right = match ($field) {
                'parts', 'pull_request_parts' => is_int($value) && $value >= 1,
                'release_candidate' => is_bool($value),
                default => is_string($value) && trim($value) !== '',
            };
            if (!$right && ($needed || array_key_exists($field, $setup))) {
                $problems[] = $label . ($value === null ? ' needs ' : ' has a wrong value for ') . $field;
            }
        }
    }
    foreach ($list['files'] as $key => $group) {
        if (!is_string($key) || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $key) !== 1 || !is_array($group) || array_keys($group) !== BMR_CI_FILES_FIELDS
            || !is_string($group['what']) || trim($group['what']) === '' || !bmr_ci_texts($group['paths'])) {
            $problems[] = 'files ' . json_encode($key) . ' needs a key of lowercase letters, digits and hyphens, what it holds, and paths, a list';
        }
    }
    if ($problems !== []) {
        bmr_fail($file . ":\n  " . implode("\n  ", $problems));
    }
    $setups = array_keys($list['setups']);
    foreach ($list['tests'] as $index => $test) {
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
        foreach (['setups', 'pull_request_setups'] as $field) {
            if (isset($test[$field]) && (!bmr_ci_texts($test[$field]) || array_diff($test[$field], $setups) !== [])) {
                $problems[] = $label . ': ' . $field . ' names setups the list does not have';
                $test[$field] = $setups;
            }
        }
        foreach ($test['pull_request_setups'] ?? [] as $setup) {
            if (!isset($list['setups'][$setup]['pull_request_parts'])) {
                $problems[] = $label . ': no pull request runs ' . $setup;
            }
        }
        $timed = array_values(array_unique(array_merge($test['setups'] ?? $setups, $test['pull_request_setups'] ?? [])));
        if (!is_array($test['seconds'] ?? null) || array_keys($test['seconds']) !== $timed
            || array_filter($test['seconds'], static fn(mixed $seconds): bool => !is_int($seconds) || $seconds < 1) !== []) {
            $problems[] = $label . ' needs seconds: for each setup it runs in, in the order of its setups or the list\'s, a whole number of 1 or more';
        }
        if (isset($test['when']) && !isset($list['files'][(string)$test['when']])) {
            $problems[] = $label . ': when names a group of files the list does not have';
        }
        if (!bmr_ci_texts($test['run'] ?? null, '//')) {
            $problems[] = $label . ' needs run, a list of command lines';
        }
        if (array_key_exists('strict', $test) && !is_bool($test['strict'])) {
            $problems[] = $label . ': strict is true or false';
        }
        if (isset($test['instead of']) && (!bmr_ci_texts($test['instead of']) || ($test['strict'] ?? null) !== true)) {
            $problems[] = $label . ': instead of is a list of test names, on a test that runs only on the strict path';
        }
        if (isset($test['needs']) && (!bmr_ci_texts($test['needs']) || array_diff($test['needs'], BMR_CI_NEEDS) !== [])) {
            $problems[] = $label . ': needs holds only ' . implode(', ', BMR_CI_NEEDS);
        }
        if (isset($test['directory']) && $test['directory'] !== 'checkout') {
            $problems[] = $label . ': directory is checkout, or not given for the test tree';
        }
        if (isset($test['env']) && (!is_array($test['env']) || array_is_list($test['env']) && $test['env'] !== []
            || array_filter($test['env'], static fn(mixed $value, int|string $key): bool => !is_string($value) || preg_match('/^[A-Z][A-Z0-9_]*$/D', (string)$key) !== 1, ARRAY_FILTER_USE_BOTH) !== [])) {
            $problems[] = $label . ': env maps variable names to text';
        }
        if (isset($test['artifact']) && (!is_string($test['artifact']) || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $test['artifact']) !== 1)) {
            $problems[] = $label . ': artifact is a name of lowercase letters, digits and hyphens';
        }
        if (isset($test['note']) && !is_string($test['note'])) {
            $problems[] = $label . ': note is text';
        }
    }
    foreach ($problems === [] ? bmr_ci_all_runs($list) : [] as $run) {
        foreach (array_keys(bmr_ci_setups($list, $run)) as $setup) {
            $tests = bmr_ci_setup_tests($list, $setup, $run);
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
        bmr_fail($file . ":\n  " . implode("\n  ", array_unique($problems)));
    }
    return $list;
}

/** The word for a pull request that changes the groups of files $groups. */
function bmr_ci_pull_request_run(array $groups): string
{
    sort($groups, SORT_STRING);
    return implode('+', array_merge(['pull-request'], $groups));
}

/**
 * Every word that names a run with database jobs: all, and a pull request's
 * for each set of the list's groups of files.
 *
 * @return list<string>
 */
function bmr_ci_all_runs(array $list): array
{
    $sets = [[]];
    foreach (array_keys($list['files']) as $group) {
        foreach ($sets as $set) {
            $sets[] = array_merge($set, [$group]);
        }
    }
    return array_merge(['all'], array_map('bmr_ci_pull_request_run', $sets));
}

/**
 * The groups of files the word $run names, or null for all, which leaves
 * nothing out. A word that names no run of the list stops the tool.
 *
 * @return list<string>|null
 */
function bmr_ci_run_groups(array $list, string $run): ?array
{
    if (!in_array($run, array_merge(['none'], bmr_ci_all_runs($list)), true)) {
        bmr_fail($run . ' names no run: a run is all, none, or pull-request, with + and a group of files the change touches after it for each: ' . implode(', ', array_keys($list['files'])) . '.', 2);
    }
    return $run === 'all' ? null : array_slice(explode('+', $run), 1);
}

/**
 * The setups of the run $run, and how many parts each has in it.
 *
 * @return array<string,int>
 */
function bmr_ci_setups(array $list, string $run): array
{
    $setups = [];
    foreach ($run === 'none' ? [] : $list['setups'] as $key => $setup) {
        $parts = $setup[$run === 'all' ? 'parts' : 'pull_request_parts'] ?? 0;
        if ($parts > 0) {
            $setups[$key] = $parts;
        }
    }
    return $setups;
}

/** The setup's name, which is also its check's: PHP 8.1 / MySQL 8.0 floor. */
function bmr_ci_setup_name(array $list, string $setup): string
{
    return 'PHP ' . $list['setups'][$setup]['php'] . ' / ' . $list['setups'][$setup]['database_label'];
}

/** Whether the setup $setup has the test $test in a run of the kind $run, whichever files a pull request changes. */
function bmr_ci_has(array $test, string $setup, string $run): bool
{
    $setups = $run === 'all' ? ($test['setups'] ?? null) : ($test['pull_request_setups'] ?? $test['setups'] ?? null);
    return $setups === null || in_array($setup, $setups, true);
}

/**
 * The tests of $setup in the run $run, in the list's order.
 *
 * @return list<array<string,mixed>>
 */
function bmr_ci_setup_tests(array $list, string $setup, string $run): array
{
    $groups = bmr_ci_run_groups($list, $run);
    return array_values(array_filter($list['tests'], static fn(array $test): bool => bmr_ci_has($test, $setup, $run)
        && ($groups === null || !isset($test['when']) || in_array($test['when'], $groups, true))));
}

/**
 * The tests the run $run leaves out of $setup because the pull request
 * changes none of the files they are for: name => what those files are.
 *
 * @return array<string,string>
 */
function bmr_ci_left_out(array $list, string $setup, string $run): array
{
    $groups = bmr_ci_run_groups($list, $run);
    $out = [];
    foreach ($groups === null ? [] : $list['tests'] as $test) {
        if (isset($test['when']) && !in_array($test['when'], $groups, true) && bmr_ci_has($test, $setup, $run)) {
            $out[$test['name']] = $list['files'][$test['when']]['what'];
        }
    }
    return $out;
}

/** Whether the pattern $pattern of a group of files names $path: a folder ends with /, and * stands for any part of one name. */
function bmr_ci_path_matches(string $pattern, string $path): bool
{
    return str_ends_with($pattern, '/') ? str_starts_with($path, $pattern) : fnmatch($pattern, $path, FNM_PATHNAME);
}

/**
 * The groups of files that hold one of $paths.
 *
 * @param list<string> $paths
 * @return list<string>
 */
function bmr_ci_groups_of(array $list, array $paths): array
{
    $groups = [];
    foreach ($list['files'] as $key => $group) {
        foreach ($group['paths'] as $pattern) {
            if (array_filter($paths, static fn(string $path): bool => bmr_ci_path_matches($pattern, $path)) !== []) {
                $groups[] = $key;
                break;
            }
        }
    }
    return $groups;
}

/**
 * The list's groups of files that a change from $before to $now, the texts of
 * the list as it was and as it is, says otherwise: which files they are, or
 * the tests that are only for them, or that a job for them runs, whose times
 * don't count. All of them
 * where a setup has another PHP or database server now, or where $before
 * can't be read.
 *
 * @return list<string>
 */
function bmr_ci_groups_changed(array $list, string $before, string $now): array
{
    [$before, $now] = [json_decode($before, true), json_decode($now, true)];
    $setups = static fn(mixed $in): array => array_map(static fn(mixed $setup): array => array_diff_key((array)$setup, ['parts' => true, 'pull_request_parts' => true, 'note' => true]), (array)($in['setups'] ?? []));
    $about = static fn(mixed $in, string $key): array => [$setups($in), $in['files'][$key] ?? null, array_values(array_map(
        static fn(array $test): array => array_diff_key($test, ['seconds' => true]),
        array_filter((array)($in['tests'] ?? []), static fn(mixed $test): bool => is_array($test) && (($test['when'] ?? null) === $key || $key === BMR_CI_JIT_FILES && in_array($test['name'] ?? null, BMR_CI_JIT_TESTS, true)))
    ))];
    return array_values(array_filter(array_keys($list['files']), static fn(string $key): bool => $about($now, $key) !== $about($before, $key)));
}

/**
 * The names of the jobs of the run $run whose success says that it ran whole:
 * each setup's check, which passes only when all its parts did, and the JIT
 * jobs where the run has them.
 *
 * @return list<string>
 */
function bmr_ci_checks(array $list, string $run): array
{
    $checks = array_map(static fn(string $setup): string => bmr_ci_setup_name($list, $setup), array_keys(bmr_ci_setups($list, $run)));
    $groups = bmr_ci_run_groups($list, $run);
    return $groups === null || in_array(BMR_CI_JIT_FILES, $groups, true) ? array_merge($checks, BMR_CI_JIT_JOBS) : $checks;
}

/**
 * What the workflow's jobs of the run $run are made of: one entry for each
 * part of each setup, and one for each setup's check. job_index numbers the
 * setups in the list's order, for the names of the browser evidence their
 * parts upload.
 *
 * @return array{parts:list<array<string,mixed>>,setups:list<array<string,mixed>>}
 */
function bmr_ci_jobs(array $list, string $run): array
{
    $jobs = ['parts' => [], 'setups' => []];
    $order = array_flip(array_keys($list['setups']));
    foreach (bmr_ci_setups($list, $run) as $key => $parts) {
        $about = array_diff_key($list['setups'][$key], ['parts' => true, 'pull_request_parts' => true, 'note' => true]);
        $jobs['setups'][] = ['setup' => $key] + $about;
        foreach (range(1, $parts) as $part) {
            $jobs['parts'][] = ['setup' => $key] + $about + ['job_index' => $order[$key], 'part' => $part, 'parts' => $parts];
        }
    }
    return $jobs;
}
