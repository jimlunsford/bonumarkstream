<?php
/**
 * The ledger of delivered builds, BUILDS.json: check it, or add to it.
 *
 *   php scripts/release/ledger.php --check [--base REVISION] [--strict] [--fetch] [--tree TREE]
 *   php scripts/release/ledger.php --add COMMIT [--zip DELIVERED.zip] [--to RELEASE]... [--date YYYY-MM-DD] [--proof TEXT] [--tree TREE]
 *   php scripts/release/ledger.php --add-place VERSION RELEASE [--tree TREE]
 *
 * BUILDS.json lists every build delivered anywhere, oldest first, one entry
 * per ZIP:
 *
 *   version         the VERSION inside the ZIP
 *   zip             the ZIP's file name
 *   sha256, size    the ZIP's SHA-256 and its size in bytes
 *   build_commit    the commit scripts/release/build.sh reproduces the ZIP
 *                   from; null only for a build from before this ledger
 *                   that no commit reproduces
 *   date            the day it was delivered, in UTC; for an older build
 *                   whose delivery was not dated, its build commit's day
 *   delivered_to    the GitHub releases that carry the ZIP, each named
 *                   "GitHub release v" and a tag of the entry's version,
 *                   such as "GitHub release v0.8.3"; empty when none does
 *   proof           how the entry is known
 *   reused_version  true only on a build from before this ledger that
 *                   reused an earlier build's version with other bytes
 *
 * The ledger records only what is public. Where a build is installed is
 * private and stays out of the repository, so delivered_to takes nothing
 * but a GitHub release. The ledger is repository-only: .gitattributes
 * export-ignores it, so adding an entry never changes a package's bytes.
 * An entry never changes and is never removed; the one exception is a
 * GitHub release added to the end of its delivered_to when one carries the
 * same ZIP later.
 *
 * --check fails when:
 *
 * - BUILDS.json is not a ledger: a field is missing, unknown or malformed,
 *   delivered_to names anything but a GitHub release of its entry's
 *   version, versions do not rise, two entries have one SHA-256, or the
 *   text is not as this tool writes it;
 * - with --base, against the base commit: an entry of its ledger changed or
 *   disappeared; a new entry names no build commit, marks a reused version,
 *   or is not what build.sh makes of its build commit; or VERSION changed to
 *   a version its ledger holds, or to one not greater than its last;
 * - with --strict: VERSION names a build in the ledger, and the package this
 *   commit builds holds other files than that build, or its build commit no
 *   longer reproduces it. This is how a strict build of a delivered version
 *   that would produce other bytes fails: git archive stamps a ZIP with the
 *   commit it is built from, so the bytes are compared by rebuilding the
 *   build commit, and the files by comparing the two commits' packages.
 *
 * A base without BUILDS.json is the ledger's creation: every entry is new,
 * and the entries from before the ledger may have no build commit.
 * --fetch fetches a commit that is not here from origin, alone, as CI needs.
 *
 * --add builds COMMIT with build.sh and appends its entry. With --zip, the
 * delivered ZIP must be the same bytes. --add-place adds RELEASE, a GitHub
 * release that carries the same ZIP, to the delivered_to of VERSION's
 * entry. Both refuse any other place, and both write BUILDS.json for you to
 * commit.
 *
 * Exit codes: 0 passed or written, 1 failed or refused, 2 usage.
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

const BMR_LEDGER_FIELDS = ['version', 'zip', 'sha256', 'size', 'build_commit', 'date', 'delivered_to', 'proof', 'reused_version'];
const BMR_LEDGER_ABOUT = 'Every Bonumark Stream build delivered anywhere, oldest first, with only what is public: where a build is installed is private and stays out of the repository, so delivered_to names only GitHub releases. Repository-only: .gitattributes export-ignores this file, so an entry never changes a package\'s bytes. An entry never changes and is never removed, except that a GitHub release may be added to the end of its delivered_to. scripts/release/ledger.php writes and checks it.';

function bmr_ledger_usage(): never
{
    bmr_fail("Usage:\n"
        . "  php scripts/release/ledger.php --check [--base REVISION] [--strict] [--fetch] [--tree TREE]\n"
        . "  php scripts/release/ledger.php --add COMMIT [--zip DELIVERED.zip] [--to RELEASE]... [--date YYYY-MM-DD] [--proof TEXT] [--tree TREE]\n"
        . "  php scripts/release/ledger.php --add-place VERSION RELEASE [--tree TREE]\n"
        . "RELEASE is a GitHub release that carries the ZIP, named as \"GitHub release vVERSION\". Where a build is installed is private: the ledger takes no other place.", 2);
}

/** The ledger's text, as this tool writes it: fields in their order, two-space JSON, a final newline. */
function bmr_ledger_json(array $builds): string
{
    $entries = [];
    foreach ($builds as $build) {
        $entry = [];
        foreach (BMR_LEDGER_FIELDS as $field) {
            if (array_key_exists($field, $build)) {
                $entry[$field] = $build[$field];
            }
        }
        $entries[] = $entry;
    }
    $json = json_encode(['about' => BMR_LEDGER_ABOUT, 'builds' => $entries], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    return (string)preg_replace_callback('/^( +)/m', static fn(array $match): string => str_repeat(' ', intdiv(strlen($match[1]), 2)), $json) . "\n";
}

/**
 * Whether $place names a GitHub release of $version: "GitHub release v" and
 * the version, with an optional suffix such as -readme-refresh. Where a
 * build is installed is private, so no other place goes in the ledger.
 */
function bmr_ledger_is_release(string $place, string $version): bool
{
    return preg_match('/^GitHub release v(\d+\.\d+\.\d+)(?:-[0-9A-Za-z][0-9A-Za-z.-]*)?$/D', $place, $match) === 1 && $match[1] === $version;
}

/** The problems with one entry; $history allows what only a build from before the ledger may have. */
function bmr_ledger_entry_problems(mixed $build, string $label, bool $history): array
{
    if (!is_array($build) || array_is_list($build)) {
        return [$label . ' is not an object.'];
    }
    $problems = [];
    foreach (array_diff(array_keys($build), BMR_LEDGER_FIELDS) as $field) {
        $problems[] = $label . ' has a field the ledger does not have: ' . $field . '.';
    }
    foreach (array_diff(array_slice(BMR_LEDGER_FIELDS, 0, -1), array_keys($build)) as $field) {
        $problems[] = $label . ' has no ' . $field . '.';
    }
    $version = $build['version'] ?? null;
    if (!is_string($version) || !bmr_version_valid($version)) {
        $problems[] = $label . ': version is not a version such as 1.2.3.';
        $version = '';
    }
    $zip = $build['zip'] ?? null;
    $zipPattern = $history ? '/^bonumark-stream-v' . preg_quote($version, '/') . '(?:-[a-z0-9]+)*\.zip$/D' : '/^bonumark-stream-v' . preg_quote($version, '/') . '\.zip$/D';
    if (!is_string($zip) || preg_match($zipPattern, $zip) !== 1) {
        $problems[] = $label . ': zip should be bonumark-stream-v' . $version . '.zip, the name build.sh gives it.';
    }
    if (!is_string($build['sha256'] ?? null) || preg_match('/^[0-9a-f]{64}$/D', $build['sha256']) !== 1) {
        $problems[] = $label . ': sha256 is not 64 lowercase hexadecimal digits.';
    }
    if (!is_int($build['size'] ?? null) || $build['size'] <= 0) {
        $problems[] = $label . ': size is not a number of bytes.';
    }
    $commit = $build['build_commit'] ?? null;
    if (!($commit === null && $history) && (!is_string($commit) || preg_match('/^[0-9a-f]{40}$/D', $commit) !== 1)) {
        $problems[] = $label . ': build_commit is not a full commit id' . ($history ? ' or null' : '; a new entry names the commit build.sh built it from') . '.';
    }
    $date = $build['date'] ?? null;
    $day = is_string($date) ? DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC')) : false;
    if ($day === false || $day->format('Y-m-d') !== $date) {
        $problems[] = $label . ': date is not a day such as 2026-12-06.';
    }
    $places = $build['delivered_to'] ?? null;
    if (!is_array($places) || !array_is_list($places) || in_array(false, array_map(static fn(mixed $place): bool => is_string($place) && trim($place) === $place && $place !== '', $places), true)
        || count(array_unique($places)) !== count($places)) {
        $problems[] = $label . ': delivered_to is not a list of distinct GitHub releases.';
    } else {
        $version = is_string($build['version'] ?? null) ? $build['version'] : '';
        foreach ($places as $place) {
            if (!bmr_ledger_is_release($place, $version)) {
                // The value is not repeated here: it may name a place that is private.
                $problems[] = $label . ': delivered_to holds something other than a GitHub release of its version, such as "GitHub release v' . ($version !== '' ? $version : '1.2.3')
                    . '". Where a build is installed is private and stays out of the repository.';
                break;
            }
        }
    }
    if (!is_string($build['proof'] ?? null) || trim($build['proof']) === '') {
        $problems[] = $label . ': proof is empty.';
    }
    if (array_key_exists('reused_version', $build) && ($build['reused_version'] !== true || !$history)) {
        $problems[] = $label . ': reused_version may only be true, on a build from before the ledger; a new build never reuses a version.';
    }
    return $problems;
}

/**
 * Read a ledger's text.
 *
 * @return array{builds:?list<array<string,mixed>>,problems:list<string>}
 */
function bmr_ledger_parse(string $text, string $label, bool $history): array
{
    try {
        $ledger = json_decode($text, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        return ['builds' => null, 'problems' => [$label . ' is not JSON: ' . $e->getMessage() . '.']];
    }
    if (!is_array($ledger) || array_is_list($ledger) || !is_array($ledger['builds'] ?? null) || !array_is_list($ledger['builds'])) {
        return ['builds' => null, 'problems' => [$label . ' is not a ledger of delivered builds: it has no "builds" list.']];
    }
    $problems = [];
    foreach (array_diff(array_keys($ledger), ['about', 'builds']) as $key) {
        $problems[] = $label . ' has a key the ledger does not have: ' . $key . '.';
    }
    $builds = $ledger['builds'];
    $seen = [];
    $versions = [];
    foreach ($builds as $index => $build) {
        $entryLabel = $label . ' entry ' . ($index + 1) . (is_array($build) && is_string($build['version'] ?? null) ? ' (' . $build['version'] . ')' : '');
        $entryProblems = bmr_ledger_entry_problems($build, $entryLabel, $history);
        $problems = array_merge($problems, $entryProblems);
        if ($entryProblems !== []) {
            continue;
        }
        if (isset($seen[$build['sha256']])) {
            $problems[] = $entryLabel . ' has the SHA-256 of entry ' . $seen[$build['sha256']] . ': one ZIP has one entry, with every GitHub release that carries it.';
        }
        $seen[$build['sha256']] = $index + 1;
        $highest = '';
        foreach ($versions as $earlier) {
            $highest = $highest === '' || bmr_version_compare($earlier, $highest) > 0 ? $earlier : $highest;
        }
        if (!empty($build['reused_version'])) {
            if (!in_array($build['version'], $versions, true)) {
                $problems[] = $entryLabel . ' marks a reused version, but no earlier entry has version ' . $build['version'] . '.';
            }
        } elseif ($highest !== '' && bmr_version_compare($build['version'], $highest) <= 0) {
            $problems[] = $entryLabel . ': versions rise from entry to entry, and ' . $build['version'] . ' is not greater than ' . $highest . '.';
        }
        $versions[] = $build['version'];
    }
    if ($problems === [] && bmr_ledger_json($builds) !== $text) {
        $problems[] = $label . ' is not written as scripts/release/ledger.php writes it: the "about" text it gives, fields in the order version, zip, sha256, size, build_commit, date, delivered_to, proof, reused_version, two-space JSON, and a final newline.';
    }
    return ['builds' => $builds, 'problems' => $problems];
}

/** The last entry for $version, or null. */
function bmr_ledger_entry(array $builds, string $version): ?array
{
    $found = null;
    foreach ($builds as $build) {
        if (($build['version'] ?? '') === $version) {
            $found = $build;
        }
    }
    return $found;
}

/**
 * Whether build.sh makes $build's ZIP from its build commit; adds what is
 * wrong to $problems. Builds are remembered, so each commit is built once.
 */
function bmr_ledger_reproduces(string $tree, array $build, string $label, bool $fetch, array &$problems): bool
{
    static $built = [];
    $commit = bmr_resolve_commit($tree, (string)$build['build_commit'], $fetch);
    if ($commit === '') {
        $problems[] = $label . ': its build commit ' . $build['build_commit'] . ' is not in this repository' . ($fetch ? ', and origin did not give it' : '; --fetch fetches it from origin') . '.';
        return false;
    }
    $result = $built[$commit] ??= bmr_build($tree, $commit, null, $fetch);
    if (!$result['ok']) {
        $problems[] = $label . ': build.sh could not build ' . $commit . ":\n    " . str_replace("\n", "\n    ", $result['error']);
        return false;
    }
    $wrong = [];
    if ($result['name'] !== $build['zip'] && empty($build['reused_version'])) {
        $wrong[] = 'it is named ' . $result['name'];
    }
    if ($result['sha256'] !== $build['sha256']) {
        $wrong[] = 'its SHA-256 is ' . $result['sha256'];
    }
    if ($result['size'] !== $build['size']) {
        $wrong[] = 'it is ' . $result['size'] . ' bytes';
    }
    if ($wrong !== []) {
        $problems[] = $label . ': build.sh does not reproduce it from ' . $commit . ': ' . implode(', ', $wrong) . '.';
        return false;
    }
    fwrite(STDOUT, 'Reproduced ' . $build['zip'] . ' from ' . substr($commit, 0, 12) . ': SHA-256 ' . $result['sha256'] . ', ' . $result['size'] . " bytes.\n");
    return true;
}

$arguments = array_slice($argv, 1);
$mode = '';
$tree = bmr_root();
$baseRevision = null;
$strict = false;
$fetch = false;
$addCommit = '';
$deliveredZip = '';
$places = [];
$date = '';
$proof = '';
$placeVersion = '';
$place = '';
for ($index = 0; $index < count($arguments); $index++) {
    $argument = $arguments[$index];
    $value = static function () use ($arguments, &$index, $argument): string {
        if (!isset($arguments[$index + 1])) {
            bmr_ledger_usage();
        }
        return $arguments[++$index];
    };
    switch ($argument) {
        case '--check':
        case '--add':
        case '--add-place':
            if ($mode !== '') {
                bmr_ledger_usage();
            }
            $mode = $argument;
            if ($argument === '--add') {
                $addCommit = $value();
            } elseif ($argument === '--add-place') {
                $placeVersion = $value();
                $place = $value();
            }
            break;
        case '--base':
            $baseRevision = $value();
            break;
        case '--strict':
            $strict = true;
            break;
        case '--fetch':
            $fetch = true;
            break;
        case '--tree':
            $tree = rtrim($value(), '/');
            break;
        case '--zip':
            $deliveredZip = $value();
            break;
        case '--to':
            $places[] = trim($value());
            break;
        case '--date':
            $date = $value();
            break;
        case '--proof':
            $proof = trim($value());
            break;
        default:
            bmr_ledger_usage();
    }
}
if ($mode === '' || ($mode !== '--check' && ($baseRevision !== null || $strict || $fetch)) || ($mode !== '--add' && ($deliveredZip !== '' || $places !== [] || $date !== '' || $proof !== ''))) {
    bmr_ledger_usage();
}
if (!is_dir($tree) || !bmr_is_git_checkout($tree)) {
    bmr_fail($tree . ' is not the top folder of a Git checkout.', 2);
}
$ledgerPath = $tree . '/' . BMR_LEDGER;
$text = is_file($ledgerPath) ? (string)file_get_contents($ledgerPath) : null;

if ($mode === '--add' || $mode === '--add-place') {
    if ($text === null) {
        bmr_fail(BMR_LEDGER . ' is missing in ' . $tree . '.');
    }
    $ledger = bmr_ledger_parse($text, BMR_LEDGER, true);
    if ($ledger['problems'] !== []) {
        bmr_fail("Refused: fix the ledger first.\n  " . implode("\n  ", $ledger['problems']));
    }
    $builds = $ledger['builds'];

    if ($mode === '--add-place') {
        $found = null;
        foreach ($builds as $index => $build) {
            if ($build['version'] === $placeVersion) {
                $found = $index;
            }
        }
        $place = trim($place);
        if ($found === null || $place === '') {
            bmr_fail($found === null ? 'Refused: the ledger has no build of version ' . $placeVersion . '.' : 'Refused: name the GitHub release.', $found === null ? 1 : 2);
        }
        if (!bmr_ledger_is_release($place, $builds[$found]['version'])) {
            bmr_fail('Refused: --add-place records only a GitHub release that carries the ZIP, named as "GitHub release v' . $builds[$found]['version']
                . '". Where a build is installed is private and stays out of the repository.');
        }
        if (in_array($place, $builds[$found]['delivered_to'], true)) {
            bmr_fail('Refused: ' . $builds[$found]['zip'] . ' is already recorded as delivered to ' . $place . '.');
        }
        $builds[$found]['delivered_to'][] = $place;
        file_put_contents($ledgerPath, bmr_ledger_json($builds));
        fwrite(STDOUT, 'Recorded ' . $builds[$found]['zip'] . ' as delivered to ' . $place . ' in ' . $ledgerPath . ". Commit it.\n");
        exit(0);
    }

    $commit = bmr_resolve_commit($tree, $addCommit);
    if ($commit === '') {
        bmr_fail('Refused: no commit ' . $addCommit . ' in ' . $tree . '.');
    }
    $date = $date === '' ? gmdate('Y-m-d') : $date;
    $result = bmr_build($tree, $commit);
    if (!$result['ok']) {
        bmr_fail('Refused: build.sh could not build ' . $commit . ":\n" . $result['error']);
    }
    if ($deliveredZip !== '') {
        $deliveredSha256 = is_file($deliveredZip) ? (string)hash_file('sha256', $deliveredZip) : '';
        if ($deliveredSha256 !== $result['sha256']) {
            bmr_fail('Refused: ' . $deliveredZip . ' is not the ZIP build.sh makes of ' . $commit . ($deliveredSha256 === '' ? ': it is not a readable file.' : ': its SHA-256 is ' . $deliveredSha256 . ', and the build\'s is ' . $result['sha256'] . '.'));
        }
    }
    $entry = [
        'version' => $result['version'],
        'zip' => $result['name'],
        'sha256' => $result['sha256'],
        'size' => $result['size'],
        'build_commit' => $commit,
        'date' => $date,
        'delivered_to' => array_values(array_unique($places)),
        'proof' => $proof !== '' ? $proof : 'scripts/release/build.sh reproduces it from the build commit' . ($deliveredZip !== '' ? ', and the delivered ZIP had the same SHA-256.' : '.'),
    ];
    $problems = bmr_ledger_parse(bmr_ledger_json(array_merge($builds, [$entry])), BMR_LEDGER, true)['problems'];
    $problems = array_merge($problems, bmr_ledger_entry_problems($entry, 'The new entry', false));
    if (($found = bmr_ledger_entry($builds, $entry['version'])) !== null) {
        $problems[] = 'Version ' . $entry['version'] . ' is already in the ledger, as ' . $found['zip'] . ' (SHA-256 ' . $found['sha256'] . '). A delivered version keeps its bytes; to record a GitHub release that carries it, use --add-place.';
    }
    if ($problems !== []) {
        bmr_fail("Refused:\n  " . implode("\n  ", array_unique($problems)));
    }
    file_put_contents($ledgerPath, bmr_ledger_json(array_merge($builds, [$entry])));
    fwrite(STDOUT, 'Added ' . $entry['zip'] . ' (SHA-256 ' . $entry['sha256'] . ', ' . $entry['size'] . ' bytes, built from ' . $commit . ') to ' . $ledgerPath . ". Commit it.\n");
    exit(0);
}

// --check
$problems = [];
if ($text === null) {
    bmr_fail('FAIL ' . BMR_LEDGER . ' is missing.');
}
$base = '';
$baseBuilds = null;
if ($baseRevision !== null) {
    $base = bmr_resolve_commit($tree, $baseRevision, $fetch);
    if ($base === '') {
        bmr_fail('FAIL the base ' . ($baseRevision === '' ? '(none given)' : $baseRevision) . ' names no commit here' . ($fetch ? ', and origin did not give it' : '; --fetch fetches it from origin') . '. The ledger cannot be compared with it.');
    }
    $baseText = bmr_file_at($tree, $base, BMR_LEDGER);
    if ($baseText !== null) {
        $baseLedger = bmr_ledger_parse($baseText, 'The base\'s ' . BMR_LEDGER, true);
        $baseBuilds = $baseLedger['builds'] ?? [];
    }
}
$creating = $baseRevision !== null && $baseBuilds === null;
$ledger = bmr_ledger_parse($text, BMR_LEDGER, true);
$problems = $ledger['problems'];
$builds = $ledger['builds'] ?? [];
$version = bmr_tree_version($tree);
fwrite(STDOUT, BMR_LEDGER . ': ' . count($builds) . ' builds, the last ' . (bmr_ledger_last_version($builds) ?: 'none') . '. VERSION: ' . $version . ".\n");

if ($baseRevision !== null && $ledger['builds'] !== null) {
    fwrite(STDOUT, 'Base: ' . $base . ($creating ? ', which has no ledger: this change creates it.' : ', whose ledger has ' . count($baseBuilds) . ' builds.') . "\n");
    $known = $creating ? 0 : count($baseBuilds);
    foreach (array_slice($baseBuilds ?? [], 0, $known) as $index => $old) {
        $label = 'Entry ' . ($index + 1) . ' (' . ($old['version'] ?? '?') . ', ' . ($old['zip'] ?? '?') . ')';
        $new = $builds[$index] ?? null;
        if (!is_array($new)) {
            $problems[] = $label . ' is gone. An entry is never removed.';
            continue;
        }
        $changed = [];
        foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $field) {
            if ($field === 'delivered_to' && is_array($old[$field] ?? null) && is_array($new[$field] ?? null)) {
                if (array_slice($new[$field], 0, count($old[$field])) !== $old[$field]) {
                    $changed[] = 'delivered_to (a GitHub release may only be added after the others)';
                }
            } elseif (($old[$field] ?? null) !== ($new[$field] ?? null)) {
                $changed[] = $field;
            }
        }
        if ($changed !== []) {
            $problems[] = $label . ' changed: ' . implode(', ', $changed) . '. An entry never changes, except for a GitHub release added to its delivered_to.';
        }
    }
    foreach (array_slice($builds, $known, null, true) as $index => $build) {
        if (!is_array($build)) {
            continue;
        }
        $label = 'New entry ' . ($index + 1) . ' (' . ($build['version'] ?? '?') . ')';
        if (!$creating) {
            $problems = array_merge($problems, bmr_ledger_entry_problems($build, $label, false));
            if (!empty($build['reused_version']) || !is_string($build['build_commit'] ?? null)) {
                continue;
            }
        }
        if (is_string($build['build_commit'] ?? null) && preg_match('/^[0-9a-f]{40}$/D', $build['build_commit']) === 1 && is_string($build['sha256'] ?? null)) {
            bmr_ledger_reproduces($tree, $build, $label, $fetch, $problems);
        }
    }

    $baseVersion = trim((string)bmr_file_at($tree, $base, 'VERSION'));
    if ($baseVersion !== $version) {
        $earlier = $creating
            ? array_values(array_filter($builds, static fn(array $build): bool => !($build['version'] === $version && is_string($build['build_commit'] ?? null))))
            : $baseBuilds;
        $last = bmr_ledger_last_version($earlier);
        fwrite(STDOUT, 'VERSION changed from ' . ($baseVersion === '' ? 'none' : $baseVersion) . ' to ' . $version . ".\n");
        if (bmr_ledger_entry($earlier, $version) !== null) {
            $problems[] = 'VERSION changed to ' . $version . ', which the ledger already holds as a delivered build. A delivered number is never used for other bytes: bump to a version greater than ' . $last . '.';
        } elseif ($last !== '' && bmr_version_compare($version, $last) <= 0) {
            $problems[] = 'VERSION changed to ' . $version . ', which is not greater than ' . $last . ', the last version in the ledger.';
        }
    }
}

if ($strict && $ledger['builds'] !== null) {
    $build = bmr_ledger_entry($builds, $version);
    if ($build === null) {
        fwrite(STDOUT, 'Strict: VERSION ' . $version . " is not in the ledger: no build of it has been delivered. When one is, add it with --add.\n");
    } else {
        $label = 'Strict: VERSION ' . $version . ' names ' . $build['zip'] . ', a delivered build,';
        if (!is_string($build['build_commit'] ?? null)) {
            $problems[] = $label . ' and no commit reproduces it, so this package cannot be shown to hold its files. Bump the version.';
        } elseif (bmr_ledger_reproduces($tree, $build, $label, $fetch, $problems)) {
            $head = trim(bmr_git($tree, ['rev-parse', 'HEAD']));
            $commit = bmr_resolve_commit($tree, $build['build_commit']);
            $differences = bmr_package_differences(bmr_commit_package($tree, $commit), bmr_commit_package($tree, $head));
            if ($differences !== []) {
                $problems[] = $label . ' but the package this commit builds differs from it in ' . count($differences) . ' files, such as '
                    . implode(', ', array_slice($differences, 0, 10)) . '. A delivered version never names other bytes: bump the version.';
            } else {
                fwrite(STDOUT, 'Strict: the package this commit builds holds the same files as ' . $build['zip'] . ', built from ' . substr($commit, 0, 12) . ".\n");
            }
        }
    }
}

if ($problems !== []) {
    fwrite(STDOUT, "FAIL\n  " . implode("\n  ", array_unique($problems)) . "\n");
    exit(1);
}
fwrite(STDOUT, "PASS\n");
exit(0);
