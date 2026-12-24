<?php
/**
 * Build the release package of a commit, and the test tree CI runs the
 * tests in.
 *
 *   php scripts/release/test-tree.php [--tree CHECKOUT] [--commit REVISION] [--fetch] [--github-env FILE] PACKAGE_FOLDER TEST_TREE
 *
 * The package is what scripts/release/build.sh makes of the commit, HEAD
 * unless --commit names another: the ZIP, built twice and compared, in
 * PACKAGE_FOLDER, and extracted with unzip into PACKAGE_FOLDER/extracted/,
 * where it holds its one folder, bonumark-stream-vVERSION/. That folder is
 * the package as an owner unpacks it, and nothing in it is changed.
 *
 * The test tree is a copy of the extracted package with the repository-only
 * files added: every file of the commit that the commit's .gitattributes
 * export-ignores, as scripts/fixtures/export-ignore.php reads it, with its
 * bytes and mode in the commit. Those are the tests and their fixtures, the
 * release tools, the workflow, and the other files that stay in the
 * repository. Every application file the tests run is then the package's
 * own, and each test runs from where it runs in a checkout. The test tree
 * must hold exactly the files of the commit: a repository-only file the
 * package holds, or a file of the commit that is neither packaged nor
 * repository-only, stops the tool.
 *
 * build.sh first rebuilds the last delivered build in BUILDS.json, and
 * builds nothing unless that has the bytes the ledger records. --fetch lets
 * it fetch that build's commit from origin, alone and without history,
 * where CHECKOUT does not hold it, as in CI's shallow checkouts. An origin
 * that does not give it is asked again before the build gives up.
 *
 * CHECKOUT is this repository unless another is named. PACKAGE_FOLDER and
 * TEST_TREE must be outside it, and TEST_TREE must not exist yet or be an
 * empty folder. A build that fails leaves no folder behind: the tool
 * removes PACKAGE_FOLDER if it made it.
 *
 * It prints the package's name, SHA-256, size and number of ZIP entries,
 * and how many files the package holds and the test tree adds. With
 * --github-env, or in GitHub Actions where GITHUB_ENV names the file, it
 * writes BMS_PACKAGE_NAME, BMS_PACKAGE_ZIP, BMS_PACKAGE_ROOT and
 * BMS_TEST_TREE, each a full path except the name, for the steps that
 * follow.
 *
 * Exit codes: 0 built, 1 failed, 2 usage.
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

const BMR_TEST_TREE_USAGE = 'Usage: php scripts/release/test-tree.php [--tree CHECKOUT] [--commit REVISION] [--fetch] [--github-env FILE] PACKAGE_FOLDER TEST_TREE';

$tree = bmr_root();
$revision = 'HEAD';
$githubEnv = (string)getenv('GITHUB_ENV');
$folders = [];
$fetch = false;
$arguments = array_slice($argv, 1);
while ($arguments !== []) {
    $argument = (string)array_shift($arguments);
    if ($argument === '--fetch') {
        $fetch = true;
    } elseif (in_array($argument, ['--tree', '--commit', '--github-env'], true)) {
        $value = (string)array_shift($arguments);
        if ($value === '') {
            bmr_fail(BMR_TEST_TREE_USAGE, 2);
        }
        match ($argument) {
            '--tree' => $tree = rtrim($value, '/'),
            '--commit' => $revision = $value,
            default => $githubEnv = $value,
        };
    } elseif ($argument === '' || str_starts_with($argument, '-')) {
        bmr_fail(BMR_TEST_TREE_USAGE, 2);
    } else {
        $folders[] = rtrim($argument, '/');
    }
}
if (count($folders) !== 2) {
    bmr_fail(BMR_TEST_TREE_USAGE, 2);
}
[$packageFolder, $testTree] = $folders;
if (!is_dir($tree) || !bmr_is_git_checkout($tree)) {
    bmr_fail($tree . ' is not the top folder of a Git checkout.', 2);
}
$commit = bmr_resolve_commit($tree, $revision);
if ($commit === '') {
    bmr_fail('No such commit in ' . $tree . ': ' . $revision, 2);
}

/** $path as a full path, whether or not it exists yet. */
function bmr_test_tree_full_path(string $path): string
{
    $path = str_starts_with($path, '/') ? $path : getcwd() . '/' . $path;
    $parts = [];
    foreach (explode('/', $path) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        $part === '..' ? array_pop($parts) : $parts[] = $part;
    }
    $full = '/' . implode('/', $parts);
    // Resolve the longest part that exists, so a folder reached through a
    // symbolic link is compared by where it is.
    $existing = $full;
    $rest = '';
    while ($existing !== '/' && !file_exists($existing)) {
        $rest = '/' . basename($existing) . $rest;
        $existing = dirname($existing);
    }
    return rtrim((string)realpath($existing), '/') . $rest;
}

