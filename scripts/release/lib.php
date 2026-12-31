<?php
/**
 * Shared code of the release tools in scripts/release/.
 *
 * These tools stay in the repository: .gitattributes export-ignores
 * scripts/release/, so they are never part of a release package. They load
 * scripts/fixtures/export-ignore.php, the one reader of the repository-only
 * paths, which the package tests also use.
 *
 * CLI only.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
    }
    exit('CLI only.');
}

require_once dirname(__DIR__) . '/fixtures/export-ignore.php';

const BMR_PACKAGE_NAME = 'bonumark-stream';
const BMR_MANIFEST = '_bonumark_stream/RELEASE-MANIFEST.json';
/** The files whose change prepares a package: CI runs the strict release steps for it. */
const BMR_STRICT_FILES = ['VERSION', BMR_MANIFEST];
const BMR_LEDGER = 'BUILDS.json';

/** The repository these tools belong to. */
function bmr_root(): string
{
    return dirname(__DIR__, 2);
}

/** Print $message to standard error and exit with $code. */
function bmr_fail(string $message, int $code = 1): never
{
    fwrite(STDERR, rtrim($message) . "\n");
    exit($code);
}

/**
 * Run a command without a shell.
 *
 * @param list<string> $command
 * @return array{0:int,1:string,2:string} exit code, standard output, standard error
 */
function bmr_run(array $command, ?string $cwd = null, ?string $stdin = null): array
{
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if (!is_resource($process)) {
        return [127, '', 'Could not start ' . $command[0]];
    }
    if ($stdin !== null) {
        fwrite($pipes[0], $stdin);
    }
    fclose($pipes[0]);
    $stdout = (string)stream_get_contents($pipes[1]);
    $stderr = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $stdout, $stderr];
}

/**
 * Run git in $tree; exit with git's message when it fails.
 *
 * @param list<string> $arguments
 */
function bmr_git(string $tree, array $arguments, ?string $stdin = null): string
{
    [$code, $stdout, $stderr] = bmr_run(array_merge(['git', '-C', $tree], $arguments), null, $stdin);
    if ($code !== 0) {
        bmr_fail('git ' . implode(' ', $arguments) . ' failed in ' . $tree . ":\n" . trim($stderr));
    }
    return $stdout;
}

/** Whether $tree is the top folder of a Git checkout (a clone or a worktree). */
function bmr_is_git_checkout(string $tree): bool
{
    if (!file_exists($tree . '/.git')) {
        return false;
    }
    [$code, $stdout] = bmr_run(['git', '-C', $tree, 'rev-parse', '--show-toplevel']);
    return $code === 0 && realpath(trim($stdout)) === realpath($tree);
}

/**
 * Let the Git repository $tree read the objects of the Git checkout
 * $source, as git clone --shared does, without copying them: build.sh in
 * $tree then finds a commit $source holds, such as the build commit of the
 * last delivered build, which it rebuilds first. Returns whether $source is
 * a Git checkout whose objects $tree can now read.
 */
function bmr_share_objects(string $tree, string $source): bool
{
    if ($source === '' || !bmr_is_git_checkout($source)) {
        return false;
    }
    $objects = trim(bmr_git($source, ['rev-parse', '--git-path', 'objects']));
    $objects = (string)realpath(str_starts_with($objects, '/') ? $objects : $source . '/' . $objects);
    $alternates = trim(bmr_git($tree, ['rev-parse', '--git-path', 'objects/info/alternates']));
    $alternates = str_starts_with($alternates, '/') ? $alternates : $tree . '/' . $alternates;
    if ($objects === '' || !is_dir(dirname($alternates))) {
        return false;
    }
    return file_put_contents($alternates, $objects . "\n", FILE_APPEND) !== false;
}

/** A temporary folder that is removed when the process exits. */
function bmr_temp_dir(string $label): string
{
    $path = sys_get_temp_dir() . '/bms-release-' . $label . '-' . bin2hex(random_bytes(6));
    if (!mkdir($path, 0700, true)) {
        bmr_fail('Could not create a temporary folder in ' . sys_get_temp_dir() . '.');
    }
    register_shutdown_function(static function () use ($path): void {
        bmr_remove_tree($path);
    });
    return $path;
}

function bmr_remove_tree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        @unlink($path);
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $item) {
        $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($path);
}

