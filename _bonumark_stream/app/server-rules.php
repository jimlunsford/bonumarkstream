<?php
/**
 * The server rules files a release package holds: each .htaccess file, with
 * a byte-identical copy in _bonumark_stream/app/server-rules/.
 *
 * Any of them that is missing from the site is installed from that copy:
 * when the owner opens an Admin page (bms_install_missing_server_rules_for_owner()
 * in auth.php), and when an upgrade finishes (bms_upgrade_finish_site_files()).
 * A file is only ever added where none is, in a folder the site has; a file
 * that is there is never changed here, and System Check reports one that
 * could not be installed. scripts/smoke-test.php checks the list and the
 * copies against the files a package holds.
 *
 * The owner-run helper loads this file from the new release next to an
 * earlier version's functions, so it uses only helpers every supported
 * version has.
 */

declare(strict_types=1);

if (!function_exists('bms_root_path')) {
    require_once __DIR__ . '/functions.php';
}

/**
 * Site path => the name of the release's copy in app/server-rules/.
 *
 * @return array<string,string>
 */
function bms_server_rules_files(): array
{
    return [
        '.htaccess' => 'root.htaccess',
        '_bonumark_stream/.htaccess' => 'private.htaccess',
        'admin/.htaccess' => 'admin.htaccess',
        'api/v1/media/.htaccess' => 'api-v1-media.htaccess',
        'assets/themes/.htaccess' => 'theme-assets.htaccess',
        'media/.htaccess' => 'media.htaccess',
        'scripts/.htaccess' => 'scripts.htaccess',
    ];
}

/** Where a server rules file belongs on this site. */
function bms_server_rules_target(string $relative): string
{
    return str_starts_with($relative, '_bonumark_stream/')
        ? bms_root_path(substr($relative, strlen('_bonumark_stream/')))
        : bms_public_path($relative);
}

/**
 * The server rules files missing from folders the site has. One file check
 * each, so every Admin page can afford it. A path that holds something other
 * than a regular file is not missing: it is left alone.
 *
 * @return list<string>
 */
function bms_server_rules_missing(): array
{
    $missing = [];
    foreach (array_keys(bms_server_rules_files()) as $relative) {
        $target = bms_server_rules_target($relative);
        if (is_file($target)) {
            continue;
        }
        clearstatcache(true, $target);
        if (!file_exists($target) && !is_link($target) && is_dir(dirname($target))) {
            $missing[] = $relative;
        }
    }
    return $missing;
}

/**
 * SHA-256 the installed release manifest records for each path: '' for an
 * entry that holds no valid one.
 *
 * @return array<string,string>
 */
function bms_server_rules_manifest_hashes(): array
{
    $recorded = [];
    $manifestPath = bms_root_path('RELEASE-MANIFEST.json');
    $manifest = is_file($manifestPath) ? json_decode((string)@file_get_contents($manifestPath), true) : null;
    foreach ((is_array($manifest) && is_array($manifest['files'] ?? null)) ? $manifest['files'] : [] as $entry) {
        if (is_array($entry)) {
            $hash = strtolower(trim((string)($entry['sha256'] ?? '')));
            $recorded[str_replace('\\', '/', (string)($entry['path'] ?? ''))] = preg_match('/^[a-f0-9]{64}$/', $hash) === 1 ? $hash : '';
        }
    }
    return $recorded;
}

/**
 * Install each missing server rules file from the release's copy, through a
 * temporary file renamed into place. A copy that does not match what the
 * installed release manifest records for the file is not used.
 *
 * @return array{installed:list<string>, failed:array<string,string>}
 *   failed: path => not_writable, or unavailable when the release's copy is
 *   missing or does not match the manifest
 */