$repositoryTop = (string)realpath($tree);
$packageFolder = bmr_test_tree_full_path($packageFolder);
$testTree = bmr_test_tree_full_path($testTree);
foreach (['PACKAGE_FOLDER' => $packageFolder, 'TEST_TREE' => $testTree] as $label => $folder) {
    if ($folder === $repositoryTop || str_starts_with($folder . '/', $repositoryTop . '/')) {
        bmr_fail($label . ' ' . $folder . ' is inside the repository. Use a folder outside it, so nothing built is ever committed.', 2);
    }
}
if ($testTree === $packageFolder || str_starts_with($testTree . '/', $packageFolder . '/') || str_starts_with($packageFolder . '/', $testTree . '/')) {
    bmr_fail('PACKAGE_FOLDER and TEST_TREE must be apart, neither inside the other.', 2);
}
if (file_exists($testTree) && (!is_dir($testTree) || array_diff(scandir($testTree) ?: [], ['.', '..']) !== [])) {
    bmr_fail('TEST_TREE ' . $testTree . ' already holds files. Name a new or empty folder.', 2);
}
// The first folder of PACKAGE_FOLDER's path that is not there yet. A build
// that fails removes it, with the folders this run made in it, so it leaves
// no folder behind; a folder that was there before stays.
$madeFolder = '';
for ($folder = $packageFolder; $folder !== '/' && !file_exists($folder); $folder = dirname($folder)) {
    $madeFolder = $folder;
}
$failBuild = static function (string $message) use ($madeFolder): never {
    if ($madeFolder !== '') {
        bmr_remove_tree($madeFolder);
    }
    bmr_fail($message);
};
if (!is_dir($packageFolder) && !@mkdir($packageFolder, 0755, true)) {
    $failBuild('Could not create ' . $packageFolder . '.');
}

// The package: build.sh builds the ZIP twice from the commit, and the two
// must be identical. unzip extracts it as an owner would, with its modes.
$built = bmr_build($tree, $commit, $packageFolder, $fetch);
if (!$built['ok']) {
    $failBuild("build.sh could not build " . $commit . ":\n" . $built['error']);
}
$zip = new ZipArchive();
if ($zip->open($built['zip']) !== true) {
    bmr_fail('Could not read ' . $built['zip'] . '.');
}
$entries = $zip->numFiles;
$zip->close();
$extracted = $packageFolder . '/extracted';
if (file_exists($extracted)) {
    bmr_remove_tree($extracted);
}
mkdir($extracted, 0755, true);
[$code, , $stderr] = bmr_run(['unzip', '-q', $built['zip'], '-d', $extracted]);
if ($code !== 0) {
    bmr_fail('unzip could not extract ' . $built['zip'] . ":\n" . trim($stderr));
}
$extractedTop = array_values(array_diff(scandir($extracted) ?: [], ['.', '..']));
$name = substr($built['name'], 0, -strlen('.zip'));
if ($extractedTop !== [$name] || !is_dir($extracted . '/' . $name)) {
    bmr_fail('The package must hold one folder, ' . $name . '/, and nothing beside it; it holds: ' . implode(', ', $extractedTop));
}
$packageRoot = $extracted . '/' . $name;

/**
 * Every file under $root, relative and sorted.
 *
 * @return list<string>
 */
function bmr_test_tree_files(string $root): array
{
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $item) {
        $relative = substr($item->getPathname(), strlen($root) + 1);
        if ($item->isLink()) {
            bmr_fail('A package holds no symbolic links: ' . $relative);
        }
        $files[] = $relative;
    }
    sort($files, SORT_STRING);
    return $files;
}

