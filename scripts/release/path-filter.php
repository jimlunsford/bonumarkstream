<?php
/**
 * Decide whether CI runs the database jobs for this change.
 *
 *   php scripts/release/path-filter.php --branch NAME [--event NAME] [--base REVISION] [--fetch] [--tree TREE] [--github-output FILE]
 *
 * The lint jobs run for every change, and they check the links in Markdown
 * files (scripts/markdown-link-test.js). The database jobs are skipped only
 * when every path the change touches is a repository-only document: a
 * Markdown file (.md) that HEAD's .gitattributes export-ignores, as
 * scripts/fixtures/export-ignore.php reads it, such as CLAUDE.md or the
 * roadmap. No release package holds one, and only the lint jobs read one,
 * to check its links, so the database jobs could not tell anything about
 * the change. Any other path
 * runs every job, among them:
 *
 * - a packaged file, its documentation included;
 * - a repository-only file the jobs run or read: a test or its fixture, a
 *   release tool, BUILDS.json, .gitattributes itself, and the workflow, so
 *   a change to the workflow runs everything.
 *
 * Every job also runs on a release/ branch, where the strict release steps
 * run; for a manual run (--event workflow_dispatch); for a change that
 * touches no path; and when the base names no commit here, even after
 * --fetch.
 *
 * The base is what the change is compared with, as for strict-path.php: in
 * CI, the pull request's base, the branch's previous head for a push, or
 * the default branch. A renamed file counts by both of its paths.
 *
 * It prints the decision, its reason, and the paths the change touches.
 * With --github-output, or in GitHub Actions where GITHUB_OUTPUT names the
 * file, it writes database=true or database=false for the jobs that need
 * this one.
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

require __DIR__ . '/lib.php';

$usage = 'Usage: php scripts/release/path-filter.php --branch NAME [--event NAME] [--base REVISION] [--fetch] [--tree TREE] [--github-output FILE]';
$arguments = array_slice($argv, 1);
$branch = null;
$event = '';
$baseRevision = '';
$fetch = false;
$tree = bmr_root();
$githubOutput = (string)getenv('GITHUB_OUTPUT');
for ($index = 0; $index < count($arguments); $index++) {
    $argument = $arguments[$index];
    if ($argument === '--fetch') {
        $fetch = true;
        continue;
    }
    if (!in_array($argument, ['--branch', '--event', '--base', '--tree', '--github-output'], true) || !isset($arguments[$index + 1])) {
        bmr_fail($usage, 2);
    }
    $value = $arguments[++$index];
    match ($argument) {
        '--branch' => $branch = trim($value),
        '--event' => $event = trim($value),
        '--base' => $baseRevision = trim($value),
        '--tree' => $tree = rtrim($value, '/'),
        '--github-output' => $githubOutput = $value,
    };
}
if ($branch === null) {
    bmr_fail($usage, 2);
}
if (!is_dir($tree) || !bmr_is_git_checkout($tree)) {
    bmr_fail($tree . ' is not the top folder of a Git checkout.', 2);
}

$head = trim(bmr_git($tree, ['rev-parse', 'HEAD']));
$base = bmr_resolve_commit($tree, $baseRevision, $fetch);
$changed = [];
$documents = [];
$reasons = [];
if (str_starts_with($branch, 'release/')) {
    $reasons[] = $branch . ' is a release/ branch';
}
if ($event === 'workflow_dispatch') {
    $reasons[] = 'this is a manual run';
}
if ($base === '') {
    $reasons[] = 'the base ' . ($baseRevision === '' ? '(none given)' : $baseRevision) . ' names no commit here' . ($fetch ? ', even after fetching it,' : '')
        . ' so the change cannot be shown to touch only repository-only documents';
} else {
    $changed = array_values(array_filter(explode("\0", bmr_git($tree, ['diff', '--name-only', '--no-renames', '-z', $base, $head]))));
    $attributes = bmr_file_at($tree, $head, '.gitattributes');
    try {
        $ignored = $attributes === null ? [] : bm_export_ignored_paths_in($attributes);
    } catch (RuntimeException $e) {
        $ignored = [];
        $reasons[] = 'HEAD\'s .gitattributes is not in the form the release tools read: ' . $e->getMessage();
    }
    $documents = array_values(array_filter($changed, static fn(string $path): bool => str_ends_with(strtolower($path), '.md') && bm_export_ignored($path, $ignored)));
    $others = array_values(array_diff($changed, $documents));
    if ($changed === []) {
        $reasons[] = 'the change touches no path';
    } elseif (count($changed) === 1 && $others !== []) {
        $reasons[] = 'the one path the change touches is not a repository-only document';
    } elseif ($others !== []) {
        $reasons[] = count($others) . ' of the ' . count($changed) . ' paths the change touches ' . (count($others) === 1 ? 'is not a repository-only document' : 'are not repository-only documents');
    }
}
$database = $reasons !== [];

$lines = 'Branch: ' . ($branch === '' ? '(none)' : $branch) . ($event !== '' ? ', ' . $event : '') . "\n"
    . 'HEAD:   ' . $head . "\n"
    . 'Base:   ' . ($base === '' ? '(none)' : $base) . ($baseRevision !== '' && $baseRevision !== $base ? ' (' . $baseRevision . ')' : '') . "\n";
foreach (array_slice($changed, 0, 50) as $path) {
    $lines .= (in_array($path, $documents, true) ? '  document  ' : '  runs all  ') . $path . "\n";
}
if (count($changed) > 50) {
    $lines .= '  and ' . (count($changed) - 50) . " more\n";
}
fwrite(STDOUT, $lines . ($database
    ? 'Decision: every job runs, the database jobs included, because ' . implode('; and ', $reasons) . ".\n"
    : 'Decision: the database jobs are skipped. ' . (count($changed) === 1 ? 'The one path the change touches is' : 'Each of the ' . count($changed) . ' paths the change touches is')
        . ' a repository-only document, a Markdown file .gitattributes export-ignores; the lint jobs run.' . "\n"));

if ($githubOutput !== '') {
    if (file_put_contents($githubOutput, 'database=' . ($database ? 'true' : 'false') . "\n", FILE_APPEND) === false) {
        bmr_fail('Could not write ' . $githubOutput . '.');
    }
}
exit(0);