function bms_server_rules_install_missing(): array
{
    $result = ['installed' => [], 'failed' => []];
    $missing = bms_server_rules_missing();
    if ($missing === []) {
        return $result;
    }

    $recorded = bms_server_rules_manifest_hashes();
    $copies = bms_server_rules_files();
    foreach ($missing as $relative) {
        $copy = bms_root_path('app/server-rules/' . $copies[$relative]);
        $bytes = is_file($copy) && !is_link($copy) ? @file_get_contents($copy) : false;
        if (!is_string($bytes) || $bytes === ''
            || (($recorded[$relative] ?? '') !== '' && !hash_equals($recorded[$relative], hash('sha256', $bytes)))) {
            $result['failed'][$relative] = 'unavailable';
            continue;
        }
        $target = bms_server_rules_target($relative);
        $temporary = dirname($target) . '/.htaccess.' . bin2hex(random_bytes(8)) . '.tmp';
        if (!is_writable(dirname($target)) || @file_put_contents($temporary, $bytes) !== strlen($bytes)) {
            @unlink($temporary);
            $result['failed'][$relative] = 'not_writable';
            continue;
        }
        @chmod($temporary, 0644);
        clearstatcache(true, $target);
        if (file_exists($target) || is_link($target)) {
            // Something was put there meanwhile, so it is left as it is.
            @unlink($temporary);
            continue;
        }
        if (!@rename($temporary, $target)) {
            @unlink($temporary);
            $result['failed'][$relative] = 'not_writable';
            continue;
        }
        $result['installed'][] = $relative;
    }
    return $result;
}

/**
 * The folder rules files, which keep the server from running any file in
 * their folder as a script. An upgrade brings this release's copy of each
 * (bms_upgrade_update_folder_rules()), except where the owner edited it by
 * hand: that file is left as it is, and System Check reports it.
 *
 * @return list<string>
 */
function bms_server_rules_folder_files(): array
{
    return ['media/.htaccess', 'assets/themes/.htaccess'];
}

/**
 * SHA-256 of each copy of a folder rules file that an earlier release
 * shipped, with LF line endings. A file that holds one of them was not
 * edited on the site, so an upgrade may replace it.
 *
 * @return list<string>
 */
function bms_server_rules_earlier_copies(string $relative): array
{
    $copies = [
        // v0.8.6 and v0.8.7.
        'media/.htaccess' => ['c156a787b6a88938ae93770c2c72b889a89c19527a1548ed291ea470e557fe82'],
        'assets/themes/.htaccess' => ['1a6b7278ea40d16139bf8670318d6d04150b0105455f50a1e10e54c3c7a568c9'],
    ];
    return $copies[$relative] ?? [];
}

/**
 * What a rules file holds, compared with this release's copy, whose SHA-256
 * is $expectedSha256: current (that copy, byte for byte), earlier (that copy
 * or an earlier release's, unchanged but for line endings), or edited
 * (anything else).
 */
function bms_server_rules_bytes_status(string $relative, string $bytes, string $expectedSha256): string
{
    if (hash_equals($expectedSha256, hash('sha256', $bytes))) {
        return 'current';
    }
    $lf = hash('sha256', str_replace("\r\n", "\n", $bytes));
    foreach (array_merge([$expectedSha256], bms_server_rules_earlier_copies($relative)) as $known) {
        if (hash_equals($known, $lf)) {
            return 'earlier';
        }
    }
    return 'edited';
}

/**
 * Compare a rules file of the site with this release's copy. Reads only.
 *
 * Status is current, earlier or edited (bms_server_rules_bytes_status()),
 * missing, not_file (a folder or symbolic link), or unavailable (this
 * release's copy is missing or does not match the release manifest).
 *
 * @return array{status:string, expected_sha256:string, source_bytes:?string}
 */