// The test tree: a copy of the package, modes kept.
$packaged = bmr_test_tree_files($packageRoot);
if (!is_dir($testTree) && !mkdir($testTree, 0755, true)) {
    bmr_fail('Could not create ' . $testTree . '.');
}
foreach ($packaged as $relative) {
    $target = $testTree . '/' . $relative;
    if (!is_dir(dirname($target))) {
        mkdir(dirname($target), 0755, true);
    }
    if (!copy($packageRoot . '/' . $relative, $target)) {
        bmr_fail('Could not copy ' . $relative . ' into the test tree.');
    }
    chmod($target, fileperms($packageRoot . '/' . $relative) & 0777);
}

// The repository-only files of the commit, as the commit's .gitattributes
// names them, with their bytes and modes in the commit.
$attributes = bmr_file_at($tree, $commit, '.gitattributes');
try {
    $ignored = $attributes === null ? [] : bm_export_ignored_paths_in($attributes);
} catch (RuntimeException $e) {
    bmr_fail('Cannot read the repository-only paths of ' . $commit . ': ' . $e->getMessage());
}
$committed = [];
$added = 0;
$packagedSet = array_flip($packaged);
foreach (explode("\0", bmr_git($tree, ['ls-tree', '-r', '-z', '--full-tree', $commit])) as $line) {
    if ($line === '' || !str_contains($line, "\t")) {
        continue;
    }
    [$meta, $relative] = explode("\t", $line, 2);
    [$mode, $type, $object] = explode(' ', $meta);
    if ($type !== 'blob') {
        continue;
    }
    $committed[] = $relative;
    if (!bm_export_ignored($relative, $ignored)) {
        continue;
    }
    if (isset($packagedSet[$relative])) {
        bmr_fail('The package holds ' . $relative . ', which .gitattributes export-ignores.');
    }
    if ($mode === '120000') {
        bmr_fail('A repository-only file of the test tree is a symbolic link: ' . $relative);
    }
    $target = $testTree . '/' . $relative;
    if (!is_dir(dirname($target))) {
        mkdir(dirname($target), 0755, true);
    }
    if (file_put_contents($target, bmr_git($tree, ['cat-file', 'blob', $object])) === false) {
        bmr_fail('Could not write ' . $relative . ' into the test tree.');
    }
    chmod($target, $mode === '100755' ? 0755 : 0644);
    $added++;
}
sort($committed, SORT_STRING);

// The package and the repository-only files together are the commit.
$inTree = bmr_test_tree_files($testTree);
if ($inTree !== $committed) {
    $differences = array_merge(
        array_map(static fn(string $path): string => 'the commit has ' . $path . ', which is neither packaged nor repository-only', array_diff($committed, $inTree)),
        array_map(static fn(string $path): string => 'the package has ' . $path . ', which the commit does not', array_diff($inTree, $committed))
    );
    bmr_fail("The package and the repository-only files are not the commit:\n  " . implode("\n  ", array_slice($differences, 0, 40)));
}

fwrite(STDOUT, 'Commit:    ' . $commit . "\n"
    . 'Package:   ' . $built['zip'] . "\n"
    . 'SHA-256:   ' . $built['sha256'] . "\n"
    . 'Size:      ' . $built['size'] . ' bytes, ' . $entries . " ZIP entries\n"
    . 'Extracted: ' . $packageRoot . ', ' . count($packaged) . " files\n"
    . 'Test tree: ' . $testTree . ', the package and ' . $added . " repository-only files: every file of the commit\n"
    . 'Rebuilt first: ' . $built['rebuilt'] . "\n");

if ($githubEnv !== '') {
    $lines = 'BMS_PACKAGE_NAME=' . $name . "\nBMS_PACKAGE_ZIP=" . $built['zip'] . "\nBMS_PACKAGE_ROOT=" . $packageRoot . "\nBMS_TEST_TREE=" . $testTree . "\n";
    if (file_put_contents($githubEnv, $lines, FILE_APPEND) === false) {
        bmr_fail('Could not write ' . $githubEnv . '.');
    }
}
exit(0);
