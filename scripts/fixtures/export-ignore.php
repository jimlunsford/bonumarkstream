<?php
/**
 * The repository-only paths: the paths .gitattributes marks export-ignore.
 *
 * .gitattributes is the one list of them. git archive leaves those paths out
 * of every release ZIP, so they are never part of a release package or of
 * its manifest. A release package has no .gitattributes, since the file
 * export-ignores itself.
 *
 * Only the three forms .gitattributes uses are read: an anchored file, such
 * as "/CLAUDE.md export-ignore"; an anchored folder, such as
 * "/.github/ export-ignore", which leaves out everything in it; and an
 * anchored file pattern with * in its last part only, such as
 * "/scripts/*-test.php export-ignore", where * stands for any characters
 * but a slash, as git reads it. Any other line that names export-ignore
 * (another pattern, an unanchored path, a negation) is refused, so this
 * list never means something git archive does not.
 *
 * CLI only: it is loaded by scripts/release/ and the package tests.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

/**
 * The paths $tree's .gitattributes export-ignores, relative to $tree, in the
 * order written; a folder ends with a slash, and a pattern holds *. Null
 * when $tree has no .gitattributes, as in a release package.
 *
 * @return list<string>|null
 */
function bm_export_ignored_paths(string $tree): ?array
{
    $file = rtrim($tree, '/') . '/.gitattributes';
    if (!is_file($file)) {
        return null;
    }
    return bm_export_ignored_paths_in((string)file_get_contents($file));
}

/**
 * The export-ignored paths that .gitattributes text names.
 *
 * @return list<string>
 * @throws RuntimeException for an export-ignore line of another form
 */
function bm_export_ignored_paths_in(string $attributes): array
{
    $paths = [];
    foreach (preg_split('/\R/', $attributes) ?: [] as $index => $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        $parts = preg_split('/\s+/', $line) ?: [];
        $pattern = (string)array_shift($parts);
        $named = array_values(array_filter($parts, static fn(string $attribute): bool => preg_match('/^[-!]?export-ignore(=|$)/', $attribute) === 1));
        if ($named === []) {
            continue;
        }
        $where = '.gitattributes line ' . ($index + 1) . ': ' . $line;
        if ($named !== ['export-ignore']) {
            throw new RuntimeException($where . ' (only a plain export-ignore is read)');
        }
        // An anchored literal path: /name or /folder/name, a folder with a
        // trailing slash; or an anchored file pattern, /folder/*-name.ext,
        // with * in its last part only. No other pattern characters, no **,
        // which git reads otherwise, and no . or .. segments.
        if ((preg_match('#^/((?:[A-Za-z0-9_.-]+/)*[A-Za-z0-9_.-]+/?)$#D', $pattern, $match) !== 1
                && preg_match('#^/((?:[A-Za-z0-9_.-]+/)*[A-Za-z0-9_.*-]*\*[A-Za-z0-9_.*-]*)$#D', $pattern, $match) !== 1)
            || preg_match('#(^|/)\.{1,2}(/|$)#', $match[1]) === 1 || str_contains($match[1], '**')) {
            throw new RuntimeException($where . ' (only an anchored file such as /CLAUDE.md, folder such as /.github/, or file pattern such as /scripts/*-test.php is read)');
        }
        $paths[] = $match[1];
    }
    return $paths;
}

/**
 * Whether $relative is, or is inside, one of $paths (from
 * bm_export_ignored_paths()). A pattern matches a path, or a folder the path
 * is inside, as git archive leaves out a folder a pattern matches.
 */
function bm_export_ignored(string $relative, array $paths): bool
{
    $relative = ltrim(str_replace('\\', '/', $relative), '/');
    foreach ($paths as $path) {
        if (str_contains($path, '*')) {
            $regex = '#^' . str_replace('\\*', '[^/]*', preg_quote($path, '#')) . '(/|$)#D';
            if (preg_match($regex, $relative) === 1) {
                return true;
            }
        } elseif (str_ends_with($path, '/') ? str_starts_with($relative, $path) : $relative === $path) {
            return true;
        }
    }
    return false;
}

/**
 * Whether $tree holds $path, one of bm_export_ignored_paths(): the file or
 * folder it names, or for a pattern at least one file or folder it matches.
 */
function bm_export_ignored_present(string $tree, string $path): bool
{
    $tree = rtrim($tree, '/');
    if (!str_contains($path, '*')) {
        return file_exists($tree . '/' . rtrim($path, '/'));
    }
    $folder = str_contains($path, '/') ? substr($path, 0, (int)strrpos($path, '/')) : '';
    $directory = $folder === '' ? $tree : $tree . '/' . $folder;
    foreach (is_dir($directory) ? (scandir($directory) ?: []) : [] as $name) {
        if ($name !== '.' && $name !== '..' && bm_export_ignored(($folder === '' ? '' : $folder . '/') . $name, [$path])) {
            return true;
        }
    }
    return false;
}
