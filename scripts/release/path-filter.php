<?php
/**
 * Decide what a CI run holds: every database setup, a pull request's three,
 * or none of them.
 *
 *   php scripts/release/path-filter.php --branch NAME [--event NAME] [--base REVISION] [--head-repository OWNER/NAME] [--fetch] [--tree TREE] [--list FILE] [--github-output FILE]
 *
 * The lint jobs run for every change, and they check the links in Markdown
 * files (scripts/markdown-link-test.js). The database, setup and JIT jobs:
 *
 * - A push to a release/ branch, and a run started by hand (--event
 *   workflow_dispatch), run all of them, on every setup.
 * - The pull request of a release/ branch runs none: the push of the same
 *   commit runs them, on the commit itself instead of GitHub's test merge.
 *   Where the branch is another repository's (--head-repository), no push
 *   runs here, so the pull request runs all.
 * - A pull request that changes VERSION or the release manifest runs all of
 *   them, whatever its branch is called, since it prepares a package.
 * - Any other pull request runs the three setups that have
 *   pull_request_parts in scripts/release/ci-tests.json. It leaves out a test
 *   that is only for some files, and the two JIT jobs, which are for Editor
 *   Recovery's, unless it changes one of them (files in the same list), or
 *   changes in that list which files those are or what the test runs.
 * - A push to main runs none where it repeats what passed. All of these must
 *   hold: HEAD is a merge commit; its files are its second parent's; every
 *   run of this workflow on that parent has ended, in success; and one of
 *   them, of a pull request or a push, tested exactly these files and held
 *   every job that this change needs, the strict release steps too where it
 *   prepares a package, each of which passed. A job that was skipped has not
 *   passed. The run on main's head before this push has passed as well, or
 *   what failed there would not run again. Otherwise, and when the run is
 *   started again, the push runs all.
 * - A pull request or a push to main runs none when every path it changes is
 *   a repository-only document: a Markdown file (.md) that HEAD's
 *   .gitattributes export-ignores, as scripts/fixtures/export-ignore.php
 *   reads it, such as CLAUDE.md or the roadmap. No release package holds one,
 *   and only the lint jobs read one, to check its links. A renamed file
 *   counts by both of its paths. On main it runs all where the run before it
 *   failed.
 *
 * Whatever can't be told runs all: a base that names no commit here, even
 * after --fetch, a change that touches no path, or GitHub's answers about
 * the runs when they can't be read.
 *
 * The base is what the change is compared with: in CI, the pull request's
 * base, or for a push to main its previous head. The runs are read from
 * GITHUB_API_URL, for GITHUB_REPOSITORY, with GITHUB_TOKEN, as GitHub
 * Actions sets them; the token needs to read actions and contents only.
 *
 * It prints the decision, its reason, what is left out, and the paths the
 * change touches; in GitHub Actions the decision is in the run's summary too.
 * With --github-output, or in GitHub Actions where GITHUB_OUTPUT names the
 * file, it writes for the jobs that need this one:
 *
 *   run       the word that names what the run holds (ci-runs.php)
 *   says      that word, strict where the strict release steps run (see
 *             strict-path.php), and the Git tree of the files the run tests
 *   database  true or false: whether the database and setup jobs run
 *   jit       true or false: whether the two JIT jobs run
 *   parts     the matrix of the database jobs, as JSON
 *   setups    the matrix of the setups' checks, as JSON
 *
 * The workflow names a step of this job "This run: " and what says holds.
 * That is how a later push to main knows what a pull request's run held, and
 * with which files: GitHub tests a pull request merged into its base, which
 * need not have been main.
 *
 * Exit codes: 0 decided, 2 usage.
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

/** The workflow whose runs count, and the job and step that say what a run held. */
const BMR_WORKFLOW = 'compatibility.yml';
const BMR_FILTER_JOB = 'Path filter';
const BMR_FILTER_STEP = 'This run: ';