function bms_server_rules_file_state(string $relative): array
{
    $copies = bms_server_rules_files();
    $recorded = bms_server_rules_manifest_hashes()[$relative] ?? '';
    $source = isset($copies[$relative]) ? bms_root_path('app/server-rules/' . $copies[$relative]) : '';
    clearstatcache();
    $sourceBytes = $source !== '' && is_file($source) && !is_link($source) ? @file_get_contents($source) : false;
    if (!is_string($sourceBytes) || $sourceBytes === '') {
        return ['status' => 'unavailable', 'expected_sha256' => $recorded, 'source_bytes' => null];
    }
    $expected = hash('sha256', $sourceBytes);
    if ($recorded !== '' && !hash_equals($recorded, $expected)) {
        return ['status' => 'unavailable', 'expected_sha256' => $recorded, 'source_bytes' => null];
    }

    $target = bms_server_rules_target($relative);
    if (is_link($target) || (file_exists($target) && !is_file($target))) {
        $status = 'not_file';
    } elseif (!file_exists($target)) {
        $status = 'missing';
    } else {
        $bytes = @file_get_contents($target);
        $status = is_string($bytes) ? bms_server_rules_bytes_status($relative, $bytes, $expected) : 'edited';
    }
    return ['status' => $status, 'expected_sha256' => $expected, 'source_bytes' => $sourceBytes];
}

/** A list of paths for a sentence: a, b and c. */
function bms_server_rules_list(array $paths): string
{
    $paths = array_values($paths);
    $last = array_pop($paths);
    return $paths === [] ? (string)$last : implode(', ', $paths) . ' and ' . $last;
}

/*
 * The site's main .htaccess.
 *
 * Owners and hosting panels add lines of their own to it, such as a redirect
 * to https or the PHP version cPanel sets, above or below Bonumark Stream's
 * rules. An upgrade brings this release's rules and puts those lines back
 * around them (bms_upgrade_finish_root_rules()).
 */

/**
 * The text of the main .htaccess each earlier release shipped, by the version
 * that brought it, oldest first. When a release changes the file, the copy
 * the releases before it shipped goes into app/server-rules/earlier/.
 *
 * @return array<string,string>
 */
function bms_server_rules_earlier_root_copies(): array
{
    $copies = [];
    foreach (glob(__DIR__ . '/server-rules/earlier/root-v*.htaccess') ?: [] as $file) {
        $bytes = @file_get_contents($file);
        if (is_string($bytes) && $bytes !== '') {
            $copies[substr(basename($file, '.htaccess'), strlen('root-v'))] = $bytes;
        }
    }
    uksort($copies, 'version_compare');
    return $copies;
}

/**
 * Find a release's rules in a .htaccess file, and what else the file holds.
 *
 * The lines of $rules are aligned, as a whole, with the stretch of the file
 * that differs least from them, so a line of the owner's that also occurs in
 * the rules, such as RewriteEngine On, stays the owner's. Spaces around a
 * line and line endings don't count. Null when more than a quarter of the
 * rules is changed, or when what is left above and below them opens a
 * section it doesn't close: nothing in the file can be called above or below
 * the rules then.
 *
 * @return array{above:string, below:string, added:list<string>, removed:list<string>}|null
 *   above and below hold the bytes of the file outside that stretch; added
 *   and removed the lines changed inside it, blank ones left out
 */
