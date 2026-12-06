<?php
/**
 * Write or check the release manifest, _bonumark_stream/RELEASE-MANIFEST.json.
 *
 *   php scripts/release/manifest.php [TREE]           write it
 *   php scripts/release/manifest.php --check [TREE]   compare, write nothing
 *
 * TREE is this repository unless another folder is named: a Git checkout,
 * such as a worktree of an earlier commit, or an extracted release package.
 *
 * The manifest lists every file a release package of TREE holds, sorted, with
 * its SHA-256, and nothing .gitattributes export-ignores; it does not list
 * itself. Its version is TREE's VERSION, and generated_at is the time it was
 * written, in UTC with microseconds (2026-11-30T16:33:57.574199+00:00). In a
 * Git checkout the files are those git archive packages from the index, so
 * stage a new file before writing the manifest. See bmr_packaged_files().
 *
 * --check passes only when writing the manifest again would give the same
 * bytes apart from generated_at, and generated_at has that one format.
 * Exit codes: 0 written or matching, 1 different, 2 usage.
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

$check = false;
$tree = '';
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--check') {
        $check = true;
    } elseif ($argument === '--help' || $argument === '-h') {
        fwrite(STDOUT, "Usage: php scripts/release/manifest.php [--check] [TREE]\n");
        exit(0);
    } elseif (str_starts_with($argument, '-') || $tree !== '') {
        bmr_fail("Usage: php scripts/release/manifest.php [--check] [TREE]", 2);
    } else {
        $tree = $argument;
    }
}
$tree = $tree === '' ? bmr_root() : (realpath($tree) ?: '');
if ($tree === '' || !is_dir($tree)) {
    bmr_fail('No such folder.', 2);
}
$manifestPath = $tree . '/' . BMR_MANIFEST;

if (!$check) {
    $manifest = bmr_manifest_for($tree, bmr_generated_at());
    if (file_put_contents($manifestPath, bmr_manifest_json($manifest)) === false) {
        bmr_fail('Could not write ' . $manifestPath . '.');
    }
    fwrite(STDOUT, 'Wrote ' . BMR_MANIFEST . ': version ' . $manifest['version'] . ', ' . count($manifest['files']) . ' files, generated at ' . $manifest['generated_at'] . ".\n");
    exit(0);
}

$current = is_file($manifestPath) ? (string)file_get_contents($manifestPath) : '';
$recorded = $current !== '' ? json_decode($current, true) : null;
if (!is_array($recorded)) {
    fwrite(STDOUT, 'FAIL ' . BMR_MANIFEST . " is missing or is not JSON.\n");
    exit(1);
}
$generatedAt = (string)($recorded['generated_at'] ?? '');
$expected = bmr_manifest_for($tree, $generatedAt);
$problems = [];
if (!bmr_generated_at_valid($generatedAt)) {
    $problems[] = 'generated_at "' . $generatedAt . '" is not in the one format, such as 2026-11-30T16:33:57.574199+00:00';
}
if (($recorded['name'] ?? null) !== $expected['name']) {
    $problems[] = 'name is ' . json_encode($recorded['name'] ?? null) . ', not "' . $expected['name'] . '"';
}
if (($recorded['version'] ?? null) !== $expected['version']) {
    $problems[] = 'version is ' . json_encode($recorded['version'] ?? null) . '; VERSION holds ' . $expected['version'];
}
$recordedFiles = [];
foreach (is_array($recorded['files'] ?? null) ? $recorded['files'] : [] as $entry) {
    $recordedFiles[(string)($entry['path'] ?? '')] = (string)($entry['sha256'] ?? '');
}
$expectedFiles = array_column($expected['files'], 'sha256', 'path');
$lists = [
    'not listed' => array_keys(array_diff_key($expectedFiles, $recordedFiles)),
    'listed but not packaged' => array_keys(array_diff_key($recordedFiles, $expectedFiles)),
    'listed with another SHA-256' => array_keys(array_filter($expectedFiles, static fn(string $hash, string $path): bool => isset($recordedFiles[$path]) && $recordedFiles[$path] !== $hash, ARRAY_FILTER_USE_BOTH)),
];
foreach ($lists as $what => $paths) {
    if ($paths !== []) {
        $problems[] = count($paths) . ' ' . (count($paths) === 1 ? 'file' : 'files') . ' ' . $what . ":\n      " . implode("\n      ", array_slice($paths, 0, 25)) . (count($paths) > 25 ? "\n      and " . (count($paths) - 25) . ' more' : '');
    }
}
if ($problems === [] && $current !== bmr_manifest_json($expected)) {
    $problems[] = 'the entries match, but the text is not as manifest.php writes it (order, indentation, escaping, or final newline)';
}

if ($problems !== []) {
    fwrite(STDOUT, 'FAIL ' . BMR_MANIFEST . " does not match the tree " . $tree . ":\n  - " . implode("\n  - ", $problems) . "\nRun php scripts/release/manifest.php to write it.\n");
    exit(1);
}
fwrite(STDOUT, 'PASS ' . BMR_MANIFEST . ' matches the tree: version ' . $expected['version'] . ', ' . count($expected['files']) . " files.\n");
exit(0);