/** A commit's tree and parents, from the commit itself: a shallow checkout holds that, and not the parents. */
function bmr_commit_about(string $tree, string $commit): array
{
    $head = (string)strstr(bmr_git($tree, ['cat-file', 'commit', $commit]) . "\n\n", "\n\n", true);
    preg_match('/^tree ([0-9a-f]{40,64})$/m', $head, $of);
    preg_match_all('/^parent ([0-9a-f]{40,64})$/m', $head, $parents);
    return ['tree' => $of[1] ?? '', 'parents' => $parents[1]];
}

/**
 * GitHub's answer to $path of its API, or null when there is none that can
 * be read. The token goes to curl on its standard input, not as an argument.
 */
function bmr_github(string $path): ?array
{
    $token = (string)getenv('GITHUB_TOKEN');
    $url = rtrim((string)getenv('GITHUB_API_URL') ?: 'https://api.github.com', '/') . '/repos/' . getenv('GITHUB_REPOSITORY') . '/' . $path;
    [$code, $answer] = bmr_run(['curl', '--fail', '--silent', '--show-error', '--retry', '3', '--max-time', '60',
        '--header', 'Accept: application/vnd.github+json', '--config', '-', $url], null, $token === '' ? '' : 'header = "Authorization: Bearer ' . addcslashes($token, '"\\') . "\"\n");
    $data = $code === 0 ? json_decode($answer, true) : null;
    return is_array($data) ? $data : null;
}

/**
 * How this workflow's runs on $commit ended, of those that $query names:
 * ['success', the runs], where all of them did; or 'failed', 'going' or
 * 'unknown', and what is wrong.
 *
 * @return array{0:string,1:string|list<array<string,mixed>>}
 */
function bmr_runs_on(string $commit, string $query = ''): array
{
    $answer = bmr_github('actions/workflows/' . BMR_WORKFLOW . '/runs?head_sha=' . $commit . $query . '&per_page=100');
    $runs = $answer['workflow_runs'] ?? null;
    if (!is_array($runs) || (int)($answer['total_count'] ?? -1) !== count($runs)) {
        return ['unknown', 'the runs of this workflow on ' . $commit . ' can\'t be read'];
    }
    if ($runs === []) {
        return ['unknown', 'this workflow has no run on ' . $commit];
    }
    $states = [];
    foreach ($runs as $run) {
        $state = ($run['head_sha'] ?? '') !== $commit || ($run['status'] ?? '') !== 'completed' ? 'going' : (($run['conclusion'] ?? '') === 'success' ? 'success' : 'failed');
        $states[$state] ??= bmr_run_name($run) . ($state === 'going' ? ' has not ended' : ' ended with ' . ($run['conclusion'] ?? 'nothing'));
    }
    foreach (['failed', 'going'] as $state) {
        if (isset($states[$state])) {
            return [$state, $states[$state]];
        }
    }
    return ['success', $runs];
}

function bmr_run_name(array $run): string
{
    return 'run ' . ($run['id'] ?? '?') . ' (' . ($run['event'] ?? '?') . ') on ' . ($run['head_sha'] ?? '?');
}

/**
 * Whether the push of $head to main repeats what passed: [true, how], or
 * [false, why it can't be said]. $needs is the word for a pull request that
 * changes what this push does, and $strict whether that takes the strict
 * release steps.
 *
 * @return array{0:bool,1:string}
 */
