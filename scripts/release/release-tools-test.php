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

/**
 * A Git repository holding a copy of this tree, committed once. Unless
 * $shared is false, it reads the Git objects of this checkout, or of the one
 * BMS_SOURCE_CHECKOUT names when this tree is not a checkout, as CI's test
 * tree is not: build.sh finds there the build commit of the last delivered
 * build, which it rebuilds first.
 */
function rtt_fixture(string $label, bool $shared = true): string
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
    if ($shared) {
        bmr_share_objects($tree, bmr_is_git_checkout($root) ? $root : (string)getenv('BMS_SOURCE_CHECKOUT'));
    }
    rtt_git($tree, ['add', '-A']);
    rtt_git($tree, ['commit', '-q', '-m', 'Fixture']);
    return $tree;
}

/**
 * Write a ledger that records these versions, and, as the real one does, the
 * latest public release of this tree's ledger, which bump.php names in the
 * docs when it moves from a build prepared as a release that never went out.
 */
function rtt_ledger(string $path, array $versions): string
{
    $builds = array_map(static fn(string $version): array => ['version' => $version], $versions);
    foreach (array_reverse(bmr_ledger_builds(bmr_root() . '/' . BMR_LEDGER)) as $build) {
        if (in_array('GitHub release v' . $build['version'], (array)($build['delivered_to'] ?? []), true) && !in_array((string)$build['version'], $versions, true)) {
            array_unshift($builds, ['version' => (string)$build['version'], 'delivered_to' => ['GitHub release v' . $build['version']]]);
            break;
        }
    }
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
$readmeWriteUp = 'README.md: the "Current development build" line under "## Status", for v' . $patch . '.';
// A tree prepared as a public release has no "Current development build"
// line; the checks of that line give it one.
if (preg_match('/^- \*\*Current development build:\*\* /m', (string)file_get_contents($tree . '/README.md')) !== 1) {
    file_put_contents($tree . '/README.md', (string)preg_replace('/^(?=- \*\*Current version:\*\* )/m',
        '- **Current development build:** v' . $version . ', a build. Its [release notes](docs/releases/v' . $version . '.md).' . "\n", (string)file_get_contents($tree . '/README.md'), 1));
    rtt_git($tree, ['commit', '-q', '-am', 'A development build line']);
}
rtt_check(str_contains($output, "Still to write by hand:\n") && str_contains($output, '  - ' . $readmeWriteUp . "\n"),
    'bump.php --dry-run lists the README\'s "Current development build" line as still to write', $output);

// The README's "Current development build" line is a write-up: once it names
// the new build, the bump no longer lists it.
$readmeBefore = (string)file_get_contents($tree . '/README.md');
$readmeAfter = (string)preg_replace_callback('/^- \*\*Current development build:\*\* .*$/m',
    static fn(array $line): string => str_replace('v' . $version, 'v' . $patch, $line[0]), $readmeBefore, -1, $buildLines);
rtt_check($buildLines === 1 && $readmeAfter !== $readmeBefore, 'The README has one "Current development build" line, naming v' . $version);
file_put_contents($tree . '/README.md', $readmeAfter);
[$code, $output] = rtt_tool('bump.php', ['--dry-run', '--tree', $tree, '--ledger', $ledger, $patch]);
rtt_check($code === 0 && !str_contains($output, $readmeWriteUp), 'bump.php --dry-run does not list the README\'s "Current development build" line once it names v' . $patch, $output);
file_put_contents($tree . '/README.md', (string)preg_replace('/^- \*\*Current development build:\*\* .*\R/m', '', $readmeBefore));
[$code, $output] = rtt_tool('bump.php', ['--dry-run', '--tree', $tree, '--ledger', $ledger, $patch]);
rtt_check($code === 0 && str_contains($output, $readmeWriteUp), 'bump.php --dry-run lists the README\'s "Current development build" line when the README has none', $output);
rtt_git($tree, ['checkout', '-q', '--', 'README.md']);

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
    'README.md current version' => preg_match('/^- \*\*Current version:\*\* ' . preg_quote($patch, '/') . '(?![0-9]|\.[0-9])/m', $read('README.md')) === 1,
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
// This one's ledger is written as it is: rtt_ledger() adds the latest public
// release, which can be the tree's own version, and that is refused first.
file_put_contents($work . '/behind.json', json_encode(['builds' => [['version' => '0.1.0']]]) . "\n");
$refused(['--tree', $tree, '--ledger', $work . '/behind.json', $version], 'bump.php refuses the version VERSION already holds', 'is not greater than ' . $version . ', the version in');
$refused(['--tree', $tree, '--ledger', $work . '/none.json', $patch], 'bump.php refuses to run without a ledger', 'is missing');
file_put_contents($tree . '/README.md', str_replace('- **Current version:** ' . $version, '- **Current version:** 0.1.0', $read('README.md')));
$refused(['--tree', $tree, '--ledger', $ledger, $patch], 'bump.php refuses, writing nothing, when a marker names another version', 'README.md: the "Current version" line should name ' . $version . ' (VERSION) on one line; found 0. Another version is on line ');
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
$preOneWriteUp = 'README.md: the "Pre-1.0" line under "## Status", which says "under active pre-1.0 development"';
rtt_check(!str_contains($output, $preOneWriteUp), 'bump.php ' . $minor . ' does not list the README\'s "Pre-1.0" line, since the major version stays', $output);
$major = ((int)explode('.', $version)[0] + 1) . '.0.0';
[$code, $output] = rtt_tool('bump.php', ['--dry-run', '--tree', $tree, '--ledger', $ledger, $major]);
rtt_check($code === 0 && str_contains($output, '  - ' . $preOneWriteUp . ', since ' . $major . ' starts a new major version.'),
    'bump.php ' . $major . ' lists the README\'s "Pre-1.0" line as still to write', $output);

// ---------------------------------------------------------------------------
// Work 96: a build that is to be the public release, and the build after it.
// ---------------------------------------------------------------------------
$w96Tree = rtt_fixture('public');
$w96Public = rtt_next($version, 'patch');
$w96Next = rtt_next($w96Public, 'patch');
$w96Day = 'January 5, 2027';
$w96Read = static fn(string $relative): string => (string)@file_get_contents($w96Tree . '/' . $relative);
$w96Readmetest = static function () use ($w96Tree): array {
    [$code, $stdout, $stderr] = bmr_run([PHP_BINARY, $w96Tree . '/scripts/readme-test.php'], $w96Tree);
    return [$code, $stdout . $stderr];
};
$w96Ledgerof = static function (array $entries) use ($w96Tree): void {
    file_put_contents($w96Tree . '/BUILDS.json', json_encode(['builds' => $entries], JSON_PRETTY_PRINT) . "\n");
};
$w96Builds = json_decode($w96Read('BUILDS.json'), true)['builds'];
$w96Released = '';
foreach ($w96Builds as $build) {
    if (in_array('GitHub release v' . $build['version'], (array)($build['delivered_to'] ?? []), true)
        && ($w96Released === '' || bmr_version_compare((string)$build['version'], $w96Released) > 0)) {
        $w96Released = (string)$build['version'];
    }
}
$w96Heading = static fn(string $of, string $kind): bool => preg_match('/^## v' . preg_quote($of, '/') . ' ' . $kind . '$/m', $w96Read('docs/UPGRADING.md')) === 1;
$hadOld = $w96Heading($version, '(?:development build|public release)');

foreach (['2027-13-01', '2027-1-5', 'January 5, 2027', ''] as $notADay) {
    [$code, $output] = rtt_tool('bump.php', ['--tree', $w96Tree, '--public', $notADay, $w96Public]);
    rtt_check($code === 2 && rtt_changed($w96Tree) === [], 'bump.php --public refuses "' . $notADay . '" as a date', $output);
}
[$code, $output] = rtt_tool('bump.php', ['--tree', $w96Tree, '--public', '2027-01-05', $w96Public]);
rtt_check($code === 0, 'bump.php --public 2027-01-05 ' . $w96Public . ' succeeds', $output);
rtt_check(preg_match_all('/^- \*\*Latest public release:\*\* v' . preg_quote($w96Public, '/') . ', published ' . preg_quote($w96Day, '/') . '\. /m', $w96Read('README.md')) === 1
    && preg_match('/^- \*\*Current development build:\*\* /m', $w96Read('README.md')) !== 1,
    'It names v' . $w96Public . ' as the latest public release in README.md, with the date, and drops the development build line');
rtt_check(preg_match_all('/^Bonumark Stream v[0-9.]+ is /m', $w96Read('docs/INSTALL.md')) === 1
    && str_contains($w96Read('docs/INSTALL.md'), 'Bonumark Stream v' . $w96Public . ' is the current public release, published ' . $w96Day . '.'),
    'INSTALL.md opens with one line, about the release');
rtt_check($hadOld && $w96Heading($w96Public, 'public release') && !$w96Heading($version, '(?:development build|public release)') === ($w96Released !== $version),
    'UPGRADING.md has the heading "## v' . $w96Public . ' public release"' . ($w96Released === $version ? ', above the released v' . $version . '\'s, which stays' : ', in place of v' . $version . '\'s'));
rtt_check(str_contains($output, '"**Publicly released ' . $w96Day . '.**"') && !str_contains($output, 'README.md: the "Current development build" line'),
    'It lists the "Publicly released" line for the release notes, and no development build line', $output);
[$code, $output] = $w96Readmetest();
rtt_check($code !== 0, 'The README test fails while the release notes do not say when v' . $w96Public . ' is released', $output);
file_put_contents($w96Tree . '/docs/releases/v' . $w96Public . '.md', '# Bonumark Stream v' . $w96Public . ": Stand-in\n\n**Publicly released " . $w96Day . ".**\n");
$w96Guide = (string)preg_replace('/^## v' . preg_quote($w96Public, '/') . ' public release\R/m', '$0' . "\nBonumark Stream v" . $w96Public . " is a stand-in.\n", $w96Read('docs/UPGRADING.md'), 1);
file_put_contents($w96Tree . '/docs/UPGRADING.md', $w96Guide);
[$code, $output] = $w96Readmetest();
rtt_check($code === 0, 'The README test passes on the prepared release, before BUILDS.json records its GitHub release', $output);
rtt_git($w96Tree, ['add', '-A']);
rtt_git($w96Tree, ['commit', '-q', '-m', 'Prepared as the public release']);
$w96Unknown = str_replace('- **Latest public release:** v' . $w96Public . ',', '- **Latest public release:** v' . $w96Next . ',', $w96Read('README.md'));
file_put_contents($w96Tree . '/README.md', $w96Unknown);
[$code, $output] = $w96Readmetest();
rtt_check($code !== 0, 'The README test still fails a README that names a release neither the ledger nor the notes know', $output);
rtt_git($w96Tree, ['checkout', '-q', '--', 'README.md']);

// The build after a release that was never published takes back its lines.
[$code, $output] = rtt_tool('bump.php', ['--tree', $w96Tree, $w96Next]);
rtt_check($code === 0, 'bump.php ' . $w96Next . ' succeeds after a release the ledger does not record', $output);
rtt_check($w96Heading($w96Next, 'development build') && !$w96Heading($w96Public, 'public release')
    && str_contains($w96Read('README.md'), '- **Latest public release:** v' . $w96Released . ', published ')
    && str_contains($w96Read('docs/INSTALL.md'), 'Bonumark Stream v' . $w96Next . ' is a separate, unreleased development build')
    && str_contains($w96Read('docs/INSTALL.md'), 'Bonumark Stream v' . $w96Released . ' is the current public release, published ')
    && str_contains($output, 'docs/releases/v' . $w96Public . '.md says "Publicly released"'),
    'Its lines name v' . $w96Released . ' as the public release again, and it names the notes line to remove', $output);
rtt_git($w96Tree, ['checkout', '-q', '--', '.']);

// The build after a published release leaves the release's section as it is.
$w96Ledgerof(array_merge($w96Builds, [['version' => $w96Public, 'delivered_to' => ['GitHub release v' . $w96Public]]]));
rtt_git($w96Tree, ['commit', '-q', '-am', 'Released']);
[$code, $output] = $w96Readmetest();
rtt_check($code === 0, 'The README test passes once BUILDS.json records the GitHub release', $output);
$w96Section = static fn(string $of, string $kind): string => preg_match('/^## v' . preg_quote($of, '/') . ' ' . $kind . '\R.*?(?=^## |\z)/ms', (string)@file_get_contents($w96Tree . '/docs/UPGRADING.md'), $match) === 1 ? $match[0] : '';
$w96Before = $w96Section($w96Public, 'public release');
[$code, $output] = rtt_tool('bump.php', ['--tree', $w96Tree, $w96Next]);
rtt_check($code === 0, 'bump.php ' . $w96Next . ' succeeds after a published release', $output);
rtt_check($w96Before !== '' && $w96Section($w96Public, 'public release') === $w96Before && $w96Heading($w96Next, 'development build')
    && strpos($w96Read('docs/UPGRADING.md'), '## v' . $w96Next . ' development build') < strpos($w96Read('docs/UPGRADING.md'), '## v' . $w96Public . ' public release')
    && str_contains($w96Read('docs/INSTALL.md'), 'Bonumark Stream v' . $w96Next . ' is a separate, unreleased development build')
    && str_contains($w96Read('docs/INSTALL.md'), 'Bonumark Stream v' . $w96Public . ' is the current public release, published ' . $w96Day . '.')
    && str_contains($w96Read('README.md'), '- **Latest public release:** v' . $w96Public . ', published ' . $w96Day . '.')
    && str_contains($output, 'README.md: the "Current development build" line'),
    'It gives v' . $w96Next . ' a heading above the release\'s section, which is unchanged, and names v' . $w96Public . ' as public', $output);
[$code, $output] = rtt_tool('manifest.php', ['--check', $w96Tree]);
rtt_check($code === 0, 'The manifest it wrote matches the files', $output);

// The strict rehearsal runs from a prepared and from a published release.
foreach ([false, true] as $published) {
    $w96Repository = rtt_fixture('rehearse-public');
    [$code, $output] = rtt_tool('bump.php', ['--tree', $w96Repository, '--public', '2027-01-05', $w96Public]);
    file_put_contents($w96Repository . '/docs/releases/v' . $w96Public . '.md', '# Bonumark Stream v' . $w96Public . ": Stand-in\n\n**Publicly released " . $w96Day . ".**\n");
    file_put_contents($w96Repository . '/docs/UPGRADING.md', (string)preg_replace('/^## v' . preg_quote($w96Public, '/') . ' public release\R/m', '$0' . "\nBonumark Stream v" . $w96Public . " is a stand-in.\n", (string)file_get_contents($w96Repository . '/docs/UPGRADING.md'), 1));
    foreach (['CHANGELOG.md', '_bonumark_stream/CHANGELOG.md'] as $changelog) {
        file_put_contents($w96Repository . '/' . $changelog, '## ' . $w96Public . " - Stand-in\n\n" . (string)file_get_contents($w96Repository . '/' . $changelog));
    }
    rtt_git($w96Repository, ['add', '-A']);
    if ($published) {
        file_put_contents($w96Repository . '/BUILDS.json', json_encode(['builds' => array_merge($w96Builds, [['version' => $w96Public, 'delivered_to' => ['GitHub release v' . $w96Public]]])], JSON_PRETTY_PRINT) . "\n");
    }
    rtt_git($w96Repository, ['commit', '-q', '-am', 'Prepared']);
    [$code, $stdout, $stderr] = bmr_run(['env', '-u', 'GITHUB_ACTIONS', '-u', 'GITHUB_ENV', PHP_BINARY, bmr_root() . '/scripts/release/rehearse.php', '--tree', $w96Repository], $w96Repository);
    [$testCode, $testOut, $testErr] = bmr_run([PHP_BINARY, $w96Repository . '/scripts/readme-test.php'], $w96Repository);
    rtt_check($code === 0 && $testCode === 0, 'rehearse.php runs from a release that is ' . ($published ? 'published' : 'prepared') . ', and the README test passes on its commit', $stdout . $stderr . $testOut . $testErr);
}

// ---------------------------------------------------------------------------
// Item 3: scripts/release/build.sh
// ---------------------------------------------------------------------------
/** Run build.sh; returns its exit code and everything it printed. */
function rtt_build(array $arguments): array
{
    [$code, $stdout, $stderr] = bmr_run(array_merge(['bash', bmr_root() . '/scripts/release/build.sh'], $arguments));
    return [$code, $stdout . $stderr];
}

// Work 68: before it builds, build.sh rebuilds the last delivered build,
// the last build in BUILDS.json with a build commit, from that commit, and
// refuses to build unless it has the SHA-256 and size BUILDS.json records.
$lastDelivered = [];
foreach (bmr_ledger_builds(bmr_root() . '/' . BMR_LEDGER) as $build) {
    if (is_string($build['build_commit'] ?? null) && $build['build_commit'] !== '') {
        $lastDelivered = $build;
    }
}
$rebuiltFirst = 'Rebuilt first: v' . ($lastDelivered['version'] ?? '?') . ', the last delivered build, from ' . ($lastDelivered['build_commit'] ?? '?') . ', with the SHA-256 and size BUILDS.json records.';
$repository = rtt_fixture('build');
[$code] = bmr_run(['git', '-C', $repository, 'cat-file', '-e', ($lastDelivered['build_commit'] ?? '') . '^{commit}']);
rtt_check($lastDelivered !== [] && $code === 0, 'The build commit of the last delivered build, v' . ($lastDelivered['version'] ?? '?') . ', is in this checkout, for the fixtures to rebuild',
    'Fetch it here with: git fetch --depth=1 origin ' . ($lastDelivered['build_commit'] ?? '') . '. In a test tree, BMS_SOURCE_CHECKOUT names the checkout that holds it.');
if ($lastDelivered === [] || $code !== 0) {
    // Every build below would refuse.
    fwrite(STDOUT, "\nRelease tools test: stopped, since build.sh cannot build without that commit. {$passes} passed, {$failures} failed.\n");
    exit(1);
}
$commit = trim(rtt_git($repository, ['rev-parse', 'HEAD']));
$out = bmr_temp_dir('test-build-out');
$zipName = 'bonumark-stream-v' . $version . '.zip';
[$code, $output] = rtt_build(['-C', $repository, $commit, $out]);
$zipPath = $out . '/' . $zipName;
$digest = is_file($zipPath) ? (string)hash_file('sha256', $zipPath) : '';
rtt_check($code === 0 && $digest !== '' && str_contains($output, 'SHA-256: ' . $digest) && str_contains($output, 'Size:    ' . filesize($zipPath) . ' bytes')
    && str_contains($output, 'Commit:  ' . $commit) && str_contains($output, 'the two ZIPs are identical'),
    'build.sh builds ' . $zipName . ' twice from the commit and prints its commit, SHA-256 and size', $output);
rtt_check($code === 0 && str_contains($output, $rebuiltFirst),
    'build.sh first rebuilds the last delivered build, v' . ($lastDelivered['version'] ?? '?') . ', from its build commit to the SHA-256 and size BUILDS.json records, and says so', $output);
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
// Work 95: a ZIP holds each file's time as the clock of the machine shows it,
// so build.sh has git write it in UTC, whatever the machine's time zone.
foreach (['America/Indianapolis', 'Asia/Kathmandu'] as $zone) {
    $zoneOut = bmr_temp_dir('test-build-zone');
    [$code, $stdout, $stderr] = bmr_run(['env', 'TZ=' . $zone, 'bash', bmr_root() . '/scripts/release/build.sh', '-C', $repository, $commit, $zoneOut]);
    rtt_check($code === 0 && str_contains($stdout, $rebuiltFirst) && (string)@hash_file('sha256', $zoneOut . '/' . $zipName) === $digest,
        'On a machine whose clock is on ' . $zone . ', build.sh rebuilds the last delivered build to its bytes, and the ZIP is the same as in UTC', 'exit ' . $code . ': ' . $stdout . $stderr);
}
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

// A git that compresses differently, as one built with another zlib library
// does: this one adds -1, the fastest compression, to every git archive.
$otherGit = bmr_temp_dir('test-build-other-git');
[, $realGit] = bmr_run(['bash', '-c', 'command -v git']);
file_put_contents($otherGit . '/git', "#!/usr/bin/env bash\narguments=()\nfor argument in \"\$@\"; do\n  arguments+=(\"\$argument\")\n"
    . "  if [ \"\$argument\" = archive ]; then arguments+=(-1); fi\ndone\nexec " . escapeshellarg(trim($realGit)) . " \"\${arguments[@]}\"\n");
chmod($otherGit . '/git', 0755);
$otherPath = 'PATH=' . $otherGit . ':' . (string)getenv('PATH');
[, $otherBytes] = bmr_run(['env', $otherPath, 'git', '-C', $repository, 'archive', '--format=zip', '--prefix=bonumark-stream-v' . ($lastDelivered['version'] ?? '') . '/', (string)($lastDelivered['build_commit'] ?? 'HEAD')]);
rtt_check(hash('sha256', $otherBytes) !== ($lastDelivered['sha256'] ?? '') && strlen($otherBytes) > 0,
    'That git makes other bytes of the last delivered build than BUILDS.json records');
$otherOut = bmr_temp_dir('test-build-other-git-out') . '/new';
[$code, $stdout, $stderr] = bmr_run(['env', $otherPath, 'bash', bmr_root() . '/scripts/release/build.sh', '-C', $repository, $commit, $otherOut]);
rtt_check($code === 1 && str_contains($stdout . $stderr, 'does not make the bytes of the last delivered build, v' . ($lastDelivered['version'] ?? '?')) && !file_exists($otherOut) && rtt_changed($repository) === [],
    'build.sh with that git refuses to build, makes no ZIP and no output folder, and changes nothing in the repository', 'exit ' . $code . ': ' . $stdout . $stderr);

// The build commit of the last delivered build is not in the repository.
$alone = rtt_fixture('build-alone', false);
$aloneOut = bmr_temp_dir('test-build-alone-out') . '/new';
[$code, $output] = rtt_build(['-C', $alone, 'HEAD', $aloneOut]);
rtt_check($code === 1 && str_contains($output, 'was built from ' . ($lastDelivered['build_commit'] ?? '?') . ', which is not in ') && str_contains($output, '--fetch fetches it from origin') && !file_exists($aloneOut),
    'build.sh refuses to build when the build commit of the last delivered build is not in the repository, names --fetch, and makes no ZIP', 'exit ' . $code . ': ' . $output);
[$code, $output] = rtt_build(['-C', $alone, '--fetch', 'HEAD', $aloneOut]);
rtt_check($code === 1 && str_contains($output, 'and origin did not give it') && !file_exists($aloneOut),
    'build.sh --fetch refuses to build when origin does not give that commit either', 'exit ' . $code . ': ' . $output);
$source = bmr_is_git_checkout(bmr_root()) ? bmr_root() : (string)getenv('BMS_SOURCE_CHECKOUT');
rtt_git($alone, ['remote', 'add', 'origin', $source !== '' ? $source : bmr_root()]);
[$code, $output] = rtt_build(['-C', $alone, '--fetch', 'HEAD', $aloneOut]);
rtt_check($code === 0 && str_contains($output, $rebuiltFirst) && is_file($aloneOut . '/' . $zipName),
    'build.sh --fetch fetches that commit from origin, rebuilds the last delivered build, then builds', 'exit ' . $code . ': ' . $output);
rtt_git($alone, ['rm', '-q', BMR_LEDGER]);
rtt_git($alone, ['commit', '-q', '-m', 'No ledger']);
[$code, $output] = rtt_build(['-C', $alone, 'HEAD~1', bmr_temp_dir('test-build-no-ledger') . '/new']);
rtt_check($code === 1 && str_contains($output, 'holds no BUILDS.json'),
    'build.sh refuses to build when the repository\'s HEAD holds no ' . BMR_LEDGER . ', as it cannot rebuild the last delivered build', 'exit ' . $code . ': ' . $output);

// Work 66D: the builder's git settings cannot change the ZIP's bytes.
$rules = array_values(array_filter(array_map('trim', explode("\n", (string)file_get_contents(bmr_root() . '/.gitattributes'))),
    static fn(string $line): bool => $line !== '' && !str_starts_with($line, '#')));
rtt_check(($rules[0] ?? '') === '* -text -filter -ident', '.gitattributes archives every file as committed: its first rule is * -text -filter -ident', 'First rule: ' . ($rules[0] ?? ''));
// A commit whose .gitattributes has no such rule, as a delivered build's
// has not, built plainly and then with settings that change what git
// archive makes: a global configuration that converts line endings and
// names an attributes file, the same as the system configuration, and a
// personal attributes file in the home folder.
$repository = rtt_fixture('build-settings');
$attributesPath = $repository . '/.gitattributes';
file_put_contents($attributesPath, (string)preg_replace('/\A(?:#[^\n]*\n)*\* -text -filter -ident\n\n/', '', (string)file_get_contents($attributesPath)));
rtt_git($repository, ['commit', '-q', '--allow-empty', '-am', 'A .gitattributes without the rule']);
$commit = trim(rtt_git($repository, ['rev-parse', 'HEAD']));
$settings = bmr_temp_dir('test-build-settings');
file_put_contents($settings . '/attributes', "*.php text eol=crlf\n*.md export-ignore\n");
file_put_contents($settings . '/gitconfig', "[core]\n\tautocrlf = true\n\tattributesFile = " . $settings . "/attributes\n");
mkdir($settings . '/home/.config/git', 0700, true);
file_put_contents($settings . '/home/.config/git/attributes', "*.js text eol=crlf\n");
$global = ['-u', 'XDG_CONFIG_HOME', 'HOME=' . $settings . '/home', 'GIT_CONFIG_GLOBAL=' . $settings . '/gitconfig', 'GIT_CONFIG_SYSTEM=' . $settings . '/gitconfig'];
$personal = ['-u', 'XDG_CONFIG_HOME', '-u', 'GIT_CONFIG_GLOBAL', '-u', 'GIT_CONFIG_SYSTEM', 'HOME=' . $settings . '/home'];
$archive = static function (array $environment) use ($repository, $commit): string {
    [, $bytes] = bmr_run(array_merge(['env'], $environment, ['git', '-C', $repository, 'archive', '--format=zip', $commit]));
    return hash('sha256', $bytes);
};
$plainArchive = $archive(['-u', 'XDG_CONFIG_HOME', '-u', 'GIT_CONFIG_GLOBAL', 'HOME=' . $settings . '/none', 'GIT_CONFIG_NOSYSTEM=1']);
rtt_check($archive($global) !== $plainArchive && $archive($personal) !== $plainArchive, 'Those settings change what git archive makes of the commit on its own');
$built = static function (array $environment, string $label) use ($repository, $commit, $zipName): string {
    $out = bmr_temp_dir('test-build-' . $label);
    [$code, $stdout, $stderr] = bmr_run(array_merge(['env'], $environment, ['bash', bmr_root() . '/scripts/release/build.sh', '-C', $repository, $commit, $out]));
    return $code === 0 && is_file($out . '/' . $zipName) ? (string)hash_file('sha256', $out . '/' . $zipName) : 'exit ' . $code . ': ' . $stdout . $stderr;
};
$plainBuild = $built(['-u', 'XDG_CONFIG_HOME', 'HOME=' . $settings . '/none'], 'plain');
rtt_check(preg_match('/^[0-9a-f]{64}$/', $plainBuild) === 1 && $built($global, 'global') === $plainBuild,
    'build.sh makes the same ZIP whatever the global and system git configuration say', $plainBuild);
rtt_check(preg_match('/^[0-9a-f]{64}$/', $plainBuild) === 1 && $built($personal, 'personal') === $plainBuild,
    'build.sh makes the same ZIP whatever a personal attributes file says', $plainBuild);
$infoAttributes = $repository . '/.git/info/attributes';
@mkdir(dirname($infoAttributes), 0700, true);
file_put_contents($infoAttributes, "*.php text eol=crlf\n");
$refusedOut = bmr_temp_dir('test-build-info-attributes');
[$code, $output] = rtt_build(['-C', $repository, $commit, $refusedOut]);
rtt_check($code === 1 && str_contains($output, 'info/attributes exists') && !is_file($refusedOut . '/' . $zipName),
    'build.sh refuses to build while the repository has info/attributes, and makes no ZIP', $output);
unlink($infoAttributes);

// ---------------------------------------------------------------------------
// Item 4: scripts/release/ledger.php, and the release order it implies:
// the bump commit, the build, then the ledger entry. Each check below runs
// as CI runs it, against the commit a pull request would merge into.
// ---------------------------------------------------------------------------
/** Run ledger.php --check on $repository with these further arguments. */
function rtt_ledger_check(string $repository, array $arguments = []): array
{
    return rtt_tool('ledger.php', array_merge(['--check', '--tree', $repository], $arguments));
}

/** The builds in $repository's BUILDS.json. */
function rtt_ledger_builds(string $repository): array
{
    return json_decode((string)file_get_contents($repository . '/' . BMR_LEDGER), true)['builds'];
}

/** Write $builds to $repository's BUILDS.json as ledger.php writes it. */
function rtt_ledger_write(string $repository, array $builds): void
{
    $about = json_decode((string)file_get_contents($repository . '/' . BMR_LEDGER), true)['about'];
    $json = json_encode(['about' => $about, 'builds' => $builds], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    file_put_contents($repository . '/' . BMR_LEDGER, preg_replace_callback('/^( +)/m', static fn(array $match): string => str_repeat(' ', intdiv(strlen($match[1]), 2)), $json) . "\n");
}

$repository = rtt_fixture('ledger');
$git = static fn(array $arguments): string => trim(rtt_git($repository, $arguments));
$mainCommit = $git(['rev-parse', 'HEAD']);
[$code, $output] = rtt_ledger_check($repository);
rtt_check($code === 0 && str_contains($output, 'PASS'), 'This tree\'s ' . BMR_LEDGER . ' is a ledger, written as ledger.php writes it', $output);
// VERSION may be the ledger's last build, a bump past it whose build is not
// delivered yet, or behind it when a build was delivered from a branch that
// main never merged, as v0.8.6 was. The next build goes past both.
$ledgerVersions = array_column(rtt_ledger_builds($repository), 'version');
$ledgerLast = (string)end($ledgerVersions);
fwrite(STDOUT, '     The ledger\'s last build is ' . $ledgerLast . '; VERSION is ' . $version . ".\n");
$packagedLedger = in_array(BMR_LEDGER, bmr_packaged_files($repository), true);
rtt_check(!$packagedLedger, BMR_LEDGER . ' is repository-only: .gitattributes export-ignores it, so no package holds it');

// Step 1: the bump commit.
$next = rtt_next(bmr_version_compare($version, $ledgerLast) >= 0 ? $version : $ledgerLast, 'patch');
[$code, $output] = rtt_tool('bump.php', ['--tree', $repository, $next]);
rtt_check($code === 0, 'Release order, step 1: bump.php ' . $next . ' moves the markers and writes the manifest', $output);
$git(['commit', '-q', '-am', 'Bump to ' . $next]);
$bumpCommit = $git(['rev-parse', 'HEAD']);
[$code, $output] = rtt_ledger_check($repository, ['--base', $mainCommit, '--strict']);
rtt_check($code === 0 && str_contains($output, 'VERSION changed from ' . $version . ' to ' . $next) && str_contains($output, 'is not in the ledger'),
    'Step 1: the ledger check passes on the bump commit, strict, against the base', $output);
[$code, $output] = rtt_tool('manifest.php', ['--check', $repository]);
rtt_check($code === 0, 'Step 1: manifest.php --check passes on the bump commit', $output);

// Step 2: the build.
$buildOut = bmr_temp_dir('test-ledger-build');
[$code, $output] = rtt_build(['-C', $repository, $bumpCommit, $buildOut]);
$builtZip = $buildOut . '/bonumark-stream-v' . $next . '.zip';
rtt_check($code === 0 && is_file($builtZip) && rtt_changed($repository) === [], 'Release order, step 2: build.sh builds the bump commit and changes nothing in the repository', $output);

// Step 3: the ledger entry, once the ZIP is delivered. Where it is installed
// is private and stays out of the repository: the ledger takes no place but
// a GitHub release, and a refusal does not repeat the place it was given.
$privatePlace = 'install.example.org';
[$code, $output] = rtt_tool('ledger.php', ['--add', $bumpCommit, '--tree', $repository, '--zip', $builtZip, '--to', $privatePlace, '--date', '2026-12-06']);
rtt_check($code === 1 && str_contains($output, 'delivered_to holds something other than a GitHub release') && !str_contains($output, $privatePlace) && rtt_changed($repository) === [],
    'ledger.php --add refuses a place that is not a GitHub release, does not repeat it, and changes nothing', 'exit ' . $code . ': ' . $output);
[$code, $output] = rtt_tool('ledger.php', ['--add', $bumpCommit, '--tree', $repository, '--zip', $builtZip, '--date', '2026-12-06']);
$added = rtt_ledger_builds($repository);
$entry = end($added);
rtt_check($code === 0 && ($entry['version'] ?? '') === $next && ($entry['build_commit'] ?? '') === $bumpCommit && ($entry['sha256'] ?? '') === hash_file('sha256', $builtZip)
    && ($entry['size'] ?? 0) === filesize($builtZip) && ($entry['delivered_to'] ?? null) === [] && rtt_changed($repository) === [BMR_LEDGER],
    'Release order, step 3: ledger.php --add records the delivered ZIP, changing only ' . BMR_LEDGER, $output);
$git(['commit', '-q', '-am', 'Record the ' . $next . ' build']);
$ledgerCommit = $git(['rev-parse', 'HEAD']);
[$code, $output] = rtt_ledger_check($repository, ['--base', $mainCommit, '--strict']);
rtt_check($code === 0 && str_contains($output, 'Reproduced bonumark-stream-v' . $next . '.zip') && str_contains($output, 'holds the same files as bonumark-stream-v' . $next . '.zip'),
    'Step 3: the ledger check passes on the ledger commit, strict, against the base: the entry reproduces, and the package holds the build\'s files', $output);
[$code, $output] = rtt_ledger_check($repository, ['--base', $bumpCommit]);
rtt_check($code === 0, 'Step 3: the ledger check passes against the bump commit too, as a push of the ledger commit alone is checked', $output);
[$code, $output] = rtt_tool('manifest.php', ['--check', $repository]);
rtt_check($code === 0, 'Step 3: manifest.php --check still passes: the ledger is not in the package', $output);
[$code, $output] = rtt_tool('ledger.php', ['--add', $bumpCommit, '--tree', $repository, '--date', '2026-12-06']);
rtt_check($code === 1 && str_contains($output, 'is already in the ledger') && rtt_changed($repository) === [], 'ledger.php --add refuses a version the ledger already holds', $output);
[$code, $output] = rtt_tool('ledger.php', ['--add', $mainCommit, '--tree', $repository, '--zip', $builtZip]);
rtt_check($code === 1 && str_contains($output, 'is not the ZIP build.sh makes') && rtt_changed($repository) === [], 'ledger.php --add refuses a delivered ZIP that is not the build of the commit', $output);

// Step 4: the merge into main, which brings the new VERSION to main, so CI
// takes the strict path there. A pull request is checked as the commit that
// would merge it into main's head, and a push to main against main's previous
// head.
$git(['checkout', '-q', '--detach', $mainCommit]);
$git(['merge', '-q', '--no-ff', '-m', 'Merge the packaging branch', $ledgerCommit]);
[$code, $output] = rtt_ledger_check($repository, ['--base', $mainCommit, '--strict']);
rtt_check($code === 0 && str_contains($output, 'holds the same files as bonumark-stream-v' . $next . '.zip'),
    'Release order, step 4: merged into a main that has not moved since the branch, the strict ledger check passes: main packages the delivered build', $output);
$git(['checkout', '-q', '--detach', $mainCommit]);
file_put_contents($repository . '/docs/THEMING.md', "A change merged into main after the branch.\n", FILE_APPEND);
$git(['commit', '-q', '-am', 'Another change to a packaged file on main']);
$movedMain = $git(['rev-parse', 'HEAD']);
$git(['merge', '-q', '--no-ff', '-m', 'Merge the packaging branch', $ledgerCommit]);
[$code, $output] = rtt_ledger_check($repository, ['--base', $movedMain, '--strict']);
rtt_check($code === 1 && str_contains($output, 'differs from it in 1 files, such as docs/THEMING.md'),
    'Step 4: merged after another change to a packaged file reached main, the strict ledger check fails: main would package other files than the delivered build', 'exit ' . $code . ': ' . $output);
$git(['checkout', '-q', 'main']);

// What the check refuses. Each case starts from the ledger commit.
$refusedCheck = static function (array $arguments, string $label, string $expect) use ($repository): void {
    [$code, $output] = rtt_ledger_check($repository, $arguments);
    rtt_check($code === 1 && str_contains($output, $expect), $label, 'exit ' . $code . ': ' . $output);
};
$reset = static function () use ($repository, $ledgerCommit): void {
    rtt_git($repository, ['reset', '-q', '--hard', $ledgerCommit]);
};
file_put_contents($repository . '/docs/INSTALL.md', "A change after the build.\n", FILE_APPEND);
$git(['commit', '-q', '-am', 'Change a packaged file']);
$refusedCheck(['--base', $mainCommit, '--strict'], 'A strict build of a version in the ledger that would hold other files fails', 'differs from it in 1 files, such as docs/INSTALL.md');
[$code, $output] = rtt_ledger_check($repository, ['--base', $ledgerCommit]);
rtt_check($code === 0, 'Without --strict the same change passes: only the strict path compares a package with its delivered build', $output);
$reset();

$builds = rtt_ledger_builds($repository);
$builds[count($builds) - 2]['sha256'] = str_repeat('0', 64);
rtt_ledger_write($repository, $builds);
$refusedCheck(['--base', $mainCommit], 'Changing an existing entry fails', 'changed: sha256');
$reset();
$builds = rtt_ledger_builds($repository);
array_pop($builds);
rtt_ledger_write($repository, $builds);
$refusedCheck(['--base', $ledgerCommit], 'Removing an entry fails', 'is gone');
$reset();
$release = 'GitHub release v' . $next;
$builds = rtt_ledger_builds($repository);
$builds[count($builds) - 1]['delivered_to'][] = $release;
rtt_ledger_write($repository, $builds);
[$code, $output] = rtt_ledger_check($repository, ['--base', $ledgerCommit]);
rtt_check($code === 0, 'Adding a GitHub release to the end of an entry\'s delivered_to passes', $output);
$released = array_key_first(array_filter(array_slice($builds, 0, -1, true), static fn(array $build): bool => $build['delivered_to'] !== []));
$builds[$released]['delivered_to'] = [];
rtt_ledger_write($repository, $builds);
$refusedCheck(['--base', $ledgerCommit], 'Removing a GitHub release from an entry\'s delivered_to fails', 'delivered_to (a GitHub release may only be added after the others)');
$reset();
$builds = rtt_ledger_builds($repository);
$builds[count($builds) - 1]['delivered_to'][] = $privatePlace;
rtt_ledger_write($repository, $builds);
[$code, $output] = rtt_ledger_check($repository, ['--base', $ledgerCommit]);
rtt_check($code === 1 && str_contains($output, 'delivered_to holds something other than a GitHub release of its version') && !str_contains($output, $privatePlace),
    'A place in delivered_to that is not a GitHub release fails, and the check does not repeat it', 'exit ' . $code . ': ' . $output);
$builds[count($builds) - 1]['delivered_to'] = ['GitHub release v' . $ledgerLast];
rtt_ledger_write($repository, $builds);
$refusedCheck(['--base', $ledgerCommit], 'A GitHub release of another version in delivered_to fails', 'delivered_to holds something other than a GitHub release of its version');
$reset();

[$code, $output] = rtt_tool('ledger.php', ['--add-place', $next, $privatePlace, '--tree', $repository]);
rtt_check($code === 1 && str_contains($output, '--add-place records only a GitHub release') && !str_contains($output, $privatePlace) && rtt_changed($repository) === [],
    'ledger.php --add-place refuses a place that is not a GitHub release, does not repeat it, and changes nothing', 'exit ' . $code . ': ' . $output);
[$code, $output] = rtt_tool('ledger.php', ['--add-place', $next, 'GitHub release v' . $ledgerLast, '--tree', $repository]);
rtt_check($code === 1 && str_contains($output, '--add-place records only a GitHub release') && rtt_changed($repository) === [],
    'ledger.php --add-place refuses a GitHub release of another version', 'exit ' . $code . ': ' . $output);
[$code, $output] = rtt_tool('ledger.php', ['--add-place', $next, $release, '--tree', $repository]);
$builds = rtt_ledger_builds($repository);
rtt_check($code === 0 && end($builds)['delivered_to'] === [$release] && rtt_changed($repository) === [BMR_LEDGER] && rtt_ledger_check($repository, ['--base', $ledgerCommit])[0] === 0,
    'ledger.php --add-place records the GitHub release that carries the ZIP, and the check passes', $output);
[$code, $output] = rtt_tool('ledger.php', ['--add-place', $next, $release, '--tree', $repository]);
rtt_check($code === 1 && str_contains($output, 'is already recorded as delivered to ' . $release), 'ledger.php --add-place refuses a GitHub release it already records', 'exit ' . $code . ': ' . $output);
$reset();
$builds = rtt_ledger_builds($repository);
array_pop($builds);
rtt_ledger_write($repository, $builds);
[$code, $output] = rtt_tool('ledger.php', ['--add', $bumpCommit, '--tree', $repository, '--zip', $builtZip, '--to', $release, '--date', '2026-12-06']);
$builds = rtt_ledger_builds($repository);
rtt_check($code === 0 && end($builds)['delivered_to'] === [$release] && rtt_ledger_check($repository, ['--base', $ledgerCommit])[0] === 0,
    'ledger.php --add --to records a GitHub release that already carries the ZIP', $output);
$reset();

file_put_contents($repository . '/VERSION', $ledgerLast . "\n");
$refusedCheck(['--base', $ledgerCommit], 'A version bump that reuses a number in the ledger fails', 'which the ledger already holds');
file_put_contents($repository . '/VERSION', '0.1.0' . "\n");
$refusedCheck(['--base', $ledgerCommit], 'A version bump to a number not greater than the ledger\'s last fails', 'is not greater than ' . $next);
file_put_contents($repository . '/VERSION', rtt_next($next, 'patch') . "\n");
[$code, $output] = rtt_ledger_check($repository, ['--base', $ledgerCommit]);
rtt_check($code === 0, 'A version bump past the ledger\'s last passes', $output);
$reset();

$builds = rtt_ledger_builds($repository);
$builds[count($builds) - 1]['sha256'] = str_repeat('a', 64);
rtt_ledger_write($repository, $builds);
$refusedCheck(['--base', $bumpCommit], 'A new entry whose build commit does not reproduce its SHA-256 fails', 'build.sh does not reproduce it');
$builds[count($builds) - 1]['sha256'] = hash_file('sha256', $builtZip);
$builds[count($builds) - 1]['build_commit'] = null;
rtt_ledger_write($repository, $builds);
$refusedCheck(['--base', $bumpCommit], 'A new entry without a build commit fails', 'a new entry names the commit build.sh built it from');
$builds[count($builds) - 1]['build_commit'] = $bumpCommit;
$builds[count($builds) - 1]['reused_version'] = true;
rtt_ledger_write($repository, $builds);
$refusedCheck(['--base', $bumpCommit], 'A new entry that marks a reused version fails', 'a new build never reuses a version');
$reset();
file_put_contents($repository . '/' . BMR_LEDGER, str_replace('  "builds"', '    "builds"', (string)file_get_contents($repository . '/' . BMR_LEDGER)));
$refusedCheck([], 'A ledger not written as ledger.php writes it fails', 'is not written as scripts/release/ledger.php writes it');
file_put_contents($repository . '/' . BMR_LEDGER, "{\"builds\": [\n");
$refusedCheck([], 'A ledger that is not JSON fails', 'is not JSON');
$reset();
$builds = rtt_ledger_builds($repository);
$builds[0]['shipped'] = true;
rtt_ledger_write($repository, $builds);
$refusedCheck([], 'An entry with a field the ledger does not have fails', 'has a field the ledger does not have: shipped');
$reset();

// The ledger's creation: a base without BUILDS.json. Entries from before the
// ledger may have no build commit; every entry with one is rebuilt.
$git(['rm', '-q', BMR_LEDGER]);
$git(['commit', '-q', '-m', 'A base without a ledger']);
$noLedger = $git(['rev-parse', 'HEAD']);
$history = ['version' => '0.1.0', 'zip' => 'bonumark-stream-v0.1.0.zip', 'sha256' => str_repeat('b', 64), 'size' => 1000, 'build_commit' => null,
    'date' => '2026-01-01', 'delivered_to' => [], 'proof' => 'A build from before the ledger.'];
file_put_contents($repository . '/' . BMR_LEDGER, rtt_git($repository, ['show', $ledgerCommit . ':' . BMR_LEDGER]));
rtt_ledger_write($repository, [$history, $entry]);
// Committed, as CI checks a commit: build.sh reads the ledger at HEAD.
$git(['add', BMR_LEDGER]);
$git(['commit', '-q', '-m', 'Create the ledger']);
[$code, $output] = rtt_ledger_check($repository, ['--base', $noLedger]);
rtt_check($code === 0 && str_contains($output, 'this change creates it') && str_contains($output, 'Reproduced bonumark-stream-v' . $next . '.zip'),
    'Creating the ledger passes: an older build without a build commit is allowed, and the one with a build commit reproduces', $output);
rtt_ledger_write($repository, [$history, ['sha256' => str_repeat('c', 64)] + $entry]);
$refusedCheck(['--base', $noLedger], 'Creating the ledger with an entry its build commit does not reproduce fails', 'build.sh does not reproduce it');
$git(['reset', '-q', '--hard', $ledgerCommit]);
$refusedCheck(['--base', 'no-such-base'], 'A base that names no commit fails', 'names no commit here');

// ---------------------------------------------------------------------------
// Item 5: scripts/release/strict-path.php, against fixture diffs.
// ---------------------------------------------------------------------------
/**
 * Run strict-path.php on $repository; returns the exit code, what it
 * printed, and what it wrote for the steps that follow.
 */
function rtt_strict_path(string $repository, array $arguments): array
{
    $environment = bmr_temp_dir('test-strict-env') . '/github_env';
    [$code, $output] = rtt_tool('strict-path.php', array_merge(['--tree', $repository, '--github-env', $environment], $arguments));
    return [$code, $output, (string)@file_get_contents($environment)];
}

$repository = rtt_fixture('strict');
$git = static fn(array $arguments): string => trim(rtt_git($repository, $arguments));
$base = $git(['rev-parse', 'HEAD']);
$decides = static function (array $arguments, bool $strict, string $reason, string $label) use ($repository, $base): void {
    [$code, $output, $environment] = rtt_strict_path($repository, $arguments);
    $expected = 'BMS_STRICT=' . ($strict ? '1' : '0') . "\n";
    rtt_check($code === 0 && str_contains($output, $strict ? 'Decision: strict.' : 'Decision: not strict.') && str_contains($output, $reason)
        && str_starts_with($environment, $expected) && str_contains($environment, 'BMS_BASE=' . (in_array('--base', $arguments, true) && preg_match('/^0*$/', (string)$arguments[array_search('--base', $arguments, true) + 1]) !== 1 ? $base : '') . "\n"),
        $label, 'exit ' . $code . ': ' . $output . "\nwrote: " . $environment);
};
file_put_contents($repository . '/docs/INSTALL.md', "A documentation change.\n", FILE_APPEND);
$git(['commit', '-q', '-am', 'Change neither']);
$neither = $git(['rev-parse', 'HEAD']);
$decides(['--base', $base, '--branch', 'work/61-release-tooling'], false, 'VERSION and _bonumark_stream/RELEASE-MANIFEST.json are as in the base',
    'strict-path.php: a change to neither VERSION nor the manifest, on a work branch, is not strict');
$decides(['--base', $base, '--branch', 'release/v' . $next . '-development-build'], true, 'is a release/ branch',
    'strict-path.php: the same change on a release/ branch is strict');
file_put_contents($repository . '/VERSION', $next . "\n");
$git(['commit', '-q', '-am', 'Change VERSION']);
$decides(['--base', $base, '--branch', 'work/62-next'], true, 'VERSION changed from the base',
    'strict-path.php: a change to VERSION is strict on any branch');
$git(['reset', '-q', '--hard', $neither]);
[$code, $output] = rtt_tool('manifest.php', [$repository]);
$git(['commit', '-q', '-am', 'Change the manifest']);
$decides(['--base', $base, '--branch', 'work/62-next'], true, '_bonumark_stream/RELEASE-MANIFEST.json changed from the base',
    'strict-path.php: a change to the release manifest is strict on any branch');
$git(['reset', '-q', '--hard', $neither]);
$decides(['--base', str_repeat('0', 40), '--branch', 'work/62-next'], true, 'names no commit here',
    'strict-path.php: a base that names no commit, such as the zeros of a push that creates a branch, is strict');
$decides(['--base', '', '--branch', 'work/62-next'], true, 'the base (none given) names no commit here',
    'strict-path.php: no base at all is strict');
[$code, $output] = rtt_tool('strict-path.php', ['--tree', $repository, '--base', $base]);
rtt_check($code === 2 && str_contains($output, 'Usage:'), 'strict-path.php without --branch prints its usage', $output);

// ---------------------------------------------------------------------------
// Item 6: scripts/release/delivered-migrations.php. The migrations of the
// newest build in the ledger with a build commit keep their bytes.
// ---------------------------------------------------------------------------
$repository = rtt_fixture('migrations', false);
$git = static fn(array $arguments): string => trim(rtt_git($repository, $arguments));
$delivered = static fn(): array => rtt_tool('delivered-migrations.php', ['--tree', $repository]);
// The fixture holds one commit, not the build commits this tree's ledger names.
[$code, $output] = $delivered();
rtt_check($code === 1 && str_contains($output, 'is not in this repository; --fetch fetches it from origin'),
    'delivered-migrations.php fails when the newest build commit in the ledger is not here', 'exit ' . $code . ': ' . $output);
$buildCommit = $git(['rev-parse', 'HEAD']);
$builds = rtt_ledger_builds($repository);
$builds[] = ['version' => rtt_next(bmr_ledger_last_version($builds), 'patch'), 'zip' => 'bonumark-stream-v' . rtt_next(bmr_ledger_last_version($builds), 'patch') . '.zip',
    'sha256' => str_repeat('d', 64), 'size' => 1, 'build_commit' => $buildCommit, 'date' => '2026-12-07', 'delivered_to' => [], 'proof' => 'A fixture build.'];
rtt_ledger_write($repository, $builds);
$git(['commit', '-q', '-am', 'Record a build of the fixture']);
$recorded = $git(['rev-parse', 'HEAD']);
$migrationCount = count(glob($repository . '/_bonumark_stream/migrations/[0-9][0-9][0-9][0-9]_*.php') ?: []) + count(glob($repository . '/_bonumark_stream/migrations/php/[0-9][0-9][0-9][0-9]_*.php') ?: []);
[$code, $output] = $delivered();
rtt_check($code === 0 && $migrationCount > 0 && str_contains($output, 'each of the ' . $migrationCount . ' migrations of bonumark-stream-v') && str_contains($output, '(' . substr($buildCommit, 0, 12) . ')'),
    'delivered-migrations.php passes when every migration of the newest build is unchanged (' . $migrationCount . ' SQL migrations and PHP steps)', 'exit ' . $code . ': ' . $output);
file_put_contents($repository . '/_bonumark_stream/migrations/0005_pwa_mobile_share.php', "// A change after the build.\n", FILE_APPEND);
[$code, $output] = $delivered();
rtt_check($code === 1 && str_contains($output, '_bonumark_stream/migrations/0005_pwa_mobile_share.php differs') && str_contains($output, 'make the change in a new migration'),
    'delivered-migrations.php fails on a delivered SQL migration that changed, uncommitted or not', 'exit ' . $code . ': ' . $output);
$git(['reset', '-q', '--hard', $recorded]);
$steps = glob($repository . '/_bonumark_stream/migrations/php/[0-9][0-9][0-9][0-9]_*.php') ?: [];
$step = $steps !== [] ? substr($steps[0], strlen($repository) + 1) : '_bonumark_stream/migrations/php/(none)';
if ($steps !== []) {
    file_put_contents($steps[0], "// A change after the build.\n", FILE_APPEND);
    $git(['commit', '-q', '-am', 'Change a delivered PHP step']);
}
[$code, $output] = $delivered();
rtt_check($steps !== [] && $code === 1 && str_contains($output, $step . ' differs'), 'delivered-migrations.php fails on a delivered PHP step that changed', 'exit ' . $code . ': ' . $output);
$git(['reset', '-q', '--hard', $recorded]);
$git(['rm', '-q', '_bonumark_stream/migrations/0029_accounts_sessions_and_limits.php']);
$git(['commit', '-q', '-m', 'Remove a delivered migration']);
[$code, $output] = $delivered();
rtt_check($code === 1 && str_contains($output, '_bonumark_stream/migrations/0029_accounts_sessions_and_limits.php is gone'), 'delivered-migrations.php fails on a delivered migration that was removed', 'exit ' . $code . ': ' . $output);
$git(['reset', '-q', '--hard', $recorded]);
file_put_contents($repository . '/_bonumark_stream/migrations/9999_added_after_the_build.php', "<?php\nreturn ['DO 0'];\n");
file_put_contents($repository . '/_bonumark_stream/migrations/README.md', "A change after the build.\n", FILE_APPEND);
$git(['add', '-A']);
$git(['commit', '-q', '-m', 'Add a migration and change the README']);
[$code, $output] = $delivered();
rtt_check($code === 0 && str_contains($output, 'each of the ' . $migrationCount . ' migrations'), 'delivered-migrations.php passes with a migration added after the build and a changed README', 'exit ' . $code . ': ' . $output);
[$code, $output] = rtt_tool('delivered-migrations.php', ['--tree', $repository, '--bogus']);
rtt_check($code === 2 && str_contains($output, 'Usage:'), 'delivered-migrations.php with an unknown argument prints its usage', $output);

// ---------------------------------------------------------------------------
// Work 62D: scripts/release/test-tree.php, the release package CI builds
// and the test tree its tests run in.
// ---------------------------------------------------------------------------
/**
 * Every file under $root, relative and sorted.
 *
 * @return list<string>
 */
function rtt_files(string $root): array
{
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $item) {
        $files[] = substr($item->getPathname(), strlen($root) + 1);
    }
    sort($files, SORT_STRING);
    return $files;
}

$repository = rtt_fixture('test-tree');
$git = static fn(array $arguments): string => trim(rtt_git($repository, $arguments));
// A repository-only file that is executable in the commit keeps its mode.
$git(['update-index', '--chmod=+x', 'scripts/release/build.sh']);
$git(['commit', '-q', '-m', 'Make build.sh executable']);
$commit = $git(['rev-parse', 'HEAD']);
$committed = array_values(array_filter(explode("\0", $git(['ls-files', '-z']))));
sort($committed, SORT_STRING);
$work = bmr_temp_dir('test-tree-work');
$environment = $work . '/github_env';
[$code, $output] = rtt_tool('test-tree.php', ['--tree', $repository, '--github-env', $environment, $work . '/package', $work . '/tree']);
$name = 'bonumark-stream-v' . $version;
$packageRoot = $work . '/package/extracted/' . $name;
$zip = new ZipArchive();
$entries = $zip->open($work . '/package/' . $name . '.zip') === true ? $zip->numFiles : -1;
rtt_check($code === 0 && $entries > 0 && str_contains($output, 'Commit:    ' . $commit) && str_contains($output, $entries . ' ZIP entries') && is_dir($packageRoot),
    'test-tree.php builds the ZIP of the commit with build.sh, counts its entries, and extracts its one folder', 'exit ' . $code . ': ' . $output);
rtt_check($code === 0 && str_contains($output, $rebuiltFirst), 'test-tree.php names the delivered build build.sh rebuilt first', 'exit ' . $code . ': ' . $output);
$packaged = rtt_files($packageRoot);
$repositoryOnly = array_values(array_filter($committed, static fn(string $path): bool => bm_export_ignored($path, bm_export_ignored_paths($repository) ?? [])));
rtt_check($packaged === array_values(array_diff($committed, $repositoryOnly)) && !in_array('.gitattributes', $packaged, true) && !in_array('CLAUDE.md', $packaged, true),
    'test-tree.php: the extracted package holds the commit\'s files except the repository-only ones (' . count($packaged) . ' files)', implode(', ', array_slice(array_merge(array_diff($packaged, $committed), array_intersect($packaged, $repositoryOnly)), 0, 10)));
rtt_check(rtt_files($work . '/tree') === $committed && $repositoryOnly !== []
    && file_get_contents($work . '/tree/CLAUDE.md') === file_get_contents($repository . '/CLAUDE.md')
    && file_get_contents($work . '/tree/index.php') === file_get_contents($packageRoot . '/index.php'),
    'test-tree.php: the test tree is the package with the ' . count($repositoryOnly) . ' repository-only files added, every file of the commit with its bytes');
rtt_check((fileperms($work . '/tree/scripts/release/build.sh') & 0777) === 0755 && (fileperms($work . '/tree/CLAUDE.md') & 0777) === 0644,
    'test-tree.php: a repository-only file keeps its mode in the commit');
rtt_check((string)@file_get_contents($environment) === 'BMS_PACKAGE_NAME=' . $name . "\nBMS_PACKAGE_ZIP=" . realpath($work) . '/package/' . $name . ".zip\nBMS_PACKAGE_ROOT=" . realpath($packageRoot) . "\nBMS_TEST_TREE=" . realpath($work . '/tree') . "\n",
    'test-tree.php writes the package\'s name, ZIP, extracted folder and the test tree for the steps that follow', (string)@file_get_contents($environment));
// An origin that gives no answer at first, as GitHub now and then leaves one
// of CI's runners without one, is asked again. Here the program that serves
// origin stops without a word the first time it is run, or every time.
$silentOrigin = static function (string $label, int $silences) use ($source, $lastDelivered): array {
    $checkout = rtt_fixture('fetch-' . $label, false);
    $folder = bmr_temp_dir('test-fetch-' . $label);
    file_put_contents($folder . '/upload-pack', "#!/usr/bin/env bash\necho asked >> " . escapeshellarg($folder . '/asked') . "\n"
        . '[ "$(wc -l < ' . escapeshellarg($folder . '/asked') . ')" -gt ' . $silences . " ] || exit 1\nexec git upload-pack \"\$@\"\n");
    chmod($folder . '/upload-pack', 0755);
    rtt_git($checkout, ['remote', 'add', 'origin', $source !== '' ? $source : bmr_root()]);
    rtt_git($checkout, ['config', 'remote.origin.uploadpack', $folder . '/upload-pack']);
    [$code, $output] = rtt_tool('test-tree.php', ['--tree', $checkout, '--fetch', '--github-env', $folder . '/environment', $folder . '/package', $folder . '/tree']);
    [$held] = bmr_run(['git', '-C', $checkout, 'cat-file', '-e', ($lastDelivered['build_commit'] ?? '') . '^{commit}']);
    return [$code, $output, count(file($folder . '/asked') ?: []), $held === 0, is_file($folder . '/tree/index.php')];
};
[$code, $output, $asked, $held, $built] = $silentOrigin('once', 1);
rtt_check($code === 0 && $asked === 2 && $held && $built && str_contains($output, $rebuiltFirst),
    'test-tree.php --fetch asks an origin that gave no answer again, then builds', 'exit ' . $code . ', asked ' . $asked . ' times: ' . $output);
[$code, $output, $asked, $held, $built] = $silentOrigin('never', PHP_INT_MAX);
rtt_check($code === 1 && $asked === 3 && !$held && !$built && str_contains($output, 'and origin did not give it'),
    'test-tree.php --fetch gives up, and builds nothing, when origin gives no answer three times', 'exit ' . $code . ', asked ' . $asked . ' times: ' . $output);
// Refusals. Nothing is built.
foreach ([
    'a test tree inside the repository' => [[$work . '/package-2', $repository . '/tree'], 'is inside the repository'],
    'a package folder inside the repository' => [[$repository . '/package', $work . '/tree-2'], 'is inside the repository'],
    'a test tree that already holds files' => [[$work . '/package-3', $work . '/tree'], 'already holds files'],
    'a package folder inside the test tree' => [[$work . '/tree-3/package', $work . '/tree-3'], 'neither inside the other'],
    'one folder' => [[$work . '/package-4'], 'Usage:'],
] as $label => [$folders, $message]) {
    [$code, $output] = rtt_tool('test-tree.php', array_merge(['--tree', $repository], $folders));
    rtt_check($code === 2 && str_contains($output, $message) && !is_dir($work . '/tree-2') && !is_dir($work . '/tree-3'), 'test-tree.php refuses ' . $label, 'exit ' . $code . ': ' . $output);
}
// Work 69: a build that fails, as on a machine whose git makes other bytes
// of the last delivered build, leaves no folder behind: neither the package
// folder test-tree.php made nor a folder it made it in. A package folder
// that was there before stays.
$failedBuild = static function (string $packageFolder, string $testTree) use ($otherPath, $repository): array {
    [$code, $stdout, $stderr] = bmr_run(['env', $otherPath, PHP_BINARY, bmr_root() . '/scripts/release/test-tree.php', '--tree', $repository, $packageFolder, $testTree]);
    return [$code, $stdout . $stderr];
};
[$code, $output] = $failedBuild($work . '/failed/package', $work . '/failed-tree');
rtt_check($code === 1 && str_contains($output, 'does not make the bytes of the last delivered build') && !file_exists($work . '/failed') && !file_exists($work . '/failed-tree'),
    'test-tree.php leaves no folder behind when the build fails', 'exit ' . $code . ': ' . $output);
mkdir($work . '/package-6');
[$code, $output] = $failedBuild($work . '/package-6', $work . '/tree-6');
rtt_check($code === 1 && str_contains($output, 'does not make the bytes of the last delivered build') && is_dir($work . '/package-6') && !file_exists($work . '/tree-6'),
    'test-tree.php keeps a package folder that was there before a build that fails', 'exit ' . $code . ': ' . $output);
// A file that git archive leaves out but .gitattributes does not name, as a
// line in another folder's .gitattributes would: the test tree would not
// be the commit, so nothing runs on it.
file_put_contents($repository . '/docs/.gitattributes', "/INSTALL.md export-ignore\n");
$git(['add', 'docs/.gitattributes']);
$git(['commit', '-q', '-m', 'Leave a file out of the package elsewhere']);
[$code, $output] = rtt_tool('test-tree.php', ['--tree', $repository, $work . '/package-5', $work . '/tree-5']);
rtt_check($code === 1 && str_contains($output, 'the commit has docs/INSTALL.md, which is neither packaged nor repository-only'),
    'test-tree.php fails when the package and the repository-only files are not the commit', 'exit ' . $code . ': ' . $output);

// ---------------------------------------------------------------------------
// Work 62D and 95: scripts/release/path-filter.php, against fixture diffs:
// what a run holds, and what it leaves out.
// ---------------------------------------------------------------------------
$repository = rtt_fixture('path-filter');
$git = static fn(array $arguments): string => trim(rtt_git($repository, $arguments));
$base = $git(['rev-parse', 'HEAD']);
/** What path-filter.php wrote for the jobs that need it: name => value. */
$outputs = static function (string $file): array {
    $values = [];
    foreach (array_filter(explode("\n", (string)@file_get_contents($file))) as $line) {
        [$name, $value] = explode('=', $line, 2) + [1 => ''];
        $values[$name] = $value;
    }
    return $values;
};
/**
 * Commit $change on the fixture's base, run path-filter.php for a pull
 * request against the base, and check what it decides and writes for the
 * jobs that need it: $run is the word that names what the run holds.
 */
$filters = static function (callable $change, string $run, string $reason, string $label, array $arguments = []) use ($repository, $git, $base, $outputs): void {
    $git(['reset', '-q', '--hard', $base]);
    $change($repository);
    $git(['add', '-A']);
    if (trim(rtt_git($repository, ['status', '--porcelain'])) !== '') {
        $git(['commit', '-q', '-m', 'A change']);
    }
    $output = bmr_temp_dir('test-path-filter-output') . '/github_output';
    [$code, $printed] = rtt_tool('path-filter.php', array_merge(['--tree', $repository, '--github-output', $output, '--base', $base, '--branch', 'work/62-next', '--event', 'pull_request'], $arguments));
    $written = $outputs($output);
    $setups = array_column(json_decode($written['setups'] ?? '', true)['include'] ?? [], 'setup');
    $parts = array_count_values(array_column(json_decode($written['parts'] ?? '', true)['include'] ?? [], 'setup'));
    $expected = str_starts_with($run, 'pull-request') ? ['php81-mysql' => 6, 'php83-mariadb' => 6, 'php85-mysql' => 6]
        : ['php81-mysql' => 6, 'php81-mariadb' => 5, 'php83-mysql' => 7, 'php83-mariadb' => 5, 'php84-mariadb' => 6, 'php85-mysql' => 7];
    $says = $run === 'none' ? 'Decision: this run is cut short. The database, setup and JIT jobs are skipped, and none of them counts as passed by this run, because '
        : ($run === 'all' ? 'Decision: every job runs, on all 6 setups, because ' : 'Decision: 3 setups run, PHP 8.1 / MySQL 8.0 floor, PHP 8.3 / MariaDB current LTS, PHP 8.5 / MySQL current LTS, because ');
    $browser = str_contains($printed, 'Left out: Run editor recovery differential browser test.') && str_contains($printed, 'Left out: PHP 8.5 / Editor Recovery with the JIT in function mode.');
    $styles = str_contains($printed, 'Left out: Run dead Admin CSS browser regression.') && str_contains($printed, 'Left out: Run theme focus browser regression.');
    $pull = str_starts_with($run, 'pull-request');
    rtt_check($code === 0 && str_contains($printed, "\nThis run: " . $run . "\n") && str_contains($printed, $says) && str_contains($printed, $reason)
        && ($written['run'] ?? '') === $run
        && preg_match('/^' . preg_quote($run, '/') . ($run === 'all' && preg_match('~is a release/ branch|prepares a package|names no commit~', $reason) === 1 ? ', strict' : '') . ', files ' . $git(['rev-parse', 'HEAD^{tree}']) . '$/D', $written['says'] ?? '') === 1
        && ($written['database'] ?? '') === ($run === 'none' ? 'false' : 'true')
        && ($written['jit'] ?? '') === ($run === 'all' || str_contains($run, '+editor-recovery') ? 'true' : 'false')
        && $setups === array_keys($expected) && $parts === $expected
        && $browser === ($pull && !str_contains($run, '+editor-recovery')) && $styles === ($pull && !str_contains($run, '+pages')),
        'path-filter.php: ' . $label, 'exit ' . $code . ': ' . $printed . "\nwrote: " . (string)@file_get_contents($output));
};
$append = static fn(string ...$paths): callable => static function (string $tree) use ($paths): void {
    foreach ($paths as $path) {
        file_put_contents($tree . '/' . $path, "\nA change.\n", FILE_APPEND);
    }
};
$pullRequest = 'this is a pull request; a release/ branch and a run started by hand run every setup';
$filters($append('CLAUDE.md', 'docs/development/ROADMAP.md'), 'none', 'each of the 2 paths the change touches is a repository-only document',
    'a change to repository-only documents only (CLAUDE.md and the roadmap) skips the database jobs');
$filters($append('index.php'), 'pull-request+pages', $pullRequest,
    'a pull request that changes application code runs three setups, with the tests that look at every page in Chrome, and leaves out Editor Recovery\'s browser test and the JIT jobs');
$filters($append('docs/development/ROADMAP.md', 'assets/admin.css'), 'pull-request+pages', $pullRequest, 'a change to a document and to a stylesheet runs the same');
$filters($append('docs/INSTALL.md'), 'pull-request', $pullRequest,
    'a change to packaged documentation runs three setups, since the package changes, and none of the tests that are only for some files');
$filters($append('scripts/release/lib.php'), 'pull-request', $pullRequest, 'so does one to a release tool');
$listed = static fn(callable $change): callable => static function (string $tree) use ($change): void {
    $list = json_decode((string)file_get_contents($tree . '/scripts/release/ci-tests.json'), true);
    file_put_contents($tree . '/scripts/release/ci-tests.json', json_encode($change($list), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
};
$conditional = static fn(string $group, callable $change): callable => $listed(static fn(array $list): array => ['tests' => array_map(static fn(array $test): array => ($test['when'] ?? '') === $group ? $change($test) : $test, $list['tests'])] + $list);
$filters($listed(static fn(array $list): array => ['tests' => array_merge($list['tests'], [['name' => 'A new one', 'seconds' => array_map(static fn(): int => 9, $list['setups']), 'run' => ['true']]])] + $list), 'pull-request', $pullRequest,
    'a test added to the list of CI\'s tests runs none of those that are only for some files');
$filters($conditional('pages', static fn(array $test): array => ['seconds' => array_map(static fn(int $seconds): int => $seconds + 1, $test['seconds'])] + $test), 'pull-request', $pullRequest, 'nor do other times for one of them');
$filters($listed(static fn(array $list): array => ['tests' => array_map(static fn(array $test): array => ($test['name'] === 'Run editor recovery HTTP regression test' ? ['env' => ['BMS_A' => 'b']] : []) + $test, $list['tests'])] + $list), 'pull-request+editor-recovery', $pullRequest, 'the list that says otherwise how to run a test of the JIT jobs runs those');
$filters($conditional('pages', static fn(array $test): array => ['run' => array_merge($test['run'], ['true'])] + $test), 'pull-request+pages', $pullRequest, 'the list that runs one of them otherwise runs those of its files');
$filters($listed(static function (array $list): array { $list['files']['editor-recovery']['paths'][] = 'index.php'; return $list; }), 'pull-request+editor-recovery', $pullRequest, 'and so does one that names other files for them');
$filters($listed(static function (array $list): array { $list['setups']['php83-mariadb']['database_image'] = 'mariadb:99'; return $list; }), 'pull-request+editor-recovery+pages', $pullRequest, 'and one with another database server runs them all');
$filters($append('BUILDS.json'), 'pull-request', $pullRequest, 'and one to BUILDS.json, the ledger check included');
$filters($append('.gitattributes'), 'pull-request', $pullRequest, 'and one to .gitattributes, the list the filter reads');
foreach (['_bonumark_stream/app/editor-v087.php' => 'pull-request+editor-recovery+pages', 'admin/editor-recovery.php' => 'pull-request+editor-recovery+pages', 'scripts/editor-recovery-runtime-test.php' => 'pull-request+editor-recovery',
    'scripts/fixtures/editor-recovery-v085.json' => 'pull-request+editor-recovery', 'scripts/fixtures/disposable-site.php' => 'pull-request+editor-recovery+pages',
    '.github/workflows/compatibility.yml' => 'pull-request+editor-recovery+pages', 'scripts/theme-css-runtime-test.php' => 'pull-request+pages'] as $path => $run) {
    $filters($append($path), $run, $pullRequest, 'a change to ' . $path . ' runs three setups with the tests for its files: ' . $run);
}
$filters(static function (string $tree): void {
    file_put_contents($tree . '/docs/development/notes.md', "# Notes\n");
    unlink($tree . '/docs/development/history/next-release-core.md');
    rename($tree . '/CLAUDE.md', $tree . '/docs/development/CLAUDE.md');
}, 'none', 'each of the 4 paths the change touches is a repository-only document',
    'a document added, removed, or renamed among repository-only paths skips the database jobs');
$filters(static function (string $tree): void {
    rename($tree . '/docs/INSTALL.md', $tree . '/docs/development/INSTALL.md');
}, 'pull-request', $pullRequest, 'a packaged document moved to a repository-only path counts by both paths');
$filters($append('CLAUDE.md'), 'all', 'release/v9.9.9-development-build is a release/ branch',
    'a push to a release/ branch runs every job on every setup, whatever the change', ['--branch', 'release/v9.9.9-development-build', '--event', 'push']);
$filters($append('index.php'), 'none', 'the push of this commit to it runs every job, on the commit itself: the checks of that run are the ones that count',
    'the pull request of a release/ branch is cut short, since the push runs it all', ['--branch', 'release/v9.9.9-development-build']);
$filters($append('index.php'), 'all', 'release/v9.9.9 is a release/ branch of someone/a-fork, whose pushes run nothing here',
    'the pull request of another repository\'s release/ branch runs every job', ['--branch', 'release/v9.9.9', '--head-repository', 'someone/a-fork']);
$filters($append('index.php'), 'all', 'release/v9.9.9 is a release/ branch of a repository that is gone, whose pushes run nothing here',
    'so does that of a repository GitHub can no longer name', ['--branch', 'release/v9.9.9', '--head-repository', '']);
$filters($append('VERSION'), 'all', 'it changes VERSION, which prepares a package', 'a pull request that changes VERSION runs every job, whatever its branch is called');
$filters($append('_bonumark_stream/RELEASE-MANIFEST.json', 'index.php'), 'all', 'it changes _bonumark_stream/RELEASE-MANIFEST.json, which prepares a package', 'and one that changes the release manifest');
$filters($append('CLAUDE.md'), 'all', 'this run was started by hand', 'a run started by hand runs every job, whatever the change', ['--event', 'workflow_dispatch']);
$filters($append('CLAUDE.md'), 'all', 'names no commit here',
    'a base that names no commit, such as the zeros of a push that creates a branch, runs every job', ['--base', str_repeat('0', 40)]);
$filters(static function (string $tree): void {
}, 'all', 'the change touches no path', 'a change that touches no path runs every job');
[$code, $output] = rtt_tool('path-filter.php', ['--tree', $repository, '--base', $base]);
rtt_check($code === 2 && str_contains($output, 'Usage:'), 'path-filter.php without --branch prints its usage', $output);

// A push to main, which can repeat what its pull request passed. A program
// named curl stands in for GitHub: it answers from files, by the address.
$answers = bmr_temp_dir('test-path-filter-github');
$curl = bmr_temp_dir('test-path-filter-curl');
file_put_contents($curl . '/curl', "#!/usr/bin/env bash\nfor url in \"\$@\"; do :; done\ncat > " . escapeshellarg($answers . '/config') . "\ncase \"\$url\" in\n"
    . "  https://api.example.test/repos/owner/name/actions/workflows/compatibility.yml/runs\\?head_sha=*) name=\"runs-\${url##*head_sha=}\"; name=\"\${name%%&*}\" ;;\n"
    . "  https://api.example.test/repos/owner/name/actions/runs/*/jobs\\?per_page=100) name=\"\${url%/jobs*}\"; name=\"jobs-\${name##*/}\" ;;\n"
    . "  *) exit 22 ;;\nesac\ncat " . escapeshellarg($answers) . "/\"\$name\" 2>/dev/null || exit 22\n");
chmod($curl . '/curl', 0755);
$git(['reset', '-q', '--hard', $base]);
$git(['checkout', '-q', '-b', 'work/95-next']);
$append('index.php')($repository);
$git(['commit', '-q', '-am', 'A change to a page']);
$pullHead = $git(['rev-parse', 'HEAD']);
$git(['checkout', '-q', 'main']);
$git(['merge', '-q', '--no-ff', '-m', 'Merge the work', 'work/95-next']);
$merge = $git(['rev-parse', 'HEAD']);
$files = $git(['rev-parse', 'HEAD^{tree}']);
$realList = (string)file_get_contents(bmr_root() . '/scripts/release/ci-tests.json');
$checksOf = static function (string $run) use ($realList): array {
    $names = [];
    foreach (json_decode($realList, true)['setups'] as $setup) {
        if ($run === 'all' || isset($setup['pull_request_parts'])) {
            $names[] = 'PHP ' . $setup['php'] . ' / ' . $setup['database_label'];
        }
    }
    return array_merge($names, $run === 'all' || str_contains($run, '+editor-recovery') ? ['PHP 8.4 / Editor Recovery with the JIT in function mode', 'PHP 8.5 / Editor Recovery with the JIT in function mode'] : []);
};
/** A run and its jobs, as GitHub gives them, but for $change, which is given both. It tested $of, the files of the merge if none is given. */
$ran = static function (int $id, string $held, ?callable $change = null, string $event = 'pull_request', ?string $of = null) use ($pullHead, $checksOf, $files): array {
    $run = ['id' => $id, 'event' => $event, 'head_sha' => $pullHead, 'status' => 'completed', 'conclusion' => 'success'];
    $jobs = [['name' => 'Path filter', 'conclusion' => 'success', 'steps' => [['name' => 'Decide what this run holds', 'conclusion' => 'success'], ['name' => 'This run: ' . $held . ', files ' . ($of ?? $files), 'conclusion' => 'success']]]];
    $held = strtok($held, ',');
    foreach ($checksOf($held === 'none' ? 'all' : $held) as $name) {
        $jobs[] = ['name' => $name, 'conclusion' => $held === 'none' ? 'skipped' : 'success', 'steps' => []];
    }
    return $change === null ? [$run, $jobs] : $change($run, $jobs);
};
/** What path-filter.php decides for the push of $commit to main, whose pull request had these runs. $before is how the run on main's head before it ended. */
$pushed = static function (string $commit, array $runs, array $environment = [], ?string $before = 'success') use ($repository, $git, $base, $answers, $curl, $outputs): array {
    array_map('unlink', glob($answers . '/*') ?: []);
    $git(['checkout', '-q', '--detach', $commit]);
    $second = explode(' ', $git(['rev-list', '--parents', '-n', '1', $commit]))[2] ?? '';
    file_put_contents($answers . '/runs-' . $second, json_encode(['total_count' => count($runs), 'workflow_runs' => array_column($runs, 0)]));
    foreach ($runs as [$run, $jobs]) {
        file_put_contents($answers . '/jobs-' . $run['id'], json_encode(['total_count' => count($jobs), 'jobs' => $jobs]));
    }
    file_put_contents($answers . '/runs-' . $base, json_encode(['total_count' => 1, 'workflow_runs' => [['id' => 6, 'event' => 'push', 'head_sha' => $base, 'status' => $before === null ? 'in_progress' : 'completed', 'conclusion' => $before]]]));
    $environment += ['GITHUB_API_URL' => 'https://api.example.test', 'GITHUB_REPOSITORY' => 'owner/name', 'GITHUB_TOKEN' => 'a-token', 'PATH' => $curl . ':' . getenv('PATH')];
    $output = bmr_temp_dir('test-path-filter-push') . '/github_output';
    [$code, $stdout, $stderr] = bmr_run(array_merge(['env'], array_map(static fn(string $name, string $value): string => $name . '=' . $value, array_keys($environment), $environment),
        [PHP_BINARY, bmr_root() . '/scripts/release/path-filter.php', '--tree', $repository, '--event', 'push', '--branch', 'main', '--base', $base, '--github-output', $output]));
    return [$code, $stdout . $stderr, $outputs($output)['run'] ?? '', $outputs($output)['database'] ?? ''];
};
$repeats = static function (string $commit, array $runs, bool $short, string $reason, string $label, array $environment = [], ?string $before = 'success') use ($pushed): void {
    [$code, $output, $run, $database] = $pushed($commit, $runs, $environment, $before);
    rtt_check($code === 0 && $run === ($short ? 'none' : 'all') && $database === ($short ? 'false' : 'true') && str_contains($output, $reason)
        && preg_match($short ? '/Decision: this run is cut short\./' : '/because (?:this isn\'t known to repeat a run that passed|the run before it isn\'t known to have passed): /', $output) === 1,
        'path-filter.php, a push to main: ' . $label, 'exit ' . $code . ', ' . $run . ': ' . $output);
};
$passed = 'HEAD is a merge with exactly the files of its second parent, ' . $pullHead . ', and run 7 (pull_request) on ' . $pullHead . ' (pull-request+pages) tested them and passed: PHP 8.1 / MySQL 8.0 floor, PHP 8.3 / MariaDB current LTS, PHP 8.5 / MySQL current LTS';
$repeats($merge, [$ran(7, 'pull-request+pages')], true, $passed, 'a merge with its pull request\'s files, whose run passed, skips the database jobs and says which run');
rtt_check((string)@file_get_contents($answers . '/config') === "header = \"Authorization: Bearer a-token\"\n", 'path-filter.php gives curl the token on its standard input');
$repeats($merge, [$ran(7, 'pull-request+pages'), $ran(8, 'all', null, 'workflow_dispatch')], true, $passed, 'so it does beside a run started by hand that passed');
$repeats($merge, [$ran(9, 'none'), $ran(8, 'all, strict', null, 'push')], true, 'run 8 (push) on ' . $pullHead . ' (all) tested them and passed: PHP 8.1 / MySQL 8.0 floor, PHP 8.1 / MariaDB 10.6 floor',
    'the merge of a release branch goes by its push, not by its pull request, which was cut short');
$repeats($merge, [$ran(9, 'none')], false, 'held no database job', 'a run that was cut short has passed nothing');
$repeats($merge, [$ran(8, 'all', null, 'workflow_dispatch')], false, 'was started by hand', 'a run started by hand alone doesn\'t count: it can be a rehearsal, with other files');
$repeats($merge, [], false, 'this workflow has no run on ' . $pullHead, 'without a run, everything runs');
$with = static fn(array $of, string $which): callable => static function (array $run, array $jobs) use ($of, $which): array {
    return $which === 'run' ? [$of + $run, $jobs] : [$run, array_map(static fn(array $job): array => $job['name'] === $which ? $of + $job : $job, $jobs)];
};
$repeats($merge, [$ran(7, 'pull-request+pages', $with(['conclusion' => 'failure'], 'run'))], false, 'ended with failure', 'a run that failed');
$repeats($merge, [$ran(7, 'pull-request+pages'), $ran(8, 'all', $with(['conclusion' => 'failure'], 'run'), 'workflow_dispatch')], false, 'run 8 (workflow_dispatch) on ' . $pullHead . ' ended with failure', 'one of two runs that failed');
$repeats($merge, [$ran(7, 'pull-request+pages', $with(['status' => 'in_progress', 'conclusion' => null], 'run'))], false, 'has not ended', 'a run that is still going');
$repeats($merge, [$ran(7, 'pull-request+pages', $with(['conclusion' => 'skipped'], 'PHP 8.3 / MariaDB current LTS'))], false, 'didn\'t pass PHP 8.3 / MariaDB current LTS (skipped)', 'a check that was skipped has not passed, though its run ended in success');
$repeats($merge, [$ran(7, 'pull-request+pages', static fn(array $run, array $jobs): array => [$run, array_slice($jobs, 0, -1)])], false, 'didn\'t pass PHP 8.5 / MySQL current LTS (not there)', 'a check that isn\'t there');
$repeats($merge, [$ran(7, 'pull-request')], false, 'held no test for the files of pages, which this push changes', 'a run that left out the tests for files the push changes, as one against another base can');
$repeats($merge, [$ran(7, 'pull-request+pages', static fn(array $run, array $jobs): array => [$run, array_slice($jobs, 1)])], false, 'doesn\'t say what it held', 'a run that doesn\'t say what it held, as one from before');
$repeats($merge, [$ran(7, 'pull-request+pages')], false, 'can\'t be read', 'when GitHub gives no answer', ['GITHUB_API_URL' => 'https://nowhere.example.test']);
$repeats($merge, [$ran(7, 'pull-request+pages', null, 'pull_request', str_repeat('ab', 20))], false, 'tested other files, those of the tree ' . str_repeat('ab', 20), 'a run that tested other files, as one whose pull request was on another branch than main');
$repeats($merge, [$ran(7, 'pull-request+pages')], false, 'this run was started again', 'a run of main that is started again', ['GITHUB_RUN_ATTEMPT' => '2']);
$repeats($merge, [$ran(7, 'pull-request+pages')], false, 'run 6 (push) on ' . $base . ' ended with failure', 'what failed on main before runs again', [], 'failure');
$repeats($merge, [$ran(7, 'pull-request+pages')], false, 'run 6 (push) on ' . $base . ' has not ended', 'and what has not ended there may yet fail', [], null);
$git(['checkout', '-q', '-b', 'work/95-notes', $base]);
$append('CLAUDE.md')($repository);
$git(['commit', '-q', '-am', 'A change to a document']);
$document = $git(['rev-parse', 'HEAD']);
$repeats($document, [], true, 'a repository-only document', 'a change to a document alone is cut short');
$repeats($document, [], false, 'run 6 (push) on ' . $base . ' has not ended', 'but not while the run before it goes on, whose failure it would hide', [], null);
$repeats($document, [], false, 'run 6 (push) on ' . $base . ' ended with failure', 'nor after one that failed', [], 'failure');
// A merge that prepares a package.
$git(['checkout', '-q', '-b', 'work/95-version', $base]);
$append('VERSION')($repository);
$git(['commit', '-q', '-am', 'A new version']);
$pullHead = $git(['rev-parse', 'HEAD']);
$git(['checkout', '-q', '--detach', $base]);
$git(['merge', '-q', '--no-ff', '-m', 'Merge the version', 'work/95-version']);
$package = $git(['rev-parse', 'HEAD']);
$on = static fn(string $held): array => $ran(8, $held, static fn(array $run, array $jobs): array => [['head_sha' => $pullHead] + $run, $jobs], 'pull_request', $git(['rev-parse', $package . '^{tree}']));
$repeats($package, [$on('all, strict')], true, 'run 8 (pull_request) on ' . $pullHead . ' (all) tested them and passed', 'a new version, whose run took the strict release steps on every setup');
foreach (['pull-request+pages' => 'three setups', 'all' => 'no strict release step'] as $held => $what) {
    $repeats($package, [$on($held)], false, 'held no strict release steps on every setup, and this push prepares a package', 'a new version whose run had ' . $what);
}
$pullHead = $git(['rev-parse', 'work/95-next']);
$git(['checkout', '-q', '--detach', $merge]);
$append('index.php')($repository);
$git(['commit', '-q', '--amend', '-a', '-m', 'A merge that changes something itself']);
$repeats($git(['rev-parse', 'HEAD']), [$ran(7, 'pull-request+pages')], false, 'the files of HEAD are not those of its second parent', 'a merge whose files are not its pull request\'s');
$git(['checkout', '-q', '--detach', $base]);
$append('search.php')($repository);
$git(['commit', '-q', '-am', 'A change to main the pull request does not hold']);
$git(['commit', '-q', '--allow-empty', '-am', 'The same again']);
$ahead = $git(['rev-parse', 'HEAD']);
$behind = $git(['commit-tree', $pullHead . '^{tree}', '-p', $ahead, '-p', $pullHead, '-m', 'A merge with the pull request\'s files, over a main it does not hold']);
$repeats($behind, [$ran(7, 'pull-request+pages', null, 'pull_request', $git(['rev-parse', $ahead . '^{tree}']))], false, 'tested other files', 'a merge over a main its pull request didn\'t hold, since GitHub tested another merge');
$git(['checkout', '-q', '--detach', $pullHead]);
$repeats($pullHead, [$ran(7, 'pull-request+pages')], false, 'HEAD is not a merge of two commits', 'a push that is no merge');
// As CI has it: a shallow checkout, which holds neither parent.
$shallow = bmr_temp_dir('test-path-filter-shallow') . '/checkout';
$git(['branch', '-f', 'merged', $merge]);
bmr_run(['git', 'clone', '-q', '--depth=1', '--branch', 'merged', 'file://' . $repository, $shallow]);
file_put_contents($answers . '/runs-' . $pullHead, json_encode(['total_count' => 1, 'workflow_runs' => [$ran(7, 'pull-request+pages')[0]]]));
file_put_contents($answers . '/jobs-7', json_encode(['total_count' => 4, 'jobs' => $ran(7, 'pull-request+pages')[1]]));
file_put_contents($answers . '/runs-' . $base, json_encode(['total_count' => 1, 'workflow_runs' => [['id' => 6, 'event' => 'push', 'head_sha' => $base, 'status' => 'completed', 'conclusion' => 'success']]]));
[$code, $stdout, $stderr] = bmr_run(['env', 'GITHUB_API_URL=https://api.example.test', 'GITHUB_REPOSITORY=owner/name', 'PATH=' . $curl . ':' . getenv('PATH'),
    PHP_BINARY, bmr_root() . '/scripts/release/path-filter.php', '--tree', $shallow, '--fetch', '--event', 'push', '--branch', 'main', '--base', $base, '--github-output', $shallow . '/../output']);
rtt_check($code === 0 && str_contains($stdout, $passed), 'path-filter.php --fetch: the same in a shallow checkout, which holds neither parent', 'exit ' . $code . ': ' . $stdout . $stderr);

// Work 66D: the jobs that run for every change, the lint jobs, check the
// links in Markdown files, and the database jobs, which a change to
// documents alone skips, do not need to.
$workflow = (string)file_get_contents(bmr_root() . '/.github/workflows/compatibility.yml');
$jobs = [];
foreach (preg_split('/^(?=  [a-z][a-z0-9-]*:\n)/m', (string)substr($workflow, (int)strpos($workflow, "\njobs:\n") + 7)) ?: [] as $job) {
    if (preg_match('/^  ([a-z][a-z0-9-]*):\n/', $job, $name) === 1) {
        $jobs[$name[1]] = $job;
    }
}
$linkCheck = 'node scripts/markdown-link-test.js';
rtt_check(isset($jobs['php-next-lint']) && preg_match('/^\s+run: ' . preg_quote($linkCheck, '/') . '$/m', $jobs['php-next-lint']) === 1
    && !str_contains($jobs['php-next-lint'], 'if:'),
    'The lint jobs, which run for every change, check the links in Markdown files', implode(', ', array_keys($jobs)));
rtt_check(substr_count($workflow . (string)file_get_contents(bmr_root() . '/scripts/release/ci-tests.json'), $linkCheck) === 1,
    'The links are checked in one place');

// Work 85C and 95: a newer push of a pull request, or to a release branch,
// stops the older run of the same, and no other run is in a group with another.
$release = 'github\.event_name == \'push\' && startsWith\(github\.ref, \'refs\/heads\/release\/\'\)';
rtt_check(preg_match('/^concurrency:\n  group: \$\{\{ github\.event_name == \'pull_request\' && format\(\'compatibility-pr-\{0\}\', github\.event\.pull_request\.number\) \|\| ' . $release
    . ' && format\(\'compatibility-push-\{0\}\', github\.ref\) \|\| format\(\'compatibility-run-\{0\}\', github\.run_id\) \}\}\n  cancel-in-progress: \$\{\{ github\.event_name == \'pull_request\' \|\| ' . $release . ' \}\}$/m', $workflow) === 1,
    'A newer push of a pull request or to a release branch stops the older run; a push to main and a run started by hand each have a group of their own');
// Work 95: what the jobs of a run are, and which of them it has, comes from
// the path filter, and only that job reads GitHub's runs.
rtt_check(preg_match('/^    if: needs\.path-filter\.outputs\.database == \'true\'$/m', $jobs['php-database-parts'] ?? '') === 1
    && preg_match('/^    if: \$\{\{ !cancelled\(\) && needs\.path-filter\.outputs\.database == \'true\' \}\}$/m', $jobs['php-database-matrix'] ?? '') === 1
    && preg_match('/^    if: needs\.path-filter\.outputs\.jit == \'true\'$/m', $jobs['php-jit'] ?? '') === 1,
    'The database jobs, the setups\' checks and the JIT jobs run when the path filter says so');
rtt_check(str_contains($jobs['path-filter'] ?? '', "    permissions:\n      contents: read\n      actions: read\n") && substr_count($workflow, 'permissions:') === 2 && str_contains($workflow, "\npermissions:\n  contents: read\n\n")
    && substr_count($workflow, 'github.token') === 1 && str_contains($jobs['path-filter'] ?? '', 'GITHUB_TOKEN: ${{ github.token }}'),
    'Only the path filter may read the workflow\'s runs, and no job may write anything');
rtt_check(str_contains($jobs['path-filter'] ?? '', '      - name: "This run: ${{ steps.filter.outputs.says }}"' . "\n") && str_contains($jobs['path-filter'] ?? '', "    name: Path filter\n"),
    'The path filter\'s job has a step named after what the run holds and the files it tests, which a later push to main reads');
preg_match_all('/^          - php: \'([0-9.]+)\'$/m', $jobs['php-jit'] ?? '', $jitPhp);
rtt_check(str_contains($jobs['php-jit'] ?? '', "    name: PHP \${{ matrix.php }} / Editor Recovery with the JIT in function mode\n")
    && array_map(static fn(string $php): string => 'PHP ' . $php . ' / Editor Recovery with the JIT in function mode', $jitPhp[1]) === ['PHP 8.4 / Editor Recovery with the JIT in function mode', 'PHP 8.5 / Editor Recovery with the JIT in function mode'],
    'The JIT jobs have the names the path filter looks for', implode(', ', $jitPhp[1]));
rtt_check(str_contains($workflow, '  BMS_BASE_REVISION: ${{ github.event.pull_request.base.sha || (github.ref == format(\'refs/heads/{0}\', github.event.repository.default_branch) && github.event.before != \'0000000000000000000000000000000000000000\' && github.event.before) || github.event.repository.default_branch }}'),
    'A release branch is compared with main at each push, not with its own last head, so its last run sees all it changes');

// ---------------------------------------------------------------------------
// Work 62D: scripts/release/rehearse.php
// ---------------------------------------------------------------------------

fwrite(STDOUT, "\nscripts/release/rehearse.php\n");
$repository = rtt_fixture('rehearse');
$start = trim(rtt_git($repository, ['rev-parse', 'HEAD']));
// Run as outside GitHub Actions, wherever this test runs, and never with
// the environment file of the CI job that runs this test.
$rehearse = static function (string $tool, array $arguments, string $cwd): array {
    [$code, $stdout, $stderr] = bmr_run(array_merge(['env', '-u', 'GITHUB_ACTIONS', '-u', 'GITHUB_ENV', PHP_BINARY, $tool], $arguments), $cwd);
    return [$code, $stdout . $stderr];
};
[$code, $output] = $rehearse(bmr_root() . '/scripts/release/rehearse.php', [], $repository);
rtt_check($code === 2 && str_contains($output, 'Outside GitHub Actions, name a disposable clone with --tree'),
    'rehearse.php outside GitHub Actions, without --tree, commits nowhere and says why', $output);
[$code, $output] = $rehearse($repository . '/scripts/release/rehearse.php', ['--tree', $repository], $repository);
rtt_check($code === 1 && str_contains($output, 'This is the repository the tool runs from'),
    'rehearse.php refuses to commit in the checkout it runs from, outside GitHub Actions', $output);
file_put_contents($repository . '/README.md', "\n", FILE_APPEND);
[$code, $output] = $rehearse(bmr_root() . '/scripts/release/rehearse.php', ['--tree', $repository], $repository);
rtt_check($code === 1 && str_contains($output, 'has changes or untracked files') && rtt_changed($repository) === ['README.md'],
    'rehearse.php refuses a checkout with a change, and changes nothing', $output);
rtt_git($repository, ['checkout', '--', 'README.md']);
$expected = bmr_next_patch_version($repository);
[$code, $output] = $rehearse(bmr_root() . '/scripts/release/rehearse.php', ['--tree', $repository], $repository);
$head = trim(rtt_git($repository, ['rev-parse', 'HEAD']));
rtt_check($code === 0 && bmr_tree_version($repository) === $expected && trim(rtt_git($repository, ['rev-parse', 'HEAD^'])) === $start
    && str_starts_with(trim(rtt_git($repository, ['log', '-1', '--format=%s'])), 'Strict path rehearsal v' . $expected . ' of ' . $start)
    && rtt_changed($repository) === [] && str_contains($output, 'Nothing is pushed'),
    'rehearse.php commits the next patch version, v' . $expected . ', on top of the commit, and leaves nothing uncommitted', $output);
$written = static fn(string $relative): string => (string)@file_get_contents($repository . '/' . $relative);
rtt_check(str_contains($written('CHANGELOG.md'), '## ' . $expected . ' - Strict path rehearsal')
    && str_contains($written('_bonumark_stream/CHANGELOG.md'), '## ' . $expected . ' - Strict path rehearsal')
    && str_contains($written('docs/releases/v' . $expected . '.md'), '# Bonumark Stream v' . $expected . ': Strict path rehearsal')
    && str_contains($written('docs/UPGRADING.md'), 'Bonumark Stream v' . $expected . ' is a strict path rehearsal build')
    && preg_match_all('/^- \*\*Current development build:\*\* v' . preg_quote($expected, '/') . ', Strict path rehearsal\. .*\[release notes\]\(docs\/releases\/v' . preg_quote($expected, '/') . '\.md\)\.$/m', $written('README.md')) === 1,
    'Its stand-in write-ups name the rehearsal: both changelog headings, the build notes, the upgrade guide, and the README\'s "Current development build" line');
[$code, $stdout, $stderr] = bmr_run([PHP_BINARY, $repository . '/scripts/readme-test.php'], $repository);
rtt_check($code === 0, 'The README test passes on the rehearsal commit', $stdout . $stderr);
[$code, $output] = rtt_tool('manifest.php', ['--check', $repository]);
rtt_check($code === 0, 'The release manifest of the rehearsal commit matches its files', $output);
rtt_check(!str_contains((string)file_get_contents(bmr_root() . '/scripts/release/rehearse.php'), "'push'"),
    'rehearse.php never runs git push: no git command it runs names push');

// Work 66A: the strict path decision compares a rehearsal with the commit it
// started from. The workflow's base for a manual run is the default branch,
// whose name, in a rehearsal of that branch, names the rehearsal commit
// itself: the fixture's branch is main, as the runner's checkout of main is.
$decide = static function (string $base) use ($repository): array {
    $environment = bmr_temp_dir('test-rehearse-decide') . '/github_env';
    [$code, $output] = rtt_tool('strict-path.php', ['--tree', $repository, '--base', $base, '--branch', 'main', '--github-env', $environment]);
    return [$code, $output, (string)@file_get_contents($environment)];
};
[, $output, $environment] = $decide('main');
rtt_check(str_starts_with($environment, "BMS_STRICT=0\n"), 'A rehearsal of main compared with main, the rehearsal commit itself, is not strict, which is why the rehearsal names its base', $output);
rtt_git($repository, ['reset', '-q', '--hard', $start]);
rtt_git($repository, ['clean', '-q', '-fd']);
$rehearsalEnvironment = bmr_temp_dir('test-rehearse-env') . '/github_env';
file_put_contents($rehearsalEnvironment, "EARLIER=1\n");
[$code, $output] = $rehearse(bmr_root() . '/scripts/release/rehearse.php', ['--tree', $repository, '--github-env', $rehearsalEnvironment], $repository);
rtt_check($code === 0 && (string)file_get_contents($rehearsalEnvironment) === "EARLIER=1\nBMS_REHEARSAL_BASE=" . $start . "\n"
    && trim(rtt_git($repository, ['rev-parse', 'HEAD^'])) === $start && str_contains($output, 'The strict path decision compares it with ' . $start),
    'rehearse.php writes BMS_REHEARSAL_BASE, the commit it started from, after what the environment file held', $output);
[$code, $output, $environment] = $decide($start);
rtt_check($code === 0 && $environment === "BMS_STRICT=1\nBMS_BASE=" . $start . "\n"
    && str_contains($output, 'Decision: strict. The strict release steps run, because VERSION and _bonumark_stream/RELEASE-MANIFEST.json changed from the base'),
    'Compared with the commit it started from, a rehearsal of main is strict', $output);
$workflowText = (string)file_get_contents(bmr_root() . '/.github/workflows/compatibility.yml');
rtt_check(str_contains($workflowText, 'php scripts/release/strict-path.php --fetch --base "${BMS_REHEARSAL_BASE:-$BMS_BASE_REVISION}" --branch "$BMS_BRANCH"'),
    'The workflow\'s strict path decision compares a rehearsal with BMS_REHEARSAL_BASE, and anything else with its base');
rtt_check(preg_match('/php scripts\/release\/ci-tests\.php verify [^\n]*\$\{\{ inputs\.rehearse_strict && \'--expect-strict\' \|\| \'\' \}\}/', $workflowText) === 1,
    'The workflow\'s check of each setup passes --expect-strict to verify in a run that rehearses the strict release steps');

// ---------------------------------------------------------------------------
// Work 65B: scripts/release/ci-tests.php, the list of CI's database tests
// and the runner of its parts: the real list, and a fixture list.
// ---------------------------------------------------------------------------

fwrite(STDOUT, "\nscripts/release/ci-tests.php\n");
[$code, $output] = rtt_tool('ci-tests.php', ['check']);
rtt_check($code === 0 && str_contains($output, 'every setup\'s parts hold each of its tests once, for 1 to 8 parts, and the workflow runs the setups and parts the path filter gives it'),
    'ci-tests.php check: the list and the workflow agree, and every setup\'s parts hold each of its tests once', $output);
$realList = json_decode((string)file_get_contents(bmr_root() . '/scripts/release/ci-tests.json'), true);
$everyWhere = [];
foreach (['all' => 'parts', 'pull-request+editor-recovery+pages' => 'pull_request_parts'] as $run => $field) {
    foreach (array_filter($realList['setups'], static fn(array $setup): bool => isset($setup[$field])) as $setup => $about) {
        [$code, $output] = rtt_tool('ci-tests.php', ['list', '--setup', $setup, '--run', $run, '--parts', (string)$about[$field], '--json']);
        $listed = json_decode($output, true)['tests'] ?? [];
        $expected = array_values(array_filter($realList['tests'], static function (array $test) use ($setup, $run): bool {
            $setups = $run === 'all' ? ($test['setups'] ?? null) : ($test['pull_request_setups'] ?? $test['setups'] ?? null);
            return $setups === null || in_array($setup, $setups, true);
        }));
        $everyWhere[$run] = array_merge($everyWhere[$run] ?? [], array_column($listed, 'name'));
        $parts = $times = [];
        foreach ($listed as $test) {
            $parts[$test['part']] = ($parts[$test['part']] ?? 0) + 1;
            $times[$test['part']] = ($times[$test['part']] ?? 0) + (($test['strict'] ?? false) === true ? 0 : $test['seconds']);
        }
        ksort($parts);
        rtt_check($code === 0 && array_column($listed, 'name') === array_column($expected, 'name') && array_keys($parts) === range(1, $about[$field]) && max($times) <= 20 * 60,
            'ci-tests.php list: ' . $setup . '\'s ' . count($expected) . ' tests in the run ' . $run . ', each in one of its ' . $about[$field] . ' parts (' . implode(', ', $parts) . '), none over 20 minutes (the longest ' . round(max($times) / 60, 1) . ')', $output);
    }
}
rtt_check(array_diff(array_column($realList['tests'], 'name'), $everyWhere['all']) === [] && array_diff(array_column($realList['tests'], 'name'), $everyWhere['pull-request+editor-recovery+pages']) === [],
    'Every test of the list runs in a run of every setup, and in a pull request that changes the files it is for');
foreach ([['php83-mysql', 'pull-request', 2, 'The run pull-request does not have the setup php83-mysql. Its setups: php81-mysql, php83-mariadb, php85-mysql.'],
    ['php83-mariadb', 'pull-request+page', 2, 'pull-request+page names no run: a run is all, none, or pull-request, with + and a group of files the change touches after it for each: editor-recovery, pages.'],
    ['php83-mariadb', 'none', 2, 'The run none does not have the setup php83-mariadb. Its setups: none.'],
    ['php83-mariadb', 'pull-request+pages', 0, 'Left out of this run: Run editor recovery differential browser test. The change touches none of the files it is for: Editor Recovery, its tests and their fixtures, and the workflow.']] as [$setup, $run, $expected, $says]) {
    [$code, $output] = rtt_tool('ci-tests.php', ['list', '--setup', $setup, '--run', $run]);
    rtt_check($code === $expected && str_contains($output, $says), 'ci-tests.php list --setup ' . $setup . ' --run ' . $run . ': ' . $says, 'exit ' . $code . ': ' . $output);
}

$work = bmr_temp_dir('test-ci-tests');
$tree = $work . '/tree';
mkdir($tree);
$seconds = static fn(int $a, ?int $b = null): array => $b === null ? ['a' => $a] : ['a' => $a, 'b' => $b];
$fixture = [
    'setups' => [
        'a' => ['php' => '9.1', 'database_image' => 'server:1', 'database_label' => 'Setup A', 'parts' => 2, 'pull_request_parts' => 2],
        'b' => ['php' => '9.2', 'database_image' => 'server:2', 'database_label' => 'Setup B', 'parts' => 2],
    ],
    'tests' => [
        ['name' => 'First passes', 'seconds' => $seconds(50, 50), 'run' => ['echo "first output"']],
        ['name' => 'Second fails', 'seconds' => $seconds(40, 40), 'needs' => ['chrome'], 'artifact' => 'second-evidence',
            'run' => ['echo "second output"', 'exit 3']],
        ['name' => 'Third, in A only, with a variable', 'seconds' => $seconds(30), 'setups' => ['a'], 'needs' => ['earlier sources'],
            'env' => ['BMS_CI_TESTS_FIXTURE' => '${RUNNER_TEMP}/fixture'], 'run' => ['test "$BMS_CI_TESTS_FIXTURE" = "$RUNNER_TEMP/fixture"']],
        ['name' => 'Fourth, off the strict path', 'seconds' => $seconds(20, 20), 'strict' => false, 'run' => ['true']],
        ['name' => 'Fifth, on the strict path', 'seconds' => $seconds(90, 90), 'strict' => true, 'instead of' => ['Fourth, off the strict path'],
            'needs' => ['release ZIPs'], 'run' => ['true']],
        ['name' => 'Sixth, in the checkout, with no input', 'seconds' => $seconds(10, 10), 'directory' => 'checkout',
            'run' => ['test -f scripts/release/ci-tests.php', '! read -r line']],
        ['name' => 'Seventh, in the test tree', 'seconds' => $seconds(5, 5), 'run' => ['test "$(pwd -P)" = "' . realpath($tree) . '"']],
    ],
];
$writeList = static function (array $list) use ($work): string {
    $file = $work . '/list-' . bin2hex(random_bytes(4)) . '.json';
    file_put_contents($file, json_encode($list, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    return $file;
};
$list = $writeList($fixture);
// Run as outside GitHub Actions unless $actions, wherever this test runs.
$ci = static function (array $arguments, bool $actions = false, array $environment = []) use ($list): array {
    $env = ['env', '-u', 'GITHUB_ACTIONS', '-u', 'GITHUB_OUTPUT', '-u', 'GITHUB_STEP_SUMMARY', '-u', 'BMS_STRICT', '-u', 'BMS_TEST_TREE', '-u', 'BMS_PACKAGE_ZIP'];
    foreach ($environment + ($actions ? ['GITHUB_ACTIONS' => 'true'] : []) as $name => $value) {
        $env[] = $name . '=' . $value;
    }
    [$code, $stdout, $stderr] = bmr_run(array_merge($env, [PHP_BINARY, bmr_root() . '/scripts/release/ci-tests.php'], $arguments, in_array('--list', $arguments, true) ? [] : ['--list', $list]));
    return [$code, $stdout . $stderr];
};
[$code, $output] = $ci(['list', '--setup', 'a']);
rtt_check($code === 0 && str_contains($output, 'Setup A (a): 7 tests, 2 min 35 s (3 min 45 s on the strict release path) measured')
    && preg_match('/^ +50 s  First passes$/m', $output) === 1 && preg_match('/^ +1 min 30 s  Fifth, on the strict path \(strict path only\)$/m', $output) === 1,
    'ci-tests.php list prints a setup\'s tests, the time each took, and the setup\'s time on each path', $output);
[$code, $output] = $ci(['check', '--workflow', $work . '/no-workflow.yml']);
rtt_check($code === 0 && str_contains($output, 'The list holds 7 tests for 2 setups; in each of the 2 kinds of run'), 'ci-tests.php check passes a valid fixture list', $output);

$cut = static function (string $setup, int $parts) use ($ci): array {
    [, $output] = $ci(['list', '--setup', $setup, '--parts', (string)$parts, '--json']);
    $byPart = [];
    foreach (json_decode($output, true)['tests'] as $test) {
        $byPart[$test['part']][] = $test['name'];
    }
    ksort($byPart);
    return $byPart;
};
$cutA = $cut('a', 2);
rtt_check($cutA === [
    1 => ['First passes', 'Fourth, off the strict path', 'Fifth, on the strict path', 'Sixth, in the checkout, with no input'],
    2 => ['Second fails', 'Third, in A only, with a variable', 'Seventh, in the test tree'],
], 'The cut: the longest first, each to the part with the least time; a strict test goes with the tests it replaces, counted off the strict path; each part in the list\'s order',
    json_encode($cutA));
rtt_check(array_merge(...array_values($cut('b', 3))) !== [] && count(array_merge(...array_values($cut('b', 3)))) === 6
    && !in_array('Third, in A only, with a variable', array_merge(...array_values($cut('b', 3))), true),
    'A setup\'s parts hold only its own tests: B has six, without the test of A only');

$outputFile = $work . '/github_output';
[$code, $output] = $ci(['plan', '--setup', 'a', '--part', '2', '--parts', '2', '--github-output', $outputFile]);
rtt_check($code === 0 && (string)file_get_contents($outputFile) === "chrome=true\nearlier_sources=true\nrelease_zips=false\nartifacts=,second-evidence,\n"
    && str_contains($output, 'Setup A, part 2 of 2: 3 of the 7 tests, 1 min 15 s measured;'),
    'ci-tests.php plan prints a part\'s tests and writes what its job prepares, and the evidence it uploads', $output . (string)@file_get_contents($outputFile));
@unlink($outputFile);
[$code, $output] = $ci(['plan', '--setup', 'a', '--part', '1', '--parts', '2', '--github-output', $outputFile]);
rtt_check($code === 0 && (string)file_get_contents($outputFile) === "chrome=false\nearlier_sources=false\nrelease_zips=true\nartifacts=,\n"
    && str_contains($output, 'Setup A, part 1 of 2: 4 of the 7 tests, 1 min 20 s (2 min 30 s on the strict release path) measured;'),
    'ci-tests.php plan: a part whose strict test needs earlier release ZIPs prepares them; its time on each path', $output);

$results = $work . '/results';
$temp = $work . '/runner-temp';
mkdir($temp);
[$code, $output] = $ci(['run', '--setup', 'a', '--part', '2', '--parts', '2', '--tree', $tree, '--results', $results . '/part-results-a-2'], false, ['RUNNER_TEMP' => $temp]);
$record = json_decode((string)@file_get_contents($results . '/part-results-a-2/part.json'), true);
rtt_check($code === 1 && str_contains($output, 'FAILED: Second fails failed, with exit code 3, after')
    && str_contains($output, "== Second fails failed, with exit code 3. The last 300 lines of its output, at most:\nsecond output\n")
    && preg_match('/^  FAILED +\d+ s  Second fails$/m', $output) === 1 && preg_match('/^  passed +\d+ s  Seventh, in the test tree$/m', $output) === 1
    && str_contains($output, 'Setup A, part 2 of 2: 3 tests, 2 passed, 1 failed, in '),
    'ci-tests.php run: a failed test fails the part, the others still run, and the end names it with the last lines of its output', $output);
rtt_check(is_array($record) && $record['setup'] === 'a' && $record['part'] === 2 && $record['parts'] === 2 && $record['strict'] === false
    && array_column($record['tests'], 'result', 'name') === ['Second fails' => 'failed', 'Third, in A only, with a variable' => 'passed', 'Seventh, in the test tree' => 'passed'],
    'ci-tests.php run --results writes part.json: the part, the path, and each test\'s result; a variable of the list sees RUNNER_TEMP; a test runs in the test tree',
    (string)@file_get_contents($results . '/part-results-a-2/part.json'));
[$code, $output] = $ci(['run', '--setup', 'a', '--part', '2', '--parts', '2', '--tree', $tree], true, ['RUNNER_TEMP' => $temp]);
rtt_check($code === 1 && str_contains($output, "::group::Second fails\n")
    && str_contains($output, "second output\n::endgroup::\n::error title=PHP 9.1 / Setup A%2C part 2 of 2::Second fails failed, with exit code 3, after "),
    'ci-tests.php run in GitHub Actions: a failed test\'s output is a group of the log, and an error annotation after it names the test', $output);
[$code, $output] = $ci(['run', '--setup', 'a', '--part', '1', '--parts', '2', '--tree', $tree, '--results', $results . '/part-results-a-1'], true, ['RUNNER_TEMP' => $temp]);
rtt_check($code === 0 && str_contains($output, "::group::First passes\n") && str_contains($output, "first output\n::endgroup::\nPassed: First passes, in ")
    && str_contains($output, 'Not on this path: Fifth, on the strict path: it runs only on the strict release path.')
    && str_contains($output, 'Setup A, part 1 of 2: 4 tests, 3 passed, 0 failed, 1 not on this path, in ')
    && preg_match('/^  passed +\d+ s  Sixth, in the checkout, with no input$/m', $output) === 1,
    'ci-tests.php run in GitHub Actions: each test\'s output is a group of the log; a strict test is not on this path off it; a test may run in the checkout, and reads no input', $output);
[$code, $output] = $ci(['run', '--setup', 'a', '--part', '1', '--parts', '2', '--tree', $tree], true, ['RUNNER_TEMP' => $temp, 'BMS_STRICT' => '1']);
rtt_check($code === 0 && str_contains($output, 'Not on this path: Fourth, off the strict path: it runs only off the strict release path.')
    && str_contains($output, "::group::Fifth, on the strict path\n") && str_contains($output, 'on the strict release path.'),
    'ci-tests.php run on the strict path runs the strict test instead of the one it replaces', $output);
[$code, $output] = $ci(['run', '--setup', 'a', '--test', 'second', '--tree', $tree], true, ['RUNNER_TEMP' => $temp]);
rtt_check($code === 1 && str_contains($output, '::error title=PHP 9.1 / Setup A%2C one test::Second fails failed, with exit code 3, after ')
    && str_contains($output, 'Setup A, one test: 1 tests, 0 passed, 1 failed'),
    'ci-tests.php run --test runs one test named by part of its name; in GitHub Actions a failure is an error annotation', $output);
[$code, $output] = $ci(['run', '--setup', 'a', '--test', 'exit 3', '--test', 'First passes', '--tree', $tree], false, ['RUNNER_TEMP' => $temp]);
rtt_check($code === 1 && str_contains($output, 'Setup A, 2 tests: 2 tests, 1 passed, 1 failed'),
    'ci-tests.php run --test names a test by its name, or by part of its commands', $output);
[$code, $output] = $ci(['run', '--setup', 'a', '--test', 'passes or fails', '--tree', $tree]);
rtt_check($code === 2 && str_contains($output, 'No test of a matches passes or fails'), 'ci-tests.php run --test that matches no test runs nothing and says so', $output);
[$code, $output] = $ci(['run', '--setup', 'a', '--test', 'th', '--tree', $tree]);
rtt_check($code === 2 && str_contains($output, 'th matches 5 tests of a; name one:'), 'ci-tests.php run --test that matches several tests runs nothing and lists them', $output);
[$code, $output] = $ci(['run', '--setup', 'a', '--part', '3', '--parts', '2', '--tree', $tree]);
rtt_check($code === 2 && str_contains($output, 'Part 3 of 2 does not exist.'), 'ci-tests.php run refuses a part the setup does not have', $output);

// verify, on results as actions/download-artifact puts them.
$verify = static function (array $records, string $name = 'PHP 9.1 / Setup A', array $extra = []) use ($ci, $work): array {
    $folder = bmr_temp_dir('test-ci-tests-verify');
    foreach ($records as $label => [$record, $status]) {
        mkdir($folder . '/' . $label);
        if ($record !== null) {
            file_put_contents($folder . '/' . $label . '/part.json', json_encode($record));
        }
        file_put_contents($folder . '/' . $label . '/job-status', $status . "\n");
    }
    $outputFile = $folder . '/github_output';
    [$code, $output] = $ci(array_merge(['verify', '--setup', 'a', '--name', $name], $extra, [$folder, '--github-output', $outputFile]));
    return [$code, $output, (string)@file_get_contents($outputFile)];
};
$part = static fn(int $number, array $names, string $result = 'passed', bool $strict = false, string $sha = 'abc'): array => ['setup' => 'a', 'name' => 'PHP 9.1 / Setup A', 'run' => 'all',
    'part' => $number, 'parts' => 2, 'strict' => $strict, 'package' => ['name' => 'bonumark-stream-v9.9.9', 'sha256' => $sha],
    'tests' => array_map(static fn(string $name): array => ['name' => $name, 'result' => $name === 'Fifth, on the strict path' ? 'not on this path' : $result, 'exit' => 0, 'seconds' => 1.0], $names)];
[$code, $output, $written] = $verify(['part-results-a-1' => [$part(1, $cutA[1]), 'success'], 'part-results-a-2' => [$part(2, $cutA[2]), 'success']]);
rtt_check($code === 0 && str_contains($output, 'Passed: every part passed, and each of the 7 tests of PHP 9.1 / Setup A ran in exactly one part.')
    && $written === "strict=0\npackage_sha256=abc\n",
    'ci-tests.php verify passes when every part passed and each test ran in exactly one part, and writes the path and the package', $output . $written);
[$code, $output] = $verify(['part-results-a-1' => [$part(1, $cutA[1]), 'success'], 'part-results-a-2' => [$part(2, $cutA[2], 'failed'), 'failure']]);
rtt_check($code === 1 && str_contains($output, 'Part 2 of 2\'s job ended with failure.') && str_contains($output, 'Part 2 of 2: Second fails failed.'),
    'ci-tests.php verify fails when a part failed, and names its failed tests', $output);
[$code, $output] = $verify(['part-results-a-1' => [$part(1, $cutA[1]), 'success']]);
rtt_check($code === 1 && str_contains($output, 'Part 2 of 2 left no results.') && str_contains($output, 'Second fails ran in no part.'),
    'ci-tests.php verify fails when a part left no results, and names the tests that ran in no part', $output);
[$code, $output] = $verify(['part-results-a-1' => [$part(1, $cutA[1]), 'success'], 'part-results-a-2' => [null, 'failure']]);
rtt_check($code === 1 && str_contains($output, 'part-results-a-2: its tests did not run, or left no results; its job ended with failure.'),
    'ci-tests.php verify fails when a part\'s job ended before its tests ran', $output);
[$code, $output] = $verify(['part-results-a-1' => [$part(1, array_merge($cutA[1], ['Second fails'])), 'success'], 'part-results-a-2' => [$part(2, $cutA[2]), 'success']]);
rtt_check($code === 1 && str_contains($output, 'Second fails ran in 2 parts: 1, 2.') && str_contains($output, 'Part 1 of 2 ran other tests than the cut gives it: also Second fails.'),
    'ci-tests.php verify fails when a test ran in two parts', $output);
[$code, $output] = $verify(['part-results-a-1' => [$part(1, array_merge($cutA[1], ['A test not in the list'])), 'success'], 'part-results-a-2' => [$part(2, $cutA[2]), 'success']]);
rtt_check($code === 1 && str_contains($output, 'A test not in the list ran, and is not a test of PHP 9.1 / Setup A in the list.'),
    'ci-tests.php verify fails when a part ran a test the list does not have', $output);
[$code, $output] = $verify(['part-results-a-1' => [$part(1, $cutA[1]), 'success'], 'part-results-a-2' => [$part(2, $cutA[2]), 'success']], 'PHP 9.2 / Setup B');
rtt_check($code === 1 && str_contains($output, 'This check is named PHP 9.2 / Setup B, and the list names the setup a PHP 9.1 / Setup A.'),
    'ci-tests.php verify fails when the check\'s name is not the setup\'s name in the list', $output);
[$code, $output, $written] = $verify(['part-results-a-1' => [$part(1, $cutA[1], 'passed', true, 'abc'), 'success'], 'part-results-a-2' => [$part(2, $cutA[2], 'passed', true, 'def'), 'success']]);
rtt_check($code === 0 && $written === "strict=1\npackage_sha256=\n" && str_contains($output, 'The parts tested packages with different SHA-256s'),
    'ci-tests.php verify writes no package when the parts tested different packages, as a rehearsal makes each its own commit', $output . $written);
// Work 66A: a run that rehearses the strict release steps passes only when
// every part ran on the strict release path.
[$code, $output, $written] = $verify(['part-results-a-1' => [$part(1, $cutA[1], 'passed', true, 'abc'), 'success'], 'part-results-a-2' => [$part(2, $cutA[2], 'passed', true, 'def'), 'success']], 'PHP 9.1 / Setup A', ['--expect-strict']);
rtt_check($code === 0 && $written === "strict=1\npackage_sha256=\n", 'ci-tests.php verify --expect-strict passes when every part ran on the strict release path', $output . $written);
[$code, $output] = $verify(['part-results-a-1' => [$part(1, $cutA[1]), 'success'], 'part-results-a-2' => [$part(2, $cutA[2]), 'success']], 'PHP 9.1 / Setup A', ['--expect-strict']);
rtt_check($code === 1 && str_contains($output, 'This run rehearses the strict release steps, and Part 1 of 2 and Part 2 of 2 did not decide strict: their tests ran off the strict release path.'),
    'ci-tests.php verify --expect-strict fails when no part decided strict, as each part of a rehearsal of main did, and names the parts', $output);
[$code, $output] = $verify(['part-results-a-1' => [$part(1, $cutA[1], 'passed', true), 'success'], 'part-results-a-2' => [$part(2, $cutA[2]), 'success']], 'PHP 9.1 / Setup A', ['--expect-strict']);
rtt_check($code === 1 && str_contains($output, 'This run rehearses the strict release steps, and Part 2 of 2 did not decide strict: its tests ran off the strict release path.'),
    'ci-tests.php verify --expect-strict fails when one part did not decide strict, and names it', $output);

// The list and the workflow.
$broken = $fixture;
$broken['tests'][1]['seconds'] = ['b' => 40, 'a' => 40];
$broken['tests'][2]['instead of'] = ['First passes'];
$broken['tests'][3]['name'] = 'First passes';
[$code, $output] = $ci(['check', '--list', $writeList($broken), '--workflow', $work . '/no-workflow.yml']);
rtt_check($code === 1 && str_contains($output, 'test 2 (Second fails) needs seconds: for each setup it runs in')
    && str_contains($output, 'test 3 (Third, in A only, with a variable): instead of is a list of test names, on a test that runs only on the strict path'),
    'ci-tests.php check refuses a list whose seconds are not its setups\', in order, or whose instead of is not on a strict test', $output);
unset($broken['tests'][1]['seconds'], $broken['tests'][2]['instead of']);
$broken['tests'][1]['seconds'] = $seconds(40, 40);
[$code, $output] = $ci(['check', '--list', $writeList($broken), '--workflow', $work . '/no-workflow.yml']);
rtt_check($code === 1 && str_contains($output, 'a has two tests named First passes') && str_contains($output, 'b has two tests named First passes'),
    'ci-tests.php check refuses two tests of a setup with one name', $output);
$checkWorkflow = static function (callable $change, ?string $of = null) use ($ci, $work): array {
    $of ??= bmr_root() . '/scripts/release/ci-tests.json';
    $file = $work . '/workflow-' . bin2hex(random_bytes(4)) . '.yml';
    file_put_contents($file, $change("jobs:\n  php-database-parts:\n    strategy:\n      matrix: \${{ fromJSON(needs.path-filter.outputs.parts) }}\n    steps:\n"
        . "      - run: php scripts/release/ci-tests.php plan --setup x --run \"\$BMS_CI_RUN\" --part 1\n"
        . "        run: php scripts/release/ci-tests.php plan --setup x --run \"\$BMS_CI_RUN\" --part 1\n"
        . "        run: php scripts/release/ci-tests.php run --setup x --run \"\$BMS_CI_RUN\" --part 1\n"
        . "  php-database-matrix:\n    strategy:\n      matrix: \${{ fromJSON(needs.path-filter.outputs.setups) }}\n    steps:\n"
        . "        run: php scripts/release/ci-tests.php verify --setup x --run \"\$BMS_CI_RUN\" --name y\n"
        . "  php-jit:\n    steps:\n        run: php scripts/release/ci-tests.php run --setup x --test 'Run editor recovery HTTP regression test' --test 'Run editor recovery differential browser test'\n"));
    return $ci(['check', '--workflow', $file, '--list', $of]);
};
[$code, $output] = $checkWorkflow(static fn(string $text): string => $text);
rtt_check($code === 0 && str_contains($output, 'and the workflow runs the setups and parts the path filter gives it'), 'ci-tests.php check passes a workflow whose jobs are those the path filter gives', $output);
foreach ([
    ['matrix: ${{ fromJSON(needs.path-filter.outputs.parts) }}', "matrix:\n        setup: [a]", 'the workflow has 0 jobs whose matrix is the parts the path filter gives, not one', 'its own parts'],
    ['matrix: ${{ fromJSON(needs.path-filter.outputs.setups) }}', "matrix:\n        setup: [a]", 'the workflow has 0 jobs whose matrix is the setups the path filter gives, not one', 'its own setups\' checks'],
    ["--test 'Run editor recovery HTTP regression test'", "--test 'Run Editor Recovery'", 'the workflow\'s JIT jobs have to run Run editor recovery HTTP regression test and Run editor recovery differential browser test, by the names the list gives them', 'a JIT job that names another test'],
    [" --test 'Run editor recovery differential browser test'", '', 'and it names Run editor recovery HTTP regression test', 'a JIT job that leaves one of its tests out'],
    ['verify --setup x --run "$BMS_CI_RUN"', 'verify --setup x', 'the workflow does not run ci-tests.php verify once, with --run "$BMS_CI_RUN"', 'a check that isn\'t told what the run holds'],
] as [$from, $to, $says, $what]) {
    [$code, $output] = $checkWorkflow(static fn(string $text): string => str_replace($from, $to, $text));
    rtt_check($code === 1 && str_contains($output, $says), 'ci-tests.php check fails on a workflow with ' . $what, $output);
}
[$code, $output] = $checkWorkflow(static fn(string $text): string => $text, $writeList(json_decode(str_replace('"Run editor recovery HTTP regression test"', '"Run Editor Recovery"', (string)file_get_contents(bmr_root() . '/scripts/release/ci-tests.json')), true)));
rtt_check($code === 1 && str_contains($output, 'by the names the list gives them, and it names Run editor recovery HTTP regression test and Run editor recovery differential browser test'), 'ci-tests.php check fails where the list has another name for a test of the JIT jobs', $output);

// Work 95: a pull request's run, which has some of the setups, and a test
// only when the files it is for have changed.
$pull = $fixture;
$pull['files'] = ['tools' => ['what' => 'the tools', 'paths' => ['scripts/release/ci-*']], 'more' => ['what' => 'more', 'paths' => ['admin/', 'scripts/smoke-test.php']]];
$pull['tests'][] = ['name' => 'Eighth, for the tools', 'seconds' => ['a' => 60, 'b' => 60], 'when' => 'tools', 'run' => ['true']];
$pull['tests'][] = ['name' => 'Ninth, in B, and in a pull request in A', 'seconds' => ['b' => 70, 'a' => 70], 'setups' => ['b'], 'pull_request_setups' => ['a'], 'when' => 'more', 'run' => ['true']];
$pullList = $writeList($pull);
$named = static function (string $setup, string $run) use ($ci, $pullList): array {
    [$code, $output] = $ci(['list', '--setup', $setup, '--run', $run, '--json', '--list', $pullList]);
    return $code === 0 ? array_map(static fn(array $test): string => strtok($test['name'], ', '), json_decode($output, true)['tests']) : ['exit ' . $code . ': ' . $output];
};
$always = ['First', 'Second', 'Third', 'Fourth', 'Fifth', 'Sixth', 'Seventh'];
rtt_check($named('a', 'all') === array_merge($always, ['Eighth']) && $named('b', 'all') === array_merge(array_diff($always, ['Third']), ['Eighth', 'Ninth'])
    && $named('a', 'pull-request') === $always && $named('a', 'pull-request+tools') === array_merge($always, ['Eighth']) && $named('a', 'pull-request+more') === array_merge($always, ['Ninth'])
    && $named('a', 'pull-request+more+tools') === array_merge($always, ['Eighth', 'Ninth']) && str_contains($named('b', 'pull-request')[0], 'exit 2: The run pull-request does not have the setup b. Its setups: a.'),
    'ci-tests.php list --run: a pull request has the setups with pull_request_parts, a test for some files only when they changed, and a test of another setup where the list moves it to',
    json_encode([$named('b', 'all'), $named('a', 'pull-request+more'), $named('b', 'pull-request')]));
[$code, $output] = $ci(['check', '--list', $pullList, '--workflow', $work . '/no-workflow.yml']);
rtt_check($code === 0 && str_contains($output, 'The list holds 9 tests for 2 setups; in each of the 5 kinds of run every setup\'s parts hold each of its tests once'), 'ci-tests.php check goes through every kind of run', $output);
$pullResults = $work . '/pull-results';
foreach ([1, 2] as $number) {
    [$code, $output] = $ci(['run', '--setup', 'a', '--run', 'pull-request+more', '--part', (string)$number, '--parts', '2', '--tree', $tree, '--results', $pullResults . '/' . $number, '--list', $pullList], false, ['RUNNER_TEMP' => $temp]);
    file_put_contents($pullResults . '/' . $number . '/job-status', "success\n");
}
$passing = static function (string $run, ?callable $change = null) use ($ci, $pullResults, $pullList): array {
    $folder = bmr_temp_dir('test-ci-tests-pull');
    foreach ([1, 2] as $number) {
        mkdir($folder . '/' . $number);
        $record = json_decode((string)file_get_contents($pullResults . '/' . $number . '/part.json'), true);
        // The fixture's second test fails on purpose.
        $record['tests'] = array_map(static fn(array $test): array => ($test['result'] === 'failed' ? ['result' => 'passed'] : []) + $test, $record['tests']);
        file_put_contents($folder . '/' . $number . '/part.json', json_encode($change === null ? $record : $change($record)));
        file_put_contents($folder . '/' . $number . '/job-status', "success\n");
    }
    return $ci(['verify', '--setup', 'a', '--run', $run, '--name', 'PHP 9.1 / Setup A', $folder, '--list', $pullList]);
};
[$code, $output] = $passing('pull-request+more');
rtt_check($code === 0 && str_contains($output, 'Left out of this run: Eighth, for the tools. The change touches none of the files it is for: the tools.')
    && str_contains($output, 'Passed: every part passed, and each of the 8 tests of PHP 9.1 / Setup A ran in exactly one part. 1 left out of this run, as named above.'),
    'ci-tests.php verify passes a pull request\'s run, and names the test it left out', $output);
[$code, $output] = $passing('pull-request+more+tools');
rtt_check($code === 1 && str_contains($output, 'Part 1 of 2 ran the tests of "pull-request+more", and this check is of the run pull-request+more+tools.') && str_contains($output, 'Eighth, for the tools ran in no part.'),
    'ci-tests.php verify fails when the parts left out a test this run has', $output);
[$code, $output] = $passing('all');
rtt_check($code === 1 && str_contains($output, 'and this check is of the run all.'), 'ci-tests.php verify fails when the parts were a pull request\'s and the run is of every setup', $output);
[$code, $output] = $passing('pull-request+more', static fn(array $record): array => ['parts' => 3] + $record);
rtt_check($code === 1 && str_contains($output, 'The parts say that PHP 9.1 / Setup A has 3, and the list gives it 2 in the run pull-request+more.'), 'ci-tests.php verify fails when a setup was cut into another number of parts than the list gives it', $output);
foreach ([
    'a group that names a folder without its slash' => [static function (array $list): array { $list['files']['more']['paths'][0] = 'admin'; return $list; }, 'files more names admin, and no path that a change could name matches it. A folder is named from the top one, with a slash at its end'],
    'a group that names a folder otherwise than Git does' => [static function (array $list): array { $list['files']['more']['paths'][0] = './admin/'; return $list; }, 'files more names ./admin/, and no path that a change could name matches it'],
    'a group without the script of a test that is for it' => [static function (array $list): array { $list['tests'][7]['run'] = ['php scripts/release/ci-tests.php check', 'php scripts/layout-test.php']; return $list; }, 'Eighth, for the tools runs scripts/layout-test.php, and files tools, which it is for, does not name that'],
    'a group whose pattern names no file' => [static function (array $list): array { $list['files']['more']['paths'][] = 'scripts/no-such-*'; return $list; }, 'files more names scripts/no-such-*, and no path that a change could name matches it'],
    'a test no pull request runs' => [static function (array $list): array { unset($list['tests'][8]['pull_request_setups']); $list['tests'][8]['seconds'] = ['b' => 70]; return $list; }, 'no setup of a pull request runs Ninth, in B, and in a pull request in A, whatever the pull request changes'],
    'a test for files the list doesn\'t name' => [static function (array $list): array { $list['tests'][7]['when'] = 'others'; return $list; }, 'test 8 (Eighth, for the tools): when names a group of files the list does not have'],
    'a pull request\'s setup that no pull request has' => [static function (array $list): array { $list['tests'][7]['pull_request_setups'] = ['b']; return $list; }, 'test 8 (Eighth, for the tools): no pull request runs b'],
    'a setup without a server' => [static function (array $list): array { unset($list['setups']['b']['database_image']); return $list; }, 'setup "b" needs database_image'],
    'a setup with no part' => [static function (array $list): array { $list['setups']['b']['parts'] = 0; return $list; }, 'setup "b" has a wrong value for parts'],
] as $what => [$change, $says]) {
    [$code, $output] = $ci(['check', '--list', $writeList($change($pull)), '--workflow', $work . '/no-workflow.yml']);
    rtt_check($code === 1 && str_contains($output, $says), 'ci-tests.php check refuses ' . $what, $output);
}

fwrite(STDOUT, "\nRelease tools test: {$passes} passed, {$failures} failed.\n");
exit($failures > 0 ? 1 : 0);
