<?php
/**
 * Move every version marker to a new version, then write the release manifest.
 *
 *   php scripts/release/bump.php [--dry-run] [--tree TREE] [--ledger FILE] VERSION
 *
 * TREE is this repository unless another folder is named, such as a worktree
 * of an earlier commit. FILE is the ledger of delivered builds, TREE's
 * BUILDS.json unless another file is named.
 *
 * VERSION must be greater than the last version in the ledger and than
 * TREE's VERSION, and no delivered build may have it: a number that was
 * delivered keeps its bytes forever.
 *
 * The markers are the lines that state the current version. Every one must
 * name TREE's VERSION before anything is written, so a marker that drifted
 * stops the bump instead of being skipped:
 *
 *   VERSION and _bonumark_stream/VERSION
 *   _bonumark_stream/PACKAGE.json        "version"
 *   _bonumark_stream/config.sample.php   'version'
 *   _bonumark_stream/app/functions.php   'version' in the default config
 *   sw.js                                the service worker's cache name
 *   docs/API.md                          "version" in the status examples
 *   docs/openapi/bonumark-stream-api.json info.version
 *   README.md                            the "Current version" line under
 *                                        "## Status", and the release line
 *                                        ("v0.8.x is the current development
 *                                        line") when it changes
 *   docs/INSTALL.md                      the development build line
 *   docs/REMOTE-POSTING.md               "Current status in v...", and any
 *                                        "version" in its examples
 *   docs/UPGRADING.md                    the "## v... development build"
 *                                        heading and the headings in its
 *                                        section
 *   SECURITY.md                          the supported versions table, when
 *                                        the release line changes: the new
 *                                        line is supported and the old one
 *                                        becomes an upgrade source only
 *
 * Then it writes _bonumark_stream/RELEASE-MANIFEST.json, as
 * scripts/release/manifest.php does.
 *
 * The write-ups stay manual: the two CHANGELOG.md entries, the build notes in
 * docs/releases/, README.md's "Current development build" line under
 * "## Status", the text under the UPGRADING.md heading, and PACKAGE.json's
 * name and description of the build. The bump lists the ones still to
 * write. They change packaged files, so write the manifest again after
 * them.
 *
 * --dry-run prints every change and writes nothing.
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

const BMR_BUMP_USAGE = 'Usage: php scripts/release/bump.php [--dry-run] [--tree TREE] [--ledger FILE] VERSION';

$dryRun = false;
$tree = '';
$ledgerPath = '';
$new = '';
$arguments = array_slice($argv, 1);
while ($arguments !== []) {
    $argument = (string)array_shift($arguments);
    if ($argument === '--dry-run') {
        $dryRun = true;
    } elseif ($argument === '--tree' || $argument === '--ledger') {
        $value = (string)array_shift($arguments);
        if ($value === '') {
            bmr_fail(BMR_BUMP_USAGE, 2);
        }
        if ($argument === '--tree') {
            $tree = $value;
        } else {
            $ledgerPath = $value;
        }
    } elseif ($argument === '--help' || $argument === '-h') {
        fwrite(STDOUT, BMR_BUMP_USAGE . "\n");
        exit(0);
    } elseif (str_starts_with($argument, '-') || $new !== '') {
        bmr_fail(BMR_BUMP_USAGE, 2);
    } else {
        $new = $argument;
    }
}
if (!bmr_version_valid($new)) {
    bmr_fail(BMR_BUMP_USAGE . "\nVERSION is MAJOR.MINOR.PATCH, such as 0.8.8.", 2);
}
$tree = $tree === '' ? bmr_root() : (realpath($tree) ?: '');
if ($tree === '' || !is_dir($tree)) {
    bmr_fail('No such folder.', 2);
}
$ledgerPath = $ledgerPath === '' ? $tree . '/' . BMR_LEDGER : $ledgerPath;
$old = bmr_tree_version($tree);

// A number that was delivered keeps its bytes: the new version must be above
// every version in the ledger, and a bump never goes down.
$builds = bmr_ledger_builds($ledgerPath);
$last = bmr_ledger_last_version($builds);
if (in_array($new, array_map(static fn(array $build): string => (string)$build['version'], $builds), true)) {
    bmr_fail('Refused: ' . $new . ' is in the ledger, ' . $ledgerPath . ': a build with that number was delivered. The next version must be greater than ' . $last . '.');
}
if ($last !== '' && bmr_version_compare($new, $last) <= 0) {
    bmr_fail('Refused: ' . $new . ' is not greater than ' . $last . ', the last version in the ledger, ' . $ledgerPath . '.');
}
if (bmr_version_compare($new, $old) <= 0) {
    bmr_fail('Refused: ' . $new . ' is not greater than ' . $old . ', the version in ' . $tree . '/VERSION.');
}

/** The pattern of a version, alone: not part of a longer number. */
function bmr_bump_version_pattern(string $version): string
{
    return '(?<![0-9.])' . preg_quote($version, '/') . '(?![0-9]|\.[0-9])';
}