/**
 * The files a release package of $tree holds, relative and sorted byte by
 * byte, without the release manifest itself.
 *
 * In a Git checkout they are the files git archive packages from the index,
 * which is what the next commit packages: tracked files, staged changes
 * included, without the export-ignored paths. A file that is not tracked and
 * not ignored stops the tool, since it would be left out. The reader of
 * .gitattributes in scripts/fixtures/export-ignore.php must agree with git.
 *
 * Elsewhere, such as in an extracted release package, they are every file
 * in the folder without the paths its .gitattributes, if any, export-ignores.
 *
 * @return list<string>
 */
function bmr_packaged_files(string $tree): array
{
    $tree = rtrim($tree, '/');
    try {
        $ignored = bm_export_ignored_paths($tree) ?? [];
    } catch (RuntimeException $e) {
        bmr_fail('Cannot read the repository-only paths: ' . $e->getMessage());
    }

    if (bmr_is_git_checkout($tree)) {
        $files = bmr_git_archive_files($tree, trim(bmr_git($tree, ['write-tree'])));

        $untracked = array_values(array_filter(
            explode("\0", bmr_git($tree, ['ls-files', '-z', '--others', '--exclude-standard'])),
            static fn(string $path): bool => $path !== '' && !bm_export_ignored($path, $ignored)
        ));
        if ($untracked !== []) {
            bmr_fail("These files are not tracked, so a package built from the next commit would leave them out. Add them with git add, or remove them:\n  " . implode("\n  ", array_slice($untracked, 0, 40)));
        }

        $tracked = array_values(array_filter(
            explode("\0", bmr_git($tree, ['ls-files', '-z', '--cached'])),
            static fn(string $path): bool => $path !== '' && $path !== BMR_MANIFEST && !bm_export_ignored($path, $ignored)
        ));
        sort($tracked, SORT_STRING);
        if ($tracked !== $files) {
            $differences = array_merge(
                array_map(static fn(string $path): string => 'git archive leaves out ' . $path, array_diff($tracked, $files)),
                array_map(static fn(string $path): string => 'git archive packages ' . $path, array_diff($files, $tracked))
            );
            bmr_fail("The .gitattributes reader in scripts/fixtures/export-ignore.php and git archive disagree:\n  " . implode("\n  ", array_slice($differences, 0, 40)));
        }
    } else {
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($tree, FilesystemIterator::SKIP_DOTS),
                static fn(SplFileInfo $item): bool => !($item->getFilename() === '.git' && $item->getPath() === $tree)
            ),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($iterator as $item) {
            $relative = substr($item->getPathname(), strlen($tree) + 1);
            if ($item->isLink()) {
                bmr_fail('A package holds no symbolic links: ' . $relative);
            }
            if ($item->isFile() && $relative !== BMR_MANIFEST && !bm_export_ignored($relative, $ignored)) {
                $files[] = $relative;
            }
        }
        sort($files, SORT_STRING);
    }

    foreach ($files as $relative) {
        $path = $tree . '/' . $relative;
        if (is_link($path) || !is_file($path)) {
            bmr_fail('A packaged file is missing or is not a regular file: ' . $relative);
        }
    }
    return $files;
}

/**
 * The files git archive packages from $treeish in the Git checkout $tree,
 * without the release manifest, sorted.
 *
 * @return list<string>
 */
function bmr_git_archive_files(string $tree, string $treeish): array
{
    $zipPath = bmr_temp_dir('list') . '/list.zip';
    bmr_git($tree, ['archive', '--format=zip', '-0', '-o', $zipPath, $treeish]);
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        bmr_fail('Could not read the archive git made of ' . $treeish . '.');
    }
    $files = [];
    for ($index = 0; $index < $zip->numFiles; $index++) {
        $name = (string)$zip->getNameIndex($index);
        $zip->getExternalAttributesIndex($index, $system, $attributes);
        if (str_ends_with($name, '/')) {
            continue;
        }
        if ((($attributes >> 16) & 0170000) === 0120000) {
            bmr_fail('A package holds no symbolic links: ' . $name);
        }
        if ($name !== BMR_MANIFEST) {
            $files[] = $name;
        }
    }
    $zip->close();
    sort($files, SORT_STRING);
    return $files;
}

/**
 * The full id of the commit $revision names in the Git checkout $tree, or ''
 * when it names none here. With $fetch, a commit that is not here is fetched
 * from origin first, alone and without history, as CI fetches the commits it
 * compares. An empty revision, or the all-zero one GitHub gives a push that
 * creates a branch, names none.
 */
