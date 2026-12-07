<?php
/**
 * Check that the migrations of the newest delivered build are unchanged.
 *
 *   php scripts/release/delivered-migrations.php [--fetch] [--tree TREE]
 *
 * The newest entry of BUILDS.json that names a build commit is the newest
 * build a commit reproduces. Every migration that commit holds, each SQL
 * migration in _bonumark_stream/migrations/ and each PHP step in
 * _bonumark_stream/migrations/php/, must be in TREE with the same bytes. A
 * site that ran a delivered migration keeps what it did, while a new site
 * and an upgrade from an earlier version run the file as it is now, so a
 * change to what a delivered migration does goes in a new migration.
 * Migrations added after the build, and the folder's README, are not
 * compared.
 *
 * TREE is this repository's checkout unless --tree names another. --fetch
 * fetches the build commit from origin, alone, when it is not here, as CI
 * needs.
 *
 * Exit codes: 0 passed, 1 failed, 2 usage.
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

/** An SQL migration or a PHP step, by its path in the repository. */
const BMR_MIGRATION_FILE = '#^_bonumark_stream/migrations/(?:php/)?\d{4}_[A-Za-z0-9_]+\.php$#D';

$usage = 'Usage: php scripts/release/delivered-migrations.php [--fetch] [--tree TREE]';
$arguments = array_slice($argv, 1);
$fetch = false;
$tree = bmr_root();
for ($index = 0; $index < count($arguments); $index++) {
    if ($arguments[$index] === '--fetch') {
        $fetch = true;
    } elseif ($arguments[$index] === '--tree' && isset($arguments[$index + 1])) {
        $tree = rtrim($arguments[++$index], '/');
    } else {
        bmr_fail($usage, 2);
    }
}
if (!is_dir($tree) || !bmr_is_git_checkout($tree)) {
    bmr_fail($tree . ' is not the top folder of a Git checkout.', 2);
}

$newest = null;
foreach (bmr_ledger_builds($tree . '/' . BMR_LEDGER) as $build) {
    if (is_string($build['build_commit'] ?? null) && $build['build_commit'] !== '') {
        $newest = $build;
    }
}
if ($newest === null) {
    fwrite(STDOUT, "PASS: no build in the ledger names a build commit, so no delivered migration can be compared.\n");
    exit(0);
}
$name = (string)($newest['zip'] ?? ('v' . $newest['version']));
$commit = bmr_resolve_commit($tree, (string)$newest['build_commit'], $fetch);
if ($commit === '') {
    bmr_fail('FAIL ' . $name . "'s build commit " . $newest['build_commit'] . ' is not in this repository'
        . ($fetch ? ', and origin did not give it' : '; --fetch fetches it from origin') . ', so its migrations cannot be compared.');
}

$problems = [];
$compared = 0;
foreach (explode("\0", bmr_git($tree, ['ls-tree', '-r', '-z', '--name-only', '--full-tree', $commit, '_bonumark_stream/migrations'])) as $path) {
    if ($path === '' || preg_match(BMR_MIGRATION_FILE, $path) !== 1) {
        continue;
    }
    $compared++;
    $delivered = hash('sha256', bmr_git($tree, ['cat-file', 'blob', $commit . ':' . $path]));
    $file = $tree . '/' . $path;
    if (!is_file($file) || is_link($file)) {
        $problems[] = $path . ' is gone.';
        continue;
    }
    $here = (string)hash_file('sha256', $file);
    if (!hash_equals($delivered, $here)) {
        $problems[] = $path . ' differs: SHA-256 ' . $here . ' here, ' . $delivered . ' in the build.';
    }
}

$about = $name . ', the newest build in ' . BMR_LEDGER . ' with a build commit (' . substr($commit, 0, 12) . ')';
if ($problems !== []) {
    fwrite(STDOUT, 'FAIL ' . count($problems) . ' of the ' . $compared . ' migrations of ' . $about . " are not as delivered:\n  "
        . implode("\n  ", $problems) . "\nA delivered migration never changes: restore its bytes, and make the change in a new migration.\n");
    exit(1);
}
fwrite(STDOUT, 'PASS: each of the ' . $compared . ' migrations of ' . $about . " is here with its delivered bytes.\n");
exit(0);