/**
 * The line markers: [file, what the line holds, pattern, fewest, most]. In a
 * pattern, {v} stands for the version.
 */
$lineMarkers = [
    ['VERSION', 'the version', '/^{v}$/', 1, 1],
    ['_bonumark_stream/VERSION', 'the version', '/^{v}$/', 1, 1],
    ['_bonumark_stream/PACKAGE.json', '"version"', '/^  "version": "{v}",$/', 1, 1],
    ['_bonumark_stream/config.sample.php', "'version'", "/^    'version' => '{v}',$/", 1, 1],
    ['_bonumark_stream/app/functions.php', "'version' in the default config", "/^        'version' => '{v}',$/", 1, 1],
    ['sw.js', 'the cache name', "/^const BMS_CACHE_NAME = 'bonumark-stream-static-v{v}';$/", 1, 1],
    ['docs/API.md', '"version" in a status example', '/^ *"version": "{v}",?$/', 1, null],
    ['docs/openapi/bonumark-stream-api.json', 'info.version', '/^    "version": "{v}",$/', 1, 1],
    ['README.md', 'the "Current version" line', '/^- \*\*Current version:\*\* {v}/', 1, 1],
    ['docs/INSTALL.md', 'the development build line', '/^Bonumark Stream v{v} is /', 1, 1],
    ['docs/REMOTE-POSTING.md', 'the "Current status in" heading', '/^## Current status in v{v}$/', 1, 1],
    ['docs/REMOTE-POSTING.md', '"version" in a status example', '/^ *"version": "{v}",?$/', 0, null],
    ['docs/UPGRADING.md', 'the development build heading', '/^## v{v} development build$/', 1, 1],
];

$texts = [];
$read = static function (string $relative) use ($tree, &$texts): ?string {
    if (!array_key_exists($relative, $texts)) {
        $path = $tree . '/' . $relative;
        $texts[$relative] = is_file($path) ? (string)file_get_contents($path) : null;
    }
    return $texts[$relative];
};

$problems = [];
/** @var array<string,array<int,string>> $changes file => line index => new line */
$changes = [];
$oldPattern = bmr_bump_version_pattern($old);
$anyVersion = '[0-9]+\.[0-9]+\.[0-9]+';

foreach ($lineMarkers as [$relative, $what, $pattern, $fewest, $most]) {
    $text = $read($relative);
    if ($text === null) {
        $problems[] = $relative . ' is missing.';
        continue;
    }
    $lines = explode("\n", $text);
    $exact = str_replace('{v}', $oldPattern, $pattern);
    $found = array_keys(array_filter($lines, static fn(string $line): bool => preg_match($exact, $line) === 1));
    if (count($found) < $fewest || ($most !== null && count($found) > $most)) {
        // Say what the file holds instead, so a drifted marker is easy to find.
        $loose = str_replace('{v}', $anyVersion, $pattern);
        $elsewhere = [];
        foreach ($lines as $index => $line) {
            if (preg_match($loose, $line) === 1 && !in_array($index, $found, true)) {
                $elsewhere[] = 'line ' . ($index + 1) . ': ' . trim($line);
            }
        }
        $problems[] = $relative . ': ' . $what . ' should name ' . $old . ' (VERSION) '
            . ($most === 1 ? 'on one line' : 'on at least ' . $fewest . ' line(s)') . '; found ' . count($found)
            . ($elsewhere !== [] ? '. Another version is on ' . implode('; ', $elsewhere) : '') . '.';
        continue;
    }
    foreach ($found as $index) {
        $changes[$relative][$index] = (string)preg_replace('/' . $oldPattern . '/', $new, $lines[$index]);
    }
}

