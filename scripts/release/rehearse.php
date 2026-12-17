<?php
/**
 * Make the commit of a strict-path rehearsal: a test packaging commit in the
 * checkout the CI workflow runs in, which is never pushed or delivered.
 *
 *   php scripts/release/rehearse.php [--tree TREE] [--github-env FILE]
 *
 * The strict release steps of .github/workflows/compatibility.yml run only
 * for a change that prepares a package (scripts/release/strict-path.php). A
 * manual run of the workflow with its rehearse_strict input runs this tool
 * in each database job first, so that every strict step runs, in the runner
 * only, as it does on a packaging branch:
 *
 * - bump.php moves every version marker to the next patch version after the
 *   ledger's last build, or after the tree's own version where that is
 *   later, as the test package of scripts/release/upgrade-from.php does;
 * - the write-ups the strict checks read get stand-ins that say they are a
 *   rehearsal: the headings of the two CHANGELOG.md files, the text under
 *   the upgrade guide's heading for the build, README.md's "Current
 *   development build" line, and docs/releases/vVERSION.md;
 * - manifest.php writes the release manifest again;
 * - the change is committed in TREE, by a fixed author.
 *
 * The step that decides the strict path (scripts/release/strict-path.php)
 * compares the rehearsal commit with the commit the rehearsal started from:
 * with --github-env, or in GitHub Actions where GITHUB_ENV names the file,
 * the tool writes BMS_REHEARSAL_BASE, that commit's full id, for the steps
 * that follow. The workflow's own base for a manual run, the default
 * branch, can name the rehearsal commit itself, as it does in a rehearsal
 * of the default branch, and a commit compared with itself is not strict.
 *
 * Nothing is pushed: the tool runs no git push, and the workflow's token may
 * only read the repository. A rehearsal uploads no package and no browser
 * evidence, only each CI part's test results, which its setup's check
 * reads. The version number stays free: a commit that leaves the runner is
 * never made.
 *
 * TREE is the checkout of the current folder, and must be a Git checkout
 * with no change and no untracked file. Outside GitHub Actions, name a
 * disposable clone with --tree: the tool refuses to commit in this
 * repository's own checkout there.
 *
 * Exit codes: 0 done, 1 refused, 2 usage.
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

const BMR_REHEARSE_USAGE = 'Usage: php scripts/release/rehearse.php [--tree TREE] [--github-env FILE]';
/** The name every stand-in write-up gives the rehearsal build. */
const BMR_REHEARSAL_NAME = 'Strict path rehearsal';

$arguments = array_slice($argv, 1);
$tree = '';
$githubEnv = (string)getenv('GITHUB_ENV');
while ($arguments !== []) {
    $argument = (string)array_shift($arguments);
    if ($argument === '--tree' && $arguments !== []) {
        $tree = (string)array_shift($arguments);
    } elseif (str_starts_with($argument, '--tree=')) {
        $tree = substr($argument, strlen('--tree='));
    } elseif ($argument === '--github-env' && $arguments !== []) {
        $githubEnv = (string)array_shift($arguments);
    } else {
        bmr_fail(BMR_REHEARSE_USAGE, 2);
    }
}

$inActions = getenv('GITHUB_ACTIONS') === 'true';
if ($tree === '') {
    if (!$inActions) {
        bmr_fail('A rehearsal commits in the checkout it runs in. Outside GitHub Actions, name a disposable clone with --tree.' . "\n" . BMR_REHEARSE_USAGE, 2);
    }
    $tree = (string)getcwd();
}
$tree = rtrim((string)realpath($tree), '/');
if ($tree === '' || !bmr_is_git_checkout($tree)) {
    bmr_fail('Not a Git checkout: ' . $tree, 2);
}
if (!$inActions && $tree === rtrim((string)realpath(bmr_root()), '/')) {
    bmr_fail('This is the repository the tool runs from. Outside GitHub Actions, rehearse in a disposable clone, named with --tree.');
}
if (trim(bmr_git($tree, ['status', '--porcelain', '--untracked-files=all'])) !== '') {
    bmr_fail('The checkout has changes or untracked files. A rehearsal starts from a commit as it is.');
}

$commit = trim(bmr_git($tree, ['rev-parse', 'HEAD']));
$from = bmr_tree_version($tree);
$version = bmr_next_patch_version($tree);

[$code, $stdout, $stderr] = bmr_run([PHP_BINARY, $tree . '/scripts/release/bump.php', '--tree', $tree, $version], $tree);
if ($code !== 0) {
    bmr_fail('bump.php could not move the version to ' . $version . ":\n" . trim($stderr . "\n" . $stdout));
}

