<?php
/**
 * Decide whether CI runs the strict release steps for this commit.
 *
 *   php scripts/release/strict-path.php --branch NAME [--base REVISION] [--fetch] [--tree TREE] [--github-env FILE]
 *
 * The strict steps check a release package: the strict smoke test, the
 * package built with git archive and extracted, its tests, its checksum,
 * and its upload. They run when any of these holds:
 *
 * - the branch is a release/ branch, the packaging branches;
 * - VERSION or _bonumark_stream/RELEASE-MANIFEST.json differs between the
 *   base and HEAD, since a change to either prepares a package, whatever
 *   the branch is called;
 * - the base names no commit here, even after --fetch, so neither can be
 *   shown to be unchanged.
 *
 * The base is what the change is compared with: in CI, the pull request's
 * base, main's previous head for a push to main, or main for a release
 * branch and a run started by hand.
 * --fetch fetches it from origin, alone, when it is not here.
 *
 * It prints the decision and its reason. With --github-env, or in GitHub
 * Actions where GITHUB_ENV names the file, it writes BMS_STRICT=1 or
 * BMS_STRICT=0 for the steps that follow, and BMS_BASE, the base's full
 * commit id, or nothing when there is none.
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

const BMR_STRICT_FILES = ['VERSION', BMR_MANIFEST];

$usage = 'Usage: php scripts/release/strict-path.php --branch NAME [--base REVISION] [--fetch] [--tree TREE] [--github-env FILE]';
$arguments = array_slice($argv, 1);
$branch = null;
$baseRevision = '';
$fetch = false;
$tree = bmr_root();
$githubEnv = (string)getenv('GITHUB_ENV');
for ($index = 0; $index < count($arguments); $index++) {
    $argument = $arguments[$index];
    if ($argument === '--fetch') {
        $fetch = true;
        continue;
    }
    if (!in_array($argument, ['--branch', '--base', '--tree', '--github-env'], true) || !isset($arguments[$index + 1])) {
        bmr_fail($usage, 2);
    }
    $value = $arguments[++$index];
    match ($argument) {
        '--branch' => $branch = trim($value),
        '--base' => $baseRevision = trim($value),
        '--tree' => $tree = rtrim($value, '/'),
        '--github-env' => $githubEnv = $value,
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
$reasons = [];
if (str_starts_with($branch, 'release/')) {
    $reasons[] = $branch . ' is a release/ branch';
}
if ($base === '') {
    $reasons[] = 'the base ' . ($baseRevision === '' ? '(none given)' : $baseRevision) . ' names no commit here' . ($fetch ? ', even after fetching it,' : '')
        . ' so VERSION and the release manifest cannot be shown to be unchanged';
} else {
    $changed = array_values(array_filter(explode("\0", bmr_git($tree, array_merge(['diff', '--name-only', '-z', $base, $head, '--'], BMR_STRICT_FILES)))));
    if ($changed !== []) {
        $reasons[] = implode(' and ', $changed) . ' changed from the base';
    }
}
$strict = $reasons !== [];

fwrite(STDOUT, 'Branch: ' . ($branch === '' ? '(none)' : $branch) . "\n"
    . 'HEAD:   ' . $head . "\n"
    . 'Base:   ' . ($base === '' ? '(none)' : $base) . ($baseRevision !== '' && $baseRevision !== $base ? ' (' . $baseRevision . ')' : '') . "\n"
    . ($strict
        ? 'Decision: strict. The strict release steps run, because ' . implode('; and ', $reasons) . ".\n"
        : 'Decision: not strict. The strict release steps do not run: ' . implode(' and ', BMR_STRICT_FILES) . ' are as in the base, and ' . ($branch === '' ? 'there is no branch' : $branch . ' is not a release/ branch') . ".\n"));

if ($githubEnv !== '') {
    if (file_put_contents($githubEnv, 'BMS_STRICT=' . ($strict ? '1' : '0') . "\nBMS_BASE=" . $base . "\n", FILE_APPEND) === false) {
        bmr_fail('Could not write ' . $githubEnv . '.');
    }
}
exit(0);