// The headings in the build's section of docs/UPGRADING.md, such as
// "### Before upgrading to v0.8.7", name the build too.
$upgrading = $read('docs/UPGRADING.md');
if ($upgrading !== null) {
    $lines = explode("\n", $upgrading);
    $start = array_search('## v' . $old . ' development build', $lines, true);
    if ($start !== false) {
        for ($index = $start + 1; $index < count($lines) && !str_starts_with($lines[$index], '## '); $index++) {
            if (str_starts_with($lines[$index], '###') && preg_match('/' . $oldPattern . '/', $lines[$index]) === 1) {
                $changes['docs/UPGRADING.md'][$index] = (string)preg_replace('/' . $oldPattern . '/', $new, $lines[$index]);
            }
        }
    }
}

// The release line: README.md names it, and SECURITY.md supports it. They
// change only when the bump starts a new line, as 0.8.7 to 0.9.0 does.
$oldLine = bmr_version_line($old);
$newLine = bmr_version_line($new);
$readme = $read('README.md');
if ($readme !== null) {
    $lines = explode("\n", $readme);
    $named = [];
    foreach ($lines as $index => $line) {
        if (preg_match('/\bv([0-9]+\.[0-9]+)\.x is the current development line\b/', $line, $match) === 1) {
            $named[$index] = $match[1];
        }
    }
    if (count($named) !== 1 || reset($named) !== $oldLine) {
        $problems[] = 'README.md: "v' . $oldLine . '.x is the current development line" should be on one line; found '
            . ($named === [] ? 'none' : implode(', ', array_map(static fn(string $line, int $index): string => 'v' . $line . '.x on line ' . ($index + 1), $named, array_keys($named)))) . '.';
    } elseif ($newLine !== $oldLine) {
        $index = (int)array_key_first($named);
        $changes['README.md'][$index] = str_replace('v' . $oldLine . '.x is the current development line', 'v' . $newLine . '.x is the current development line', $changes['README.md'][$index] ?? $lines[$index]);
    }
}
$security = $read('SECURITY.md');
if ($security === null) {
    $problems[] = 'SECURITY.md is missing.';
} else {
    $lines = explode("\n", $security);
    $row = static fn(string $line): string => '| ' . $line . '.x | Yes |';
    $supported = array_keys($lines, $row($oldLine), true);
    if (count($supported) !== 1) {
        $problems[] = 'SECURITY.md: the supported versions table should have the row "' . $row($oldLine) . '"; found ' . count($supported) . '.';
    } elseif ($newLine !== $oldLine) {
        $index = $supported[0];
        $changes['SECURITY.md'][$index] = $row($newLine) . "\n" . '| ' . $oldLine . '.x | Upgrade source only |';
    }
}

if ($problems !== []) {
    bmr_fail("Refused: nothing was written. These markers do not name the current version " . $old . ":\n  - " . implode("\n  - ", $problems) . "\nCorrect them first, so that every marker moves together.");
}

// The new text of each file, checked before anything is written.
$newTexts = [];
foreach ($changes as $relative => $changedLines) {
    $lines = explode("\n", (string)$texts[$relative]);
    foreach ($changedLines as $index => $line) {
        $lines[$index] = $line;
    }
    $newTexts[$relative] = implode("\n", $lines);
}
foreach (['_bonumark_stream/PACKAGE.json' => ['version'], 'docs/openapi/bonumark-stream-api.json' => ['info', 'version']] as $relative => $path) {
    $before = json_decode((string)$texts[$relative], true);
    $after = json_decode($newTexts[$relative] ?? '', true);
    $value = $after;
    foreach ($path as $key) {
        $value = is_array($value) ? ($value[$key] ?? null) : null;
    }
    $restored = $after;
    if (is_array($restored)) {
        $cursor = &$restored;
        foreach ($path as $key) {
            $cursor = &$cursor[$key];
        }
        $cursor = $old;
        unset($cursor);
    }
    if (!is_array($before) || $value !== $new || $restored !== $before) {
        bmr_fail('Refused: nothing was written. In ' . $relative . ', the change would not set ' . implode('.', $path) . ' to ' . $new . ' alone.');
    }
}

// The manifest is written last; a file it would leave out stops the bump now.
$packaged = bmr_packaged_files($tree);