function bmr_repeats(array $list, string $tree, string $head, string $needs, bool $strict, bool $fetch): array
{
    if ((int)getenv('GITHUB_RUN_ATTEMPT') > 1) {
        return [false, 'this run was started again'];
    }
    $about = bmr_commit_about($tree, $head);
    if (count($about['parents']) !== 2) {
        return [false, 'HEAD is not a merge of two commits'];
    }
    $second = $about['parents'][1];
    if (bmr_resolve_commit($tree, $second, $fetch) === '') {
        return [false, 'the second parent of HEAD, ' . $second . ', is not here' . ($fetch ? ', even after fetching it' : '')];
    }
    if (bmr_commit_about($tree, $second)['tree'] !== $about['tree']) {
        return [false, 'the files of HEAD are not those of its second parent, ' . $second];
    }
    [$ended, $runs] = bmr_runs_on($second);
    if ($ended !== 'success') {
        return [false, $runs];
    }
    $why = [];
    $words = array_merge(['none'], bmr_ci_all_runs($list));
    foreach ($runs as $run) {
        $name = bmr_run_name($run);
        if (!in_array($run['event'] ?? '', ['pull_request', 'push'], true)) {
            // One started by hand can be a rehearsal, with other files.
            $why[] = $name . ' was started by hand';
            continue;
        }
        $answer = bmr_github('actions/runs/' . (int)$run['id'] . '/jobs?per_page=100');
        $jobs = $answer['jobs'] ?? null;
        if (!is_array($jobs) || (int)($answer['total_count'] ?? -1) !== count($jobs)) {
            return [false, 'the jobs of ' . $name . ' can\'t be read'];
        }
        $says = [];
        $results = [];
        foreach ($jobs as $job) {
            $results[(string)($job['name'] ?? '')][] = (string)($job['conclusion'] ?? '');
            foreach (($job['name'] ?? '') === BMR_FILTER_JOB ? (array)($job['steps'] ?? []) : [] as $step) {
                if (($step['conclusion'] ?? '') === 'success' && preg_match('/^' . preg_quote(BMR_FILTER_STEP, '/') . '([^ ,]+)(, strict)?, files ([0-9a-f]{40,64})$/D', (string)($step['name'] ?? ''), $match) === 1) {
                    $says = $match;
                }
            }
        }
        [, $held, $heldStrict, $files] = $says + ['', '', '', ''];
        if (!in_array($held, $words, true)) {
            $why[] = $name . ' doesn\'t say what it held';
            continue;
        }
        if ($held === 'none') {
            $why[] = $name . ' held no database job';
            continue;
        }
        if ($files !== $about['tree']) {
            $why[] = $name . ' tested other files, those of the tree ' . $files;
            continue;
        }
        $missing = $held === 'all' ? [] : array_diff((array)bmr_ci_run_groups($list, $needs), (array)bmr_ci_run_groups($list, $held));
        if ($needs === 'all' && $held !== 'all' || $strict && $heldStrict === '' || $missing !== []) {
            $why[] = $name . ' held no ' . ($missing !== [] ? 'test for the files of ' . implode(' and ', $missing) . ', which this push changes' : 'strict release steps on every setup, and this push prepares a package');
            continue;
        }
        $not = array_filter(bmr_ci_checks($list, $held), static fn(string $check): bool => array_unique($results[$check] ?? []) !== ['success']);
        if ($not !== []) {
            $why[] = $name . ' didn\'t pass ' . implode(', ', array_map(static fn(string $check): string => $check . ' (' . implode(', ', $results[$check] ?? ['not there']) . ')', $not));
            continue;
        }
        return [true, 'HEAD is a merge with exactly the files of its second parent, ' . $second . ', and ' . $name . ' (' . $held . ') tested them and passed: ' . implode(', ', bmr_ci_checks($list, $held))];
    }
    return [false, implode('; ', $why)];
}

$usage = 'Usage: php scripts/release/path-filter.php --branch NAME [--event NAME] [--base REVISION] [--head-repository OWNER/NAME] [--fetch] [--tree TREE] [--list FILE] [--github-output FILE]';
$arguments = array_slice($argv, 1);
$options = ['branch' => null, 'event' => '', 'base' => '', 'head-repository' => null, 'tree' => bmr_root(), 'list' => bmr_root() . '/scripts/release/ci-tests.json', 'github-output' => (string)getenv('GITHUB_OUTPUT')];
$fetch = false;
while ($arguments !== []) {
    $argument = (string)array_shift($arguments);
    if ($argument === '--fetch') {
        $fetch = true;
    } elseif (str_starts_with($argument, '--') && array_key_exists(substr($argument, 2), $options) && $arguments !== []) {
        $options[substr($argument, 2)] = trim((string)array_shift($arguments));
    } else {
        bmr_fail($usage, 2);
    }
}
['branch' => $branch, 'event' => $event, 'base' => $baseRevision] = $options;
if ($branch === null) {
    bmr_fail($usage, 2);
}
$tree = rtrim($options['tree'], '/');
if (!is_dir($tree) || !bmr_is_git_checkout($tree)) {
    bmr_fail($tree . ' is not the top folder of a Git checkout.', 2);
}
$list = bmr_ci_load($options['list']);