function bmr_resolve_commit(string $tree, string $revision, bool $fetch = false): string
{
    $revision = trim($revision);
    if ($revision === '' || str_starts_with($revision, '-') || preg_match('/^0+$/D', $revision) === 1) {
        return '';
    }
    [$code, $stdout] = bmr_run(['git', '-C', $tree, 'rev-parse', '--verify', '--quiet', $revision . '^{commit}']);
    if ($code === 0) {
        return trim($stdout);
    }
    if (!$fetch) {
        return '';
    }
    [$code] = bmr_run(['git', '-C', $tree, 'fetch', '--no-tags', '--quiet', '--depth=1', 'origin', $revision]);
    if ($code !== 0) {
        return '';
    }
    [$code, $stdout] = bmr_run(['git', '-C', $tree, 'rev-parse', '--verify', '--quiet', 'FETCH_HEAD^{commit}']);
    return $code === 0 ? trim($stdout) : '';
}

/** The text of $path in $commit, or null when the commit has no such file. */
function bmr_file_at(string $tree, string $commit, string $path): ?string
{
    [$code] = bmr_run(['git', '-C', $tree, 'cat-file', '-e', $commit . ':' . $path]);
    if ($code !== 0) {
        return null;
    }
    return bmr_git($tree, ['cat-file', 'blob', $commit . ':' . $path]);
}

/**
 * What a commit's release package holds, without building it: each file
 * git archive packages from the commit, the manifest included, with its
 * mode and blob id. Two commits whose packages hold the same files give the
 * same array.
 *
 * @return array<string,string> path => "mode blob"
 */
function bmr_commit_package(string $tree, string $commit): array
{
    $packaged = array_flip(bmr_git_archive_files($tree, $commit));
    $packaged[BMR_MANIFEST] = true;
    $package = [];
    foreach (explode("\0", bmr_git($tree, ['ls-tree', '-r', '-z', '--full-tree', $commit])) as $line) {
        if ($line === '' || !str_contains($line, "\t")) {
            continue;
        }
        [$meta, $path] = explode("\t", $line, 2);
        $parts = explode(' ', $meta);
        if (isset($packaged[$path])) {
            $package[$path] = $parts[0] . ' ' . ($parts[2] ?? '');
        }
    }
    ksort($package, SORT_STRING);
    return $package;
}

/** The paths where two packages from bmr_commit_package() differ, sorted. */
function bmr_package_differences(array $a, array $b): array
{
    $paths = [];
    foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $path) {
        if (($a[$path] ?? null) !== ($b[$path] ?? null)) {
            $paths[] = (string)$path;
        }
    }
    sort($paths, SORT_STRING);
    return $paths;
}

/**
 * Build $commit of the Git checkout $tree with scripts/release/build.sh
 * into $output, or into a temporary folder that is removed when the process
 * exits. build.sh first rebuilds the last delivered build in BUILDS.json;
 * with $fetch, it fetches that build's commit from origin when $tree does
 * not hold it. rebuilt is the line that names that build.
 *
 * @return array{ok:bool,error:string,zip:string,name:string,version:string,sha256:string,size:int,rebuilt:string}
 */
function bmr_build(string $tree, string $commit, ?string $output = null, bool $fetch = false): array
{
    $result = ['ok' => false, 'error' => '', 'zip' => '', 'name' => '', 'version' => '', 'sha256' => '', 'size' => 0, 'rebuilt' => ''];
    [$code, $stdout, $stderr] = bmr_run(array_merge(['bash', bmr_root() . '/scripts/release/build.sh', '-C', $tree], $fetch ? ['--fetch'] : [], [$commit, $output ?? bmr_temp_dir('build')]));
    $fields = [];
    foreach (explode("\n", $stdout) as $line) {
        if (preg_match('/^(Commit|Version|ZIP|SHA-256|Size|Rebuilt first):\s+(.+)$/', $line, $match) === 1) {
            $fields[$match[1]] = trim($match[2]);
        }
    }
    if ($code !== 0 || !isset($fields['ZIP'], $fields['SHA-256'], $fields['Size'], $fields['Version'])) {
        $result['error'] = trim($stderr . "\n" . $stdout);
        return $result;
    }
    return [
        'ok' => true,
        'error' => '',
        'zip' => $fields['ZIP'],
        'name' => basename($fields['ZIP']),
        'version' => $fields['Version'],
        'sha256' => $fields['SHA-256'],
        'size' => (int)$fields['Size'],
        'rebuilt' => $fields['Rebuilt first'] ?? '',
    ];
}

