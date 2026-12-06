<?php
/**
 * Upgrade a disposable site from one release package to another, with the
 * real upgrader, then crawl it.
 *
 *   php scripts/release/upgrade-from.php PREVIOUS.zip NEW.zip
 *
 * PREVIOUS.zip is the build sites run now, such as the last delivered one,
 * and NEW.zip the candidate, as scripts/release/build.sh made them. NEW must
 * have the greater version: the upgrader refuses any other.
 *
 * The site is a disposable install (scripts/fixtures/disposable-site.php):
 * PREVIOUS is extracted into a temporary folder, served on a loopback port,
 * installed through its own installer, and given posts, a Page, media, a
 * Local Place, a commenter, a comment and a Remote Posting token through its
 * own Admin and public forms (scripts/fixtures/entry-points.php, which needs
 * an installer of v0.8.7 or later). Then PREVIOUS's own owner-run upgrader,
 * scripts/deploy-update.php, installs NEW.zip, as an owner runs it, and must
 * finish on the first attempt. If it stops and asks for the same package
 * again, as the upgrader does once its migrations have begun, that counts as
 * a failure; the retry it asks for is then run once, so the report shows
 * whether the recovery completes, and the checks below run on the result.
 * After the upgrade:
 *
 * - the site holds NEW's version and every package-managed file of NEW's
 *   manifest, as NEW's bms_package_managed_software_path() defines them
 *   (the runtime folders a site keeps, such as media/ and
 *   _bonumark_stream/data/, are the owner's and are left out);
 * - php scripts/run-migrations.php --check finds no pending migration;
 * - the entry-points crawl requests every entry point with ActivityPub off
 *   and then on, and fails on any answer of 500 or more and on any PHP
 *   error, warning, notice or deprecation, including in the CLI tools.
 *
 * Nothing outside the temporary folder and its random bms_t* tables is
 * touched, and both are removed at the end. Never point it at an installed
 * site.
 *
 * Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Exit codes: 0 passed, 1 failed, 2 usage.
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
require dirname(__DIR__) . '/fixtures/entry-points.php';

$zips = array_slice($argv, 1);
if (count($zips) !== 2 || str_starts_with($zips[0], '-') || str_starts_with($zips[1], '-')) {
    bmr_fail('Usage: php scripts/release/upgrade-from.php PREVIOUS.zip NEW.zip', 2);
}
bts_require_database();

/**
 * Extract a release ZIP into a new temporary folder and return the package
 * root, the one folder the ZIP holds, with its version.
 *
 * @return array{root:string,version:string,zip:string,sha256:string}
 */
function bmr_upgrade_extract(string $zipPath, string $label): array
{
    $zipPath = realpath($zipPath) ?: '';
    $zip = new ZipArchive();
    if ($zipPath === '' || $zip->open($zipPath) !== true) {
        bmr_fail('Not a readable ZIP: ' . $zipPath, 2);
    }
    $tops = [];
    for ($index = 0; $index < $zip->numFiles; $index++) {
        $tops[explode('/', (string)$zip->getNameIndex($index), 2)[0]] = true;
    }
    if (count($tops) !== 1 || preg_match('/^bonumark-stream-v[0-9]+\.[0-9]+\.[0-9]+$/', (string)array_key_first($tops)) !== 1) {
        bmr_fail(basename($zipPath) . ' is not a release package: it should hold the one folder bonumark-stream-vVERSION/.', 2);
    }
    $folder = bmr_temp_dir('upgrade-' . $label);
    if (!$zip->extractTo($folder)) {
        bmr_fail('Could not extract ' . $zipPath . '.');
    }
    $zip->close();
    $root = $folder . '/' . array_key_first($tops);
    return ['root' => $root, 'version' => bmr_tree_version($root), 'zip' => $zipPath, 'sha256' => (string)hash_file('sha256', $zipPath)];
}

$previous = bmr_upgrade_extract($zips[0], 'previous');
$new = bmr_upgrade_extract($zips[1], 'new');
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . "\n"
    . 'Previous: v' . $previous['version'] . ', ' . $previous['zip'] . ', SHA-256 ' . $previous['sha256'] . "\n"
    . 'New:      v' . $new['version'] . ', ' . $new['zip'] . ', SHA-256 ' . $new['sha256'] . "\n");
if (bmr_version_compare($new['version'], $previous['version']) <= 0) {
    bmr_fail('Refused: the new package, v' . $new['version'] . ', must have a greater version than the previous one, v' . $previous['version'] . '. The upgrader refuses any other.', 2);
}