$head = trim(bmr_git($tree, ['rev-parse', 'HEAD']));
$base = bmr_resolve_commit($tree, $baseRevision, $fetch);
$changed = $base === '' ? [] : array_values(array_filter(explode("\0", bmr_git($tree, ['diff', '--name-only', '--no-renames', '-z', $base, $head]))));
$documents = [];
$unread = '';
if ($changed !== []) {
    $attributes = bmr_file_at($tree, $head, '.gitattributes');
    try {
        $ignored = $attributes === null ? [] : bm_export_ignored_paths_in($attributes);
    } catch (RuntimeException $e) {
        $ignored = [];
        $unread = 'HEAD\'s .gitattributes is not in the form the release tools read: ' . $e->getMessage();
    }
    $documents = array_values(array_filter($changed, static fn(string $path): bool => str_ends_with(strtolower($path), '.md') && bm_export_ignored($path, $ignored)));
}
$groups = bmr_ci_groups_of($list, $changed);
if (in_array(BMR_CI_LIST, $changed, true)) {
    $groups = array_values(array_unique(array_merge($groups, bmr_ci_groups_changed($list, (string)bmr_file_at($tree, $base, BMR_CI_LIST), (string)bmr_file_at($tree, $head, BMR_CI_LIST)))));
}

$release = str_starts_with($branch, 'release/');
// A pull request from another repository, also one that is gone since.
$elsewhere = $event === 'pull_request' && $options['head-repository'] !== null && ($options['head-repository'] === '' || $options['head-repository'] !== (string)getenv('GITHUB_REPOSITORY'));
$package = array_values(array_intersect(BMR_STRICT_FILES, $changed));
$needs = $package === [] ? bmr_ci_pull_request_run($groups) : 'all';
if ($event === 'workflow_dispatch') {
    [$run, $reason] = ['all', 'this run was started by hand'];
} elseif ($release && $event === 'pull_request' && !$elsewhere) {
    [$run, $reason] = ['none', $branch . ' is a release/ branch, and the push of this commit to it runs every job, on the commit itself: the checks of that run are the ones that count'];
} elseif ($release) {
    [$run, $reason] = ['all', $branch . ' is a release/ branch' . ($elsewhere ? ' of ' . ($options['head-repository'] ?: 'a repository that is gone') . ', whose pushes run nothing here' : '')];
} elseif ($base === '') {
    [$run, $reason] = ['all', 'the base ' . ($baseRevision === '' ? '(none given)' : $baseRevision) . ' names no commit here' . ($fetch ? ', even after fetching it,' : '') . ' so what the change touches can\'t be told'];
} elseif ($changed === []) {
    [$run, $reason] = ['all', 'the change touches no path'];
} elseif ($unread !== '') {
    [$run, $reason] = ['all', $unread];
} elseif ($documents === $changed) {
    [$run, $reason] = ['none', (count($changed) === 1 ? 'the one path the change touches is' : 'each of the ' . count($changed) . ' paths the change touches is') . ' a repository-only document, a Markdown file .gitattributes export-ignores'];
} elseif ($event === 'pull_request') {
    [$run, $reason] = [$needs, $package === [] ? 'this is a pull request; a release/ branch and a run started by hand run every setup' : 'it changes ' . implode(' and ', $package) . ', which prepares a package'];
} else {
    [$repeats, $how] = $event === 'push' ? bmr_repeats($list, $tree, $head, $needs, $package !== [], $fetch) : [false, 'this is no push'];
    [$run, $reason] = $repeats ? ['none', $how] : ['all', 'this isn\'t known to repeat a run that passed: ' . $how];
}
if ($run === 'none' && $event === 'push') {
    // What failed on main runs again with the next push. Documents don't wait
    // for a run that is still going.
    [$ended, $why] = bmr_runs_on($base, '&event=push&branch=' . rawurlencode($branch));
    if ($ended === 'failed' || $ended !== 'success' && $documents !== $changed) {
        [$run, $reason] = ['all', 'the run before it isn\'t known to have passed: ' . $why];
    }
}
$says = $run . ($run === 'all' && ($release || $base === '' || $package !== []) ? ', strict' : '') . ', files ' . bmr_commit_about($tree, $head)['tree'];

