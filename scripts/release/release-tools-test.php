<?php
/**
 * Release tools test. No database or server is used; Git is.
 *
 * Runs the tools in scripts/release/ against disposable copies of this tree,
 * each made a Git repository of its own, so the real markers, manifest, and
 * .gitattributes are what is tested: a marker that drifts fails here before
 * a build needs it.
 *
 *   php scripts/release/release-tools-test.php
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
    }
    exit('CLI only.');
}

error_reporting(E_ALL);
require __DIR__ . '/lib.php';

$failures = 0;
$passes = 0;
function rtt_check(bool $condition, string $label, string $details = ''): void
{
    global $failures, $passes;
    fwrite(STDOUT, ($condition ? 'PASS ' : 'FAIL ') . $label . "\n");
    if ($condition) {
        $passes++;
        return;
    }
    $failures++;
    if (trim($details) !== '') {
        fwrite(STDOUT, '    ' . str_replace("\n", "\n    ", trim($details)) . "\n");
    }
}

/**
 * Run a release tool.
 *
 * @param list<string> $arguments
 * @return array{0:int,1:string} exit code and everything it printed
 */
function rtt_tool(string $tool, array $arguments): array
{
    [$code, $stdout, $stderr] = bmr_run(array_merge([PHP_BINARY, bmr_root() . '/scripts/release/' . $tool], $arguments));
    return [$code, $stdout . $stderr];
}

/** git in $tree, as a fixed author; returns what it printed. */
function rtt_git(string $tree, array $arguments): string
{
    [$code, $stdout, $stderr] = bmr_run(array_merge(['git', '-C', $tree, '-c', 'user.name=Release tools test', '-c', 'user.email=release-tools-test@example.invalid', '-c', 'commit.gpgsign=false', '-c', 'core.autocrlf=false'], $arguments));
    if ($code !== 0) {
        throw new RuntimeException('git ' . implode(' ', $arguments) . ' failed: ' . trim($stderr));
    }
    return $stdout;
}

/** A Git repository holding a copy of this tree, committed once. */
function rtt_fixture(string $label): string
{
    $root = bmr_root();
    $tree = bmr_temp_dir('test-' . $label);
    if (bmr_is_git_checkout($root)) {
        $files = array_values(array_filter(explode("\0", bmr_git($root, ['ls-files', '-z']))));
    } else {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            static fn(SplFileInfo $item): bool => !($item->getFilename() === '.git' && $item->getPath() === $root)
        ));
        foreach ($iterator as $item) {
            $files[] = substr($item->getPathname(), strlen($root) + 1);
        }
    }
    foreach ($files as $relative) {
        if (!is_file($root . '/' . $relative) || is_link($root . '/' . $relative)) {
            continue;
        }
        if (!is_dir(dirname($tree . '/' . $relative))) {
            mkdir(dirname($tree . '/' . $relative), 0700, true);
        }
        copy($root . '/' . $relative, $tree . '/' . $relative);
    }
    rtt_git($tree, ['init', '-q', '-b', 'main']);
    rtt_git($tree, ['add', '-A']);
    rtt_git($tree, ['commit', '-q', '-m', 'Fixture']);
    return $tree;
}

/** Write a ledger that records these versions. */
function rtt_ledger(string $path, array $versions): string
{
    $builds = array_map(static fn(string $version): array => ['version' => $version], $versions);
    file_put_contents($path, json_encode(['builds' => $builds], JSON_PRETTY_PRINT) . "\n");
    return $path;
}

/** The files Git sees as changed or new in $tree. */
function rtt_changed(string $tree): array
{
    $lines = array_filter(explode("\n", rtt_git($tree, ['status', '--porcelain', '--untracked-files=all'])));
    return array_values(array_map(static fn(string $line): string => substr($line, 3), $lines));
}

/** VERSION with one part raised: 'patch' 0.8.7 -> 0.8.8, 'minor' -> 0.9.0. */
function rtt_next(string $version, string $part): string
{
    [$major, $minor, $patch] = array_map('intval', explode('.', $version));
    return $part === 'minor' ? $major . '.' . ($minor + 1) . '.0' : $major . '.' . $minor . '.' . ($patch + 1);
}

$version = bmr_tree_version(bmr_root());
fwrite(STDOUT, '     This tree is version ' . $version . ".\n");

// ---------------------------------------------------------------------------
// Item 2: scripts/release/bump.php
// ---------------------------------------------------------------------------
$tree = rtt_fixture('bump');
$work = bmr_temp_dir('test-bump-work');
$patch = rtt_next($version, 'patch');
$ledger = rtt_ledger($work . '/BUILDS.json', ['0.1.0', $version]);

[$code, $output] = rtt_tool('bump.php', ['--dry-run', '--tree', $tree, '--ledger', $ledger, $patch]);
rtt_check($code === 0, 'bump.php --dry-run ' . $patch . ' succeeds', $output);
rtt_check(rtt_changed($tree) === [], 'bump.php --dry-run writes nothing', implode("\n", rtt_changed($tree)));
$markerFiles = ['VERSION', '_bonumark_stream/VERSION', '_bonumark_stream/PACKAGE.json', '_bonumark_stream/config.sample.php',
    '_bonumark_stream/app/functions.php', 'sw.js', 'docs/API.md', 'docs/openapi/bonumark-stream-api.json', 'README.md',
    'docs/INSTALL.md', 'docs/REMOTE-POSTING.md', 'docs/UPGRADING.md'];
