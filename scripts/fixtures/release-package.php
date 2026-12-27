<?php
/**
 * Release packages for the upgrade tests: built from a source tree as git
 * archive would, with a manifest of every file, in a temporary folder.
 */
declare(strict_types=1);

require_once __DIR__ . '/export-ignore.php';

/**
 * Build a release package of $source, numbered $version. $extra maps paths to
 * their contents, or to null for a file the package leaves out. Returns the
 * package's folder and its ZIP.
 *
 * @param array<string,?string> $extra
 * @return array{root:string, zip:string}
 */
function btp_release_package(string $source, string $work, string $version, array $extra = []): array
{
    $root = $work . '/package-' . $version . '/bonumark-stream-v' . $version;
    mkdir($root, 0755, true);
    $ignored = bm_export_ignored_paths(dirname(__DIR__, 2)) ?? [];
    $runtime = '#^(?:\.git|media/(?!\.gitkeep$|\.htaccess$)|uploads|_bonumark_stream/(?:config\.php|installed\.lock|setup-key\.php|(?:content|import-staging|imports)(?:/|$)|(?:data|tmp|backups)/(?!\.gitkeep$)))|\.log$|^sessions(?:/|$)#';
    $files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS), static function (SplFileInfo $file) use ($source, $ignored, $runtime): bool {
        $relative = substr($file->getPathname(), strlen($source) + 1);
        return !$file->isLink() && preg_match($runtime, $relative) !== 1 && !bm_export_ignored($relative . ($file->isDir() ? '/' : ''), $ignored) && !bm_export_ignored($relative, $ignored);
    }));
    foreach ($files as $file) {
        $target = $root . '/' . substr($file->getPathname(), strlen($source) + 1);
        is_dir(dirname($target)) || mkdir(dirname($target), 0755, true);
        copy($file->getPathname(), $target);
    }
    $package = json_decode((string)file_get_contents($root . '/_bonumark_stream/PACKAGE.json'), true);
    $extra += [
        'VERSION' => $version . "\n",
        '_bonumark_stream/VERSION' => $version . "\n",
        '_bonumark_stream/PACKAGE.json' => json_encode(['version' => $version] + $package, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
        '_bonumark_stream/RELEASE-MANIFEST.json' => null,
    ];
    foreach ($extra as $relative => $contents) {
        if ($contents === null) {
            @unlink($root . '/' . $relative);
            continue;
        }
        is_dir(dirname($root . '/' . $relative)) || mkdir(dirname($root . '/' . $relative), 0755, true);
        file_put_contents($root . '/' . $relative, $contents);
    }
    $listed = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        $listed[] = ['path' => substr($file->getPathname(), strlen($root) + 1), 'sha256' => hash_file('sha256', $file->getPathname())];
    }
    usort($listed, static fn(array $a, array $b): int => strcmp($a['path'], $b['path']));
    file_put_contents($root . '/_bonumark_stream/RELEASE-MANIFEST.json', json_encode(['name' => 'bonumark-stream', 'version' => $version, 'files' => $listed], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

    $path = $work . '/bonumark-stream-v' . $version . '.zip';
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Could not build the release package.');
    }
    foreach (array_merge(array_column($listed, 'path'), ['_bonumark_stream/RELEASE-MANIFEST.json']) as $relative) {
        $zip->addFile($root . '/' . $relative, 'bonumark-stream-v' . $version . '/' . $relative);
    }
    $zip->close();
    return ['root' => $root, 'zip' => $path];
}