$setups = array_map(static fn(string $setup): string => bmr_ci_setup_name($list, $setup), array_keys(bmr_ci_setups($list, $run)));
$jit = $run !== 'none' && array_diff(BMR_CI_JIT_JOBS, bmr_ci_checks($list, $run)) === [];
$decision = match (true) {
    $run === 'all' => 'Decision: every job runs, on all ' . count($setups) . ' setups, because ' . $reason . '.',
    $run === 'none' => 'Decision: this run is cut short. The database, setup and JIT jobs are skipped, and none of them counts as passed by this run, because ' . $reason . '. The path filter and the lint jobs run.',
    default => 'Decision: ' . count($setups) . ' setups run, ' . implode(', ', $setups) . ', because ' . $reason . '.',
};
$left = [];
foreach ($run === 'none' ? [] : array_keys(bmr_ci_setups($list, $run)) as $setup) {
    foreach (bmr_ci_left_out($list, $setup, $run) as $name => $what) {
        $left[$name] = $what;
    }
}
foreach ($run === 'none' || $jit ? [] : BMR_CI_JIT_JOBS as $name) {
    $left[$name] = $list['files'][BMR_CI_JIT_FILES]['what'];
}

$lines = 'Branch: ' . ($branch === '' ? '(none)' : $branch) . ($event !== '' ? ', ' . $event : '') . "\n"
    . 'HEAD:   ' . $head . "\n"
    . 'Base:   ' . ($base === '' ? '(none)' : $base) . ($baseRevision !== '' && $baseRevision !== $base ? ' (' . $baseRevision . ')' : '') . "\n";
foreach (array_slice($changed, 0, 50) as $path) {
    $lines .= '  ' . (in_array($path, $documents, true) ? 'document' : 'change  ') . '  ' . $path . "\n";
}
if (count($changed) > 50) {
    $lines .= '  and ' . (count($changed) - 50) . " more\n";
}
fwrite(STDOUT, $lines . 'This run: ' . $run . "\n" . $decision . "\n"
    . implode('', array_map(static fn(string $name, string $what): string => 'Left out: ' . $name . '. The change touches none of the files it is for: ' . $what . ".\n", array_keys($left), $left)));

$summary = (string)getenv('GITHUB_STEP_SUMMARY');
if ($summary !== '') {
    @file_put_contents($summary, '### ' . BMR_FILTER_STEP . $run . "\n\n" . $decision . "\n\n"
        . implode('', array_map(static fn(string $name): string => '- Left out: ' . $name . "\n", array_keys($left))) . "\n", FILE_APPEND);
}
if ($options['github-output'] !== '') {
    // A job that is skipped needs no matrix; it gets the whole one, so that
    // no job is ever made from an empty one.
    $jobs = bmr_ci_jobs($list, $run === 'none' ? 'all' : $run);
    $json = static fn(array $include): string => json_encode(['include' => $include], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $text = 'run=' . $run . "\nsays=" . $says . "\ndatabase=" . ($run === 'none' ? 'false' : 'true') . "\njit=" . ($jit ? 'true' : 'false')
        . "\nparts=" . $json($jobs['parts']) . "\nsetups=" . $json($jobs['setups']) . "\n";
    if (file_put_contents($options['github-output'], $text, FILE_APPEND) === false) {
        bmr_fail('Could not write ' . $options['github-output'] . '.');
    }
}
exit(0);