$missing = array_values(array_filter($markerFiles, static fn(string $file): bool => !str_contains($output, "\n" . $file . ':')));
rtt_check($missing === [], 'bump.php --dry-run lists a change in every marker file', 'Not listed: ' . implode(', ', $missing));

[$code, $output] = rtt_tool('bump.php', ['--tree', $tree, '--ledger', $ledger, $patch]);
rtt_check($code === 0, 'bump.php ' . $patch . ' succeeds', $output);
$read = static fn(string $relative): string => (string)@file_get_contents($tree . '/' . $relative);
$package = json_decode($read('_bonumark_stream/PACKAGE.json'), true);
$openApi = json_decode($read('docs/openapi/bonumark-stream-api.json'), true);
$markers = [
    'VERSION' => trim($read('VERSION')) === $patch,
    '_bonumark_stream/VERSION' => trim($read('_bonumark_stream/VERSION')) === $patch,
    'PACKAGE.json version' => ($package['version'] ?? '') === $patch,
    'config.sample.php version' => str_contains($read('_bonumark_stream/config.sample.php'), "'version' => '" . $patch . "'"),
    'functions.php default version' => str_contains($read('_bonumark_stream/app/functions.php'), "'version' => '" . $patch . "'"),
    'sw.js cache name' => str_contains($read('sw.js'), 'bonumark-stream-static-v' . $patch . "'"),
    'API.md example' => str_contains($read('docs/API.md'), '"version": "' . $patch . '"'),
    'OpenAPI info.version' => ($openApi['info']['version'] ?? '') === $patch,
    'README.md current version' => str_contains($read('README.md'), 'Current version: **' . $patch . '**'),
    'INSTALL.md build line' => str_contains($read('docs/INSTALL.md'), 'Bonumark Stream v' . $patch . ' is '),
    'REMOTE-POSTING.md heading' => str_contains($read('docs/REMOTE-POSTING.md'), '## Current status in v' . $patch),
    'UPGRADING.md heading' => str_contains($read('docs/UPGRADING.md'), '## v' . $patch . ' development build'),
];
rtt_check(!in_array(false, $markers, true), 'Every marker names ' . $patch . ' after the bump', 'Not moved: ' . implode(', ', array_keys(array_filter($markers, static fn(bool $moved): bool => !$moved))));
$changed = rtt_changed($tree);
$unexpected = array_values(array_diff($changed, [...$markerFiles, BMR_MANIFEST]));
rtt_check($unexpected === [], 'The bump changes only marker files and the manifest', implode("\n", $unexpected));
[$code, $output] = rtt_tool('manifest.php', ['--check', $tree]);
rtt_check($code === 0, 'The manifest the bump wrote passes manifest.php --check', $output);
$manifest = json_decode($read(BMR_MANIFEST), true);
rtt_check(($manifest['version'] ?? '') === $patch, 'The manifest the bump wrote has version ' . $patch);
[$code, $output] = rtt_tool('bump.php', ['--dry-run', '--tree', $tree, '--ledger', rtt_ledger($work . '/after.json', [$version]), rtt_next($patch, 'patch')]);
rtt_check($code === 0, 'A further bump finds every marker at ' . $patch, $output);

// Refusals. Each leaves the tree as it was.
rtt_git($tree, ['checkout', '-q', '--', '.']);
$refused = static function (array $arguments, string $label, string $expect) use ($tree): void {
    $before = rtt_changed($tree);
    [$code, $output] = rtt_tool('bump.php', $arguments);
    rtt_check($code === 1 && str_contains($output, $expect) && rtt_changed($tree) === $before, $label, 'exit ' . $code . ': ' . $output);
};
$refused(['--tree', $tree, '--ledger', $ledger, $version], 'bump.php refuses a version that is in the ledger', 'is in the ledger');
$refused(['--tree', $tree, '--ledger', rtt_ledger($work . '/ahead.json', [$version, rtt_next($patch, 'minor')]), $patch], 'bump.php refuses a version that is not greater than the last one in the ledger', 'is not greater than');
$refused(['--tree', $tree, '--ledger', rtt_ledger($work . '/behind.json', ['0.1.0']), $version], 'bump.php refuses the version VERSION already holds', 'is not greater than ' . $version . ', the version in');
$refused(['--tree', $tree, '--ledger', $work . '/none.json', $patch], 'bump.php refuses to run without a ledger', 'is missing');
file_put_contents($tree . '/README.md', str_replace('Current version: **' . $version . '**', 'Current version: **0.1.0**', $read('README.md')));
$refused(['--tree', $tree, '--ledger', $ledger, $patch], 'bump.php refuses, writing nothing, when a marker names another version', 'README.md: "Current version" should name ' . $version);
rtt_git($tree, ['checkout', '-q', '--', '.']);
file_put_contents($tree . '/docs/untracked-notes.md', "# Notes\n");
$refused(['--tree', $tree, '--ledger', $ledger, $patch], 'bump.php refuses when a file is not tracked, since the manifest would leave it out', 'docs/untracked-notes.md');
unlink($tree . '/docs/untracked-notes.md');
[$code, $output] = rtt_tool('bump.php', ['--tree', $tree, '--ledger', $ledger, '0.8']);
rtt_check($code === 2 && rtt_changed($tree) === [], 'bump.php refuses a version that is not MAJOR.MINOR.PATCH', $output);