bts_section('A site installed from v' . $previous['version'] . ' and upgraded to v' . $new['version'], static function () use ($previous, $new): void {
    $site = ep_site($previous['root'], 'v' . $previous['version'] . '-to-v' . $new['version'], '');
    $root = bts_site($site['id'])['root'];
    bts_check(trim((string)file_get_contents($root . '/VERSION')) === $previous['version'], 'The site runs v' . $previous['version'] . ' before the upgrade');
    $owner = ep_install($site);
    ep_add_records($site, $owner);

    // The previous build's own owner-run upgrader installs the new package,
    // as an owner runs it in the site's folder.
    $arguments = ['scripts/deploy-update.php', $new['zip'], '--yes', '--confirm-db-backup'];
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        $arguments[] = '--allow-root';
    }
    $completed = static fn(int $code, string $stdout): bool => $code === 0 && str_contains($stdout, 'Bonumark Stream upgrade completed.');
    [$code, $stdout, $stderr] = ep_cli($site, $arguments);
    fwrite(STDOUT, '  ' . str_replace("\n", "\n  ", trim($stdout . "\n" . $stderr)) . "\n");
    $diagnostics = ep_php_diagnostics($stdout . "\n" . $stderr);
    bts_check($completed($code, $stdout) && str_contains($stdout, 'Version: v' . $previous['version'] . ' -> v' . $new['version']),
        'v' . $previous['version'] . "'s scripts/deploy-update.php upgrades the site to v" . $new['version'] . ' on the first attempt (exit ' . $code . ')');
    bts_check($diagnostics === [], 'The upgrade prints no PHP error, warning, notice or deprecation' . ($diagnostics === [] ? '' : ":\n    " . implode("\n    ", $diagnostics)));
    if (!$completed($code, $stdout) && str_contains($stdout . $stderr, 'Retry this exact release package')) {
        // The upgrader kept the new files and asks for the same package
        // again. Run the retry it asks for, once, to report whether the
        // recovery completes. The first attempt has already failed above.
        fwrite(STDOUT, "  The upgrader asks for the same package again. Retrying once, as it asks, to see whether the recovery completes:\n");
        [$code, $stdout, $stderr] = ep_cli($site, $arguments);
        fwrite(STDOUT, '  ' . str_replace("\n", "\n  ", trim($stdout . "\n" . $stderr)) . "\n");
        $diagnostics = ep_php_diagnostics($stdout . "\n" . $stderr);
        bts_check($completed($code, $stdout), 'Retrying the same package, as the upgrader asks, completes the upgrade (exit ' . $code . ')');
        bts_check($diagnostics === [], 'The retry prints no PHP error, warning, notice or deprecation' . ($diagnostics === [] ? '' : ":\n    " . implode("\n    ", $diagnostics)));
    }
    bts_site_restart($site['id']);

    // The site now holds the new package: its version and every
    // package-managed file of its manifest, as the new package defines them.
    $manifest = json_decode((string)@file_get_contents($new['root'] . '/' . BMR_MANIFEST), true);
    $paths = array_map(static fn(array $entry): string => (string)($entry['path'] ?? ''), is_array($manifest['files'] ?? null) ? $manifest['files'] : []);
    [$filterCode, $filtered, $filterErrors] = bmr_run([PHP_BINARY, '-d', 'display_errors=stderr', '-r',
        'require $argv[1]; echo json_encode(array_values(array_filter(json_decode(stream_get_contents(STDIN), true), "bms_package_managed_software_path")));',
        $new['root'] . '/_bonumark_stream/app/functions.php'], null, (string)json_encode($paths));
    $managed = json_decode($filtered, true);
    if ($filterCode !== 0 || !is_array($managed) || $managed === []) {
        bmr_fail('Could not ask v' . $new['version'] . "'s bms_package_managed_software_path() which manifest files are package-managed: " . trim($filterErrors . $filtered));
    }
    $sha256 = array_column(is_array($manifest['files'] ?? null) ? $manifest['files'] : [], 'sha256', 'path');
    $different = [];
    foreach ($managed as $relative) {
        $path = $root . '/' . $relative;
        if (!is_file($path) || !hash_equals((string)($sha256[$relative] ?? ''), (string)hash_file('sha256', $path))) {
            $different[] = $relative;
        }
    }
    bts_check(trim((string)file_get_contents($root . '/VERSION')) === $new['version'] && $different === [],
        'The site holds v' . $new['version'] . ' and all ' . count($managed) . ' package-managed files of its manifest; the other '
        . (count($paths) - count($managed)) . ' are runtime folders the site keeps'
        . ($different === [] ? '' : ': ' . count($different) . ' missing or different, such as ' . implode(', ', array_slice($different, 0, 10))));

    [$code, $stdout, $stderr] = ep_cli($site, ['scripts/run-migrations.php', '--check']);
    bts_check($code === 0 && str_contains($stdout, 'Pending migrations: 0') && str_contains($stdout, 'Database migration state is current.') && !str_contains($stdout, 'Recovery state:')
        && ep_php_diagnostics($stdout . "\n" . $stderr) === [],
        'php scripts/run-migrations.php --check finds no pending migration and no recovery state (exit ' . $code . ')' . "\n    " . str_replace("\n", "\n    ", trim($stdout . "\n" . $stderr)));

    ep_crawl_site($site, $root, false);
    ep_activitypub_on($site);
    $site['label'] .= '-ap';
    ep_crawl_site($site, $root, true);
    bts_site_stop($site['id']);
});

foreach ($GLOBALS['ep_statuses'] as $configuration => $statuses) {
    $counts = array_count_values(array_map('strval', $statuses));
    ksort($counts);
    fwrite(STDOUT, $configuration . ': ' . count($statuses) . ' distinct requests; statuses ' . json_encode($counts) . "\n");
}
fwrite(STDOUT, 'Requests made: ' . $GLOBALS['ep_requests'] . "\n");
bts_finish('Upgrade from v' . $previous['version'] . ' to v' . $new['version']);