/** The version in $tree's VERSION file. */
function bmr_tree_version(string $tree): string
{
    $version = trim((string)@file_get_contents(rtrim($tree, '/') . '/VERSION'));
    if (!bmr_version_valid($version)) {
        bmr_fail('VERSION in ' . $tree . ' does not hold a version such as 1.2.3.');
    }
    return $version;
}

/** MAJOR.MINOR.PATCH, numbers without leading zeros. */
function bmr_version_valid(string $version): bool
{
    return preg_match('/^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$/D', $version) === 1;
}

/** Below zero when $a comes before $b, zero when they are the same, above zero after. */
function bmr_version_compare(string $a, string $b): int
{
    return version_compare($a, $b);
}

/** The release line of a version: 0.8.7 is on the 0.8 line. */
function bmr_version_line(string $version): string
{
    return implode('.', array_slice(explode('.', $version), 0, 2));
}

/**
 * The builds the ledger of delivered builds records, in its order. Exits
 * when the file is missing or is not a ledger.
 *
 * @return list<array<string,mixed>>
 */
function bmr_ledger_builds(string $path): array
{
    if (!is_file($path)) {
        bmr_fail('The ledger of delivered builds, ' . $path . ', is missing.');
    }
    $ledger = json_decode((string)file_get_contents($path), true);
    if (!is_array($ledger) || !is_array($ledger['builds'] ?? null) || !array_is_list($ledger['builds'])) {
        bmr_fail($path . ' is not a ledger of delivered builds: it has no "builds" list.');
    }
    foreach ($ledger['builds'] as $index => $build) {
        if (!is_array($build) || !bmr_version_valid((string)($build['version'] ?? ''))) {
            bmr_fail($path . ': build ' . ($index + 1) . ' has no version such as 1.2.3.');
        }
    }
    return $ledger['builds'];
}

/** The highest version the ledger records, or '' when it records none. */
function bmr_ledger_last_version(array $builds): string
{
    $last = '';
    foreach ($builds as $build) {
        if ($last === '' || bmr_version_compare((string)$build['version'], $last) > 0) {
            $last = (string)$build['version'];
        }
    }
    return $last;
}

/**
 * The version of a test package or a rehearsal of $tree, a version no
 * delivered build has: the next patch version after the ledger's last
 * build, or after the tree's own version where that is later.
 */
function bmr_next_patch_version(string $tree): string
{
    $last = bmr_ledger_last_version(bmr_ledger_builds($tree . '/' . BMR_LEDGER));
    $current = bmr_tree_version($tree);
    [$major, $minor, $patch] = array_map('intval', explode('.', bmr_version_compare($current, $last) > 0 ? $current : $last));
    return $major . '.' . $minor . '.' . ($patch + 1);
}

/**
 * The time a manifest is generated, in its one format: UTC with
 * microseconds, as 2026-11-30T16:33:57.574199+00:00.
 */
function bmr_generated_at(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.uP');
}

function bmr_generated_at_valid(string $value): bool
{
    if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}\+00:00$/D', $value) !== 1) {
        return false;
    }
    $time = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.uP', $value);
    return $time !== false && $time->format('Y-m-d\TH:i:s.uP') === $value;
}

/**
 * The release manifest of $tree: every packaged file with its SHA-256.
 *
 * @return array{name:string,version:string,generated_at:string,files:list<array{path:string,sha256:string}>}
 */
function bmr_manifest_for(string $tree, string $generatedAt): array
{
    $tree = rtrim($tree, '/');
    $files = [];
    foreach (bmr_packaged_files($tree) as $relative) {
        $files[] = ['path' => $relative, 'sha256' => (string)hash_file('sha256', $tree . '/' . $relative)];
    }
    return ['name' => BMR_PACKAGE_NAME, 'version' => bmr_tree_version($tree), 'generated_at' => $generatedAt, 'files' => $files];
}

/**
 * The manifest's text: JSON indented by two spaces, slashes unescaped,
 * other characters as JSON escapes them, and a final newline.
 */
function bmr_manifest_json(array $manifest): string
{
    $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    // JSON_PRETTY_PRINT indents by four spaces. A string value never holds a
    // raw line break, so every run of spaces that starts a line is indentation.
    $json = (string)preg_replace_callback('/^( +)/m', static fn(array $match): string => str_repeat(' ', intdiv(strlen($match[1]), 2)), $json);
    return $json . "\n";
}