// A bump that starts a release line also moves the line's markers.
$minor = rtt_next($version, 'minor');
[$code, $output] = rtt_tool('bump.php', ['--dry-run', '--tree', $tree, '--ledger', $ledger, $minor]);
$line = bmr_version_line($version);
$newLine = bmr_version_line($minor);
rtt_check($code === 0
    && str_contains($output, '+ | ' . $newLine . '.x | Yes |') && str_contains($output, '+ | ' . $line . '.x | Upgrade source only |')
    && str_contains($output, 'v' . $newLine . '.x is the current development line'),
    'bump.php ' . $minor . ' supports the ' . $newLine . ' line in SECURITY.md and names it in README.md', $output);

// ---------------------------------------------------------------------------
// Item 3: scripts/release/build.sh
// ---------------------------------------------------------------------------
/** Run build.sh; returns its exit code and everything it printed. */
function rtt_build(array $arguments): array
{
    [$code, $stdout, $stderr] = bmr_run(array_merge(['bash', bmr_root() . '/scripts/release/build.sh'], $arguments));
    return [$code, $stdout . $stderr];
}

$repository = rtt_fixture('build');
$commit = trim(rtt_git($repository, ['rev-parse', 'HEAD']));
$out = bmr_temp_dir('test-build-out');
$zipName = 'bonumark-stream-v' . $version . '.zip';
[$code, $output] = rtt_build(['-C', $repository, $commit, $out]);
$zipPath = $out . '/' . $zipName;
$digest = is_file($zipPath) ? (string)hash_file('sha256', $zipPath) : '';
rtt_check($code === 0 && $digest !== '' && str_contains($output, 'SHA-256: ' . $digest) && str_contains($output, 'Size:    ' . filesize($zipPath) . ' bytes')
    && str_contains($output, 'Commit:  ' . $commit) && str_contains($output, 'the two ZIPs are identical'),
    'build.sh builds ' . $zipName . ' twice from the commit and prints its commit, SHA-256 and size', $output);
$entries = [];
$zip = new ZipArchive();
if ($digest !== '' && $zip->open($zipPath) === true) {
    for ($index = 0; $index < $zip->numFiles; $index++) {
        $name = (string)$zip->getNameIndex($index);
        if (!str_ends_with($name, '/')) {
            $entries[] = $name;
        }
    }
    $comment = (string)$zip->getArchiveComment();
    $zip->close();
}
$expected = array_map(static fn(string $path): string => 'bonumark-stream-v' . $version . '/' . $path,
    array_merge(bmr_packaged_files($repository), [BMR_MANIFEST]));
sort($entries);
sort($expected);
rtt_check($entries !== [] && $entries === $expected, 'The ZIP holds every packaged file in one folder and nothing export-ignored',
    'Only in the ZIP: ' . implode(', ', array_slice(array_diff($entries, $expected), 0, 10)) . "\nMissing: " . implode(', ', array_slice(array_diff($expected, $entries), 0, 10)));
rtt_check(($comment ?? '') === $commit, 'The ZIP names its commit');
[$code, $output] = rtt_build(['-C', $repository, $commit, $out]);
rtt_check($code === 0 && is_file($zipPath) && hash_file('sha256', $zipPath) === $digest, 'Building the same commit again gives the same bytes', $output);
file_put_contents($tree . '/docs/build-note.md', "A change.\n");
rtt_git($tree, ['add', '-A']);
rtt_git($tree, ['commit', '-q', '-m', 'Another commit']);
[$code, $output] = rtt_build(['-C', $tree, 'HEAD', $out]);
rtt_check($code === 1 && str_contains($output, 'already exists with other bytes') && hash_file('sha256', $zipPath) === $digest,
    'build.sh refuses to replace a ZIP that holds other bytes', $output);
[$code, $output] = rtt_build(['-C', $repository, $commit, $repository . '/build-output']);
rtt_check($code === 1 && str_contains($output, 'is inside the repository') && !file_exists($repository . '/build-output'),
    'build.sh refuses an output folder inside the repository and leaves none behind', $output);
[$code, $output] = rtt_build(['-C', $repository, 'no-such-commit', $out]);
rtt_check($code === 1 && str_contains($output, 'No such commit'), 'build.sh refuses a commit that does not exist', $output);
[$code, $output] = rtt_build([]);
rtt_check($code === 2 && str_contains($output, 'Usage:'), 'build.sh with no commit prints its usage', $output);

fwrite(STDOUT, "\nRelease tools test: {$passes} passed, {$failures} failed.\n");
exit($failures > 0 ? 1 : 0);