fwrite(STDOUT, ($dryRun ? 'Dry run: would move' : 'Moving') . ' every version marker from ' . $old . ' to ' . $new . ' in ' . $tree . ".\n");
ksort($changes, SORT_STRING);
foreach ($changes as $relative => $changedLines) {
    $oldLines = explode("\n", (string)$texts[$relative]);
    ksort($changedLines);
    foreach ($changedLines as $index => $line) {
        fwrite(STDOUT, "\n" . $relative . ':' . ($index + 1) . "\n  - " . $oldLines[$index] . "\n  + " . str_replace("\n", "\n  + ", $line) . "\n");
    }
}

$writeUps = [];
$after = static fn(string $relative): string => $newTexts[$relative] ?? (string)$read($relative);
if (!str_contains($after('CHANGELOG.md'), '## ' . $new . ' - ')) {
    $writeUps[] = 'CHANGELOG.md: the "## ' . $new . ' - <name>" entry.';
}
if (!str_contains($after('_bonumark_stream/CHANGELOG.md'), '## ' . $new . ' - ')) {
    $writeUps[] = '_bonumark_stream/CHANGELOG.md: the "## ' . $new . ' - <name>" entry.';
}
if (!is_file($tree . '/docs/releases/v' . $new . '.md')) {
    $writeUps[] = 'docs/releases/v' . $new . '.md: the build notes, titled "# Bonumark Stream v' . $new . ': <name>". Stage the new file with git add.';
}
if (preg_match('/^- \*\*Current development build:\*\* (.*)$/m', $after('README.md'), $buildLine) !== 1 || !str_contains($buildLine[1], 'v' . $new)) {
    $writeUps[] = 'README.md: the "Current development build" line under "## Status", for v' . $new . '.';
}
if (!str_contains($after('docs/UPGRADING.md'), 'Bonumark Stream v' . $new)) {
    $writeUps[] = 'docs/UPGRADING.md: the text under "## v' . $new . ' development build", which says "Bonumark Stream v' . $new . '".';
}
if (preg_match_all('/^## .*\bafter v' . preg_quote($old, '/') . '\b.*not yet in a build.*$/m', $after('docs/UPGRADING.md'), $pending) > 0) {
    foreach ($pending[0] as $heading) {
        $writeUps[] = 'docs/UPGRADING.md: "' . $heading . '" ships in v' . $new . ': move it into the v' . $new . ' section.';
    }
}
$package = json_decode($after('_bonumark_stream/PACKAGE.json'), true);
$described = array_values(array_intersect(['release', 'release_name', 'title', 'label', 'description'], array_keys(is_array($package) ? $package : [])));
if ($described !== []) {
    $writeUps[] = '_bonumark_stream/PACKAGE.json: ' . implode(', ', $described) . ', for v' . $new . '.';
}
if (bmr_version_line($new) !== $oldLine && explode('.', $new)[0] !== explode('.', $old)[0]) {
    $writeUps[] = 'README.md: the "Pre-1.0" line under "## Status", which says "under active pre-1.0 development", since ' . $new . ' starts a new major version.';
}

if ($dryRun) {
    fwrite(STDOUT, "\nWould write " . BMR_MANIFEST . ': version ' . $new . ', ' . count($packaged) . " files.\n");
} else {
    foreach ($newTexts as $relative => $text) {
        if (file_put_contents($tree . '/' . $relative, $text) === false) {
            bmr_fail('Could not write ' . $tree . '/' . $relative . '. Some markers may already have moved: check git diff.');
        }
    }
    $manifest = bmr_manifest_for($tree, bmr_generated_at());
    if (file_put_contents($tree . '/' . BMR_MANIFEST, bmr_manifest_json($manifest)) === false) {
        bmr_fail('Could not write ' . $tree . '/' . BMR_MANIFEST . '.');
    }
    fwrite(STDOUT, "\nWrote " . BMR_MANIFEST . ': version ' . $manifest['version'] . ', ' . count($manifest['files']) . ' files, generated at ' . $manifest['generated_at'] . ".\n");
}

if ($writeUps !== []) {
    fwrite(STDOUT, "\nStill to write by hand:\n  - " . implode("\n  - ", $writeUps) . "\n"
        . "The write-ups change packaged files: then run php scripts/release/manifest.php again.\n");
}
fwrite(STDOUT, $dryRun ? "\nDry run: nothing was written.\n" : "\nDone.\n");
exit(0);