function bms_server_rules_find(string $file, string $rules): ?array
{
    $split = static fn(string $text): array => $text === '' ? [] : (preg_split('/(?<=\n)/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: []);
    $lines = $split($file);
    $have = array_map('trim', $lines);
    $want = array_map('trim', $split(trim($rules)));
    $rows = count($have);
    $columns = count($want);
    if ($columns === 0 || $rows === 0 || $rows > 5000) {
        return null;
    }
    // $cost[$i][$j]: the fewest lines added or removed to make the first $j
    // lines of the rules out of lines that end at line $i of the file,
    // wherever they start.
    $cost = [range(0, $columns)];
    for ($i = 1; $i <= $rows; $i++) {
        $cost[$i] = [0];
        for ($j = 1; $j <= $columns; $j++) {
            $cost[$i][$j] = min(
                $cost[$i - 1][$j] + 1,
                $cost[$i][$j - 1] + 1,
                $have[$i - 1] === $want[$j - 1] ? $cost[$i - 1][$j - 1] : PHP_INT_MAX
            );
        }
    }
    $end = 0;
    for ($i = 1; $i <= $rows; $i++) {
        if ($cost[$i][$columns] < $cost[$end][$columns]) {
            $end = $i;
        }
    }
    if ($cost[$end][$columns] * 4 > $columns) {
        return null;
    }
    $added = [];
    $removed = [];
    for ($i = $end, $j = $columns; $j > 0;) {
        if ($i > 0 && $have[$i - 1] === $want[$j - 1] && $cost[$i][$j] === $cost[$i - 1][$j - 1]) {
            $i--;
            $j--;
        } elseif ($i > 0 && $cost[$i][$j] === $cost[$i - 1][$j] + 1) {
            $i--;
            $added[] = $have[$i];
        } else {
            $j--;
            $removed[] = $want[$j];
        }
    }
    $above = implode('', array_slice($lines, 0, $i));
    $below = implode('', array_slice($lines, $end));
    if (!bms_server_rules_sections_closed($above . "\n" . $below)) {
        return null;
    }
    $said = static fn(array $list): array => array_values(array_filter(array_reverse($list), static fn(string $line): bool => $line !== ''));
    return [
        'above' => $above,
        'below' => $below,
        'added' => $said($added),
        'removed' => $said($removed),
    ];
}

/** Whether every section $rules opens, such as <IfModule>, is closed in it, in order. */
function bms_server_rules_sections_closed(string $rules): bool
{
    $open = [];
    preg_match_all('/^[ \t]*<(\/?)([A-Za-z]+)/m', $rules, $tags, PREG_SET_ORDER);
    foreach ($tags as [, $closes, $name]) {
        if ($closes === '') {
            $open[] = strtolower($name);
        } elseif (array_pop($open) !== strtolower($name)) {
            return false;
        }
    }
    return $open === [];
}

/**
 * bms_server_rules_find() with the release whose rules the file holds: of
 * $rules, the one with the fewest changed lines, the first of them where
 * several have as few.
 *
 * @param array<int|string,string> $rules
 */
function bms_server_rules_find_closest(string $file, array $rules): ?array
{
    $closest = null;
    foreach ($rules as $text) {
        $found = bms_server_rules_find($file, $text);
        if ($found !== null && ($closest === null || count($found['added']) + count($found['removed']) < count($closest['added']) + count($closest['removed']))) {
            $closest = $found;
        }
    }
    return $closest;
}

/**
 * What the main .htaccess holds, given its bytes:
 *   current    this release's rules, line for line, and nothing else
 *   own_lines  this release's rules whole, with other lines above or below
 *   earlier    an earlier release's file, unchanged
 *   edited     anything else
 *   unavailable when this release's copy is missing
 */
function bms_server_rules_root_status(string $bytes): string
{
    $rules = (string)@file_get_contents(__DIR__ . '/server-rules/root.htaccess');
    if ($rules === '') {
        return 'unavailable';
    }
    $found = bms_server_rules_find($bytes, $rules);
    if ($found !== null && $found['added'] === [] && $found['removed'] === []) {
        return trim($found['above'] . $found['below']) === '' ? 'current' : 'own_lines';
    }
    return bms_server_rules_is_release_copy($bytes, bms_server_rules_earlier_root_copies()) ? 'earlier' : 'edited';
}

/** Whether $bytes is one of $copies, unchanged but for line endings and spaces at the ends of lines. */
function bms_server_rules_is_release_copy(string $bytes, array $copies): bool
{
    $plain = static fn(string $text): string => trim((string)preg_replace('/[ \t\r]+$/m', '', $text));
    foreach ($copies as $copy) {
        if ($plain($bytes) === $plain($copy)) {
            return true;
        }
    }
    return false;
}

/** $rules with the lines bms_server_rules_find() found above and below them, each on lines of their own. */
function bms_server_rules_with_own_lines(string $rules, string $above, string $below): string
{
    $above = trim($above) === '' ? '' : (str_ends_with($above, "\n") ? $above : $above . "\n");
    $below = trim($below) === '' ? '' : $below;
    return $above . (str_ends_with($rules, "\n") ? $rules : $rules . "\n") . $below;
}