// The stand-in write-ups: a heading in each changelog, above the newest
// entry, and the build notes.
$note = '**A rehearsal of the strict release steps in CI, never pushed or delivered.** Made by `scripts/release/rehearse.php` from ' . $commit . '.';
foreach (['CHANGELOG.md', '_bonumark_stream/CHANGELOG.md'] as $changelog) {
    $text = (string)file_get_contents($tree . '/' . $changelog);
    $at = preg_match('/^## /m', $text, $match, PREG_OFFSET_CAPTURE) === 1 ? (int)$match[0][1] : strlen($text);
    $entry = '## ' . $version . ' - ' . BMR_REHEARSAL_NAME . "\n\n" . $note . "\n\n";
    file_put_contents($tree . '/' . $changelog, substr($text, 0, $at) . $entry . substr($text, $at));
}
// The text under the upgrade guide's heading for the build, which bump.php
// moved, names it.
$guide = (string)file_get_contents($tree . '/docs/UPGRADING.md');
if (preg_match('/^## v' . preg_quote($version, '/') . ' development build\R\R/m', $guide, $match, PREG_OFFSET_CAPTURE) !== 1) {
    bmr_fail('docs/UPGRADING.md has no "## v' . $version . ' development build" heading after bump.php.');
}
$at = (int)$match[0][1] + strlen($match[0][0]);
file_put_contents($tree . '/docs/UPGRADING.md', substr($guide, 0, $at) . 'Bonumark Stream v' . $version . ' is a ' . strtolower(BMR_REHEARSAL_NAME) . ' build. ' . $note . "\n\n" . substr($guide, $at));
// The README's "Current development build" line, which bump.php leaves to
// be written, names it and links its notes, and, as the line does, the
// latest public release its "Latest public release" line names. A README
// without the line gets it above the "Current version" line.
$readme = (string)file_get_contents($tree . '/README.md');
$public = preg_match('/^- \*\*Latest public release:\*\* v([0-9]+\.[0-9]+\.[0-9]+)\b/m', $readme, $match) === 1 ? $match[1] : '';
$buildLine = '- **Current development build:** v' . $version . ', ' . BMR_REHEARSAL_NAME . '. ' . $note
    . ' It is not a public release' . ($public !== '' ? ', and v' . $public . ' stays the official download' : '') . '. Its [release notes](docs/releases/v' . $version . '.md).';
$readme = (string)preg_replace_callback('/^- \*\*Current development build:\*\* .*$/m', static fn(): string => $buildLine, $readme, -1, $lines);
if ($lines === 0) {
    $readme = (string)preg_replace_callback('/^(?=- \*\*Current version:\*\* )/m', static fn(): string => $buildLine . "\n", $readme, 1, $lines);
}
if ($lines !== 1) {
    bmr_fail('README.md has ' . ($lines === 0 ? 'neither a "Current development build" nor a "Current version" line' : $lines . ' "Current development build" lines') . ' under "## Status".');
}
file_put_contents($tree . '/README.md', $readme);
$notes = $tree . '/docs/releases/v' . $version . '.md';
if (is_file($notes)) {
    bmr_fail('docs/releases/v' . $version . '.md already exists, so ' . $version . ' is not free for a rehearsal.');
}
file_put_contents($notes, '# Bonumark Stream v' . $version . ': ' . BMR_REHEARSAL_NAME . "\n\n" . $note . "\n");
// The manifest lists only files Git tracks.
bmr_git($tree, ['add', '--', 'docs/releases/v' . $version . '.md']);

[$code, $stdout, $stderr] = bmr_run([PHP_BINARY, $tree . '/scripts/release/manifest.php', $tree], $tree);
if ($code !== 0) {
    bmr_fail('manifest.php could not write the release manifest:' . "\n" . trim($stderr . "\n" . $stdout));
}

bmr_git($tree, ['add', '--all']);
bmr_git($tree, ['-c', 'user.name=Bonumark strict path rehearsal', '-c', 'user.email=rehearsal@example.invalid', '-c', 'commit.gpgsign=false',
    'commit', '--quiet', '--no-verify', '--message', 'Strict path rehearsal v' . $version . ' of ' . $commit . ': never pushed or delivered']);
$made = trim(bmr_git($tree, ['rev-parse', 'HEAD']));
$changed = array_values(array_filter(explode("\n", bmr_git($tree, ['diff', '--name-only', $commit, $made]))));
if ($githubEnv !== '' && file_put_contents($githubEnv, 'BMS_REHEARSAL_BASE=' . $commit . "\n", FILE_APPEND) === false) {
    bmr_fail('Could not write ' . $githubEnv . '.');
}

fwrite(STDOUT, 'Rehearsal: v' . $from . ' -> v' . $version . ' in commit ' . $made . ' of ' . $commit . ', in this checkout only.' . "\n"
    . 'Changed: ' . implode(', ', $changed) . "\n"
    . ($githubEnv !== '' ? 'The strict path decision compares it with ' . $commit . ', the commit it started from (BMS_REHEARSAL_BASE).' . "\n" : '')
    . 'Nothing is pushed, no package is uploaded, and v' . $version . ' stays free.' . "\n");
exit(0);
