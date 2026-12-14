<?php
/**
 * The first Admin page after an upgrade by an earlier version's upgrader, on
 * PHP's opcode cache. No timing is involved: the cache keeps whatever it
 * compiled, because it is told not to check file times.
 *
 * An upgrader replaces the files on disk; PHP can keep running copies it
 * compiled from the files they replaced. The upgraders of v0.6.0 and later
 * tell the cache, and earlier ones do not. Here the cache holds an earlier
 * database.php, which lacks a function the new auth.php calls, while every
 * other file is new. A request in that state stops with a fatal error, which
 * shows the test reproduces it. Every upgrader then runs the new release's
 * SQL migrations in its own process; migration 0038 is loaded exactly the way
 * a runner loads it, after which the next Admin page must run only new code.
 *
 * The same page installs each of the release's .htaccess files that is
 * missing from the site, from the copies in _bonumark_stream/app/server-rules/,
 * byte for byte. A copy that does not match the release manifest is not
 * used, and System Check reports the file as missing.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Needs PHP's opcode cache (the opcache extension):
 * without it the test fails.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';

$errorLog = sys_get_temp_dir() . '/bms-after-upgrade-' . bin2hex(random_bytes(6)) . '.log';
$id = bts_site_start(['php_ini' => [
    'opcache.enable=1', 'opcache.validate_timestamps=0', 'opcache.file_update_protection=0',
    'display_errors=0', 'log_errors=1', 'error_log=' . $errorLog,
]]);
$site = bts_site($id);
$root = $site['root'];
$rulesFiles = [
    '.htaccess' => 'root.htaccess',
    '_bonumark_stream/.htaccess' => 'private.htaccess',
    'admin/.htaccess' => 'admin.htaccess',
    'api/v1/media/.htaccess' => 'api-v1-media.htaccess',
    'assets/themes/.htaccess' => 'theme-assets.htaccess',
    'media/.htaccess' => 'media.htaccess',
    'scripts/.htaccess' => 'scripts.htaccess',
];
$owner = [];
$release = [];
foreach (array_keys($rulesFiles) as $relative) {
    $release[$relative] = (string)file_get_contents(dirname(__DIR__) . '/' . $relative);
}

/** The PHP error log written since $offset. */
$logSince = static function (int $offset) use ($errorLog): string {
    clearstatcache(true, $errorLog);
    return is_file($errorLog) ? (string)substr((string)file_get_contents($errorLog), $offset) : '';
};
$logSize = static function () use ($errorLog): int {
    clearstatcache(true, $errorLog);
    return is_file($errorLog) ? (int)filesize($errorLog) : 0;
};

try {
    // A release manifest of this copy, as a package of it records one: the
    // copies of the .htaccess files are checked against it, and migration
    // 0038 reads the release's PHP files from it.
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1));
        if (preg_match('#^(?:sessions/|http\.log$|_bonumark_stream/(?:config\.php|installed\.lock|RELEASE-MANIFEST\.json)$|_bonumark_stream/(?:data|tmp|backups|content)/)#', $relative) !== 1) {
            $files[] = ['path' => $relative, 'sha256' => hash_file('sha256', $file->getPathname())];
        }
    }
    usort($files, static fn(array $a, array $b): int => strcmp($a['path'], $b['path']));
    file_put_contents($root . '/_bonumark_stream/RELEASE-MANIFEST.json', (string)json_encode(['name' => 'bonumark-stream', 'version' => '99.0.0', 'files' => $files], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

    file_put_contents($root . '/opcache-probe.php', <<<'PHP'
<?php
$status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
$database = __DIR__ . '/_bonumark_stream/app/database.php';
$report = ['enabled' => is_array($status) && !empty($status['opcache_enabled']), 'cached' => function_exists('opcache_is_script_cached') && opcache_is_script_cached($database)];
if (!empty($_GET['load'])) {
    require $database;
    $report['loaded_has_function'] = function_exists('bms_finish_migration_steps');
}
header('Content-Type: application/json');
echo json_encode($report);
PHP);
    $nobody = [];
    $probe = json_decode(bts_request($id, '/opcache-probe.php', $nobody)['body'], true);
    if (!bts_check(!empty($probe['enabled']), "PHP's built-in server runs with the opcode cache, which this test needs")) {
        @unlink($errorLog);
        bts_finish('After-upgrade runtime test');
    }

    bts_section('A request that loads files from two versions', function () use ($id, $root, $logSince, $logSize, &$owner): void {
        // An earlier database.php: this one without bms_finish_migration_steps(),
        // which the new auth.php calls on every Admin page.
        $database = $root . '/_bonumark_stream/app/database.php';
        $current = (string)file_get_contents($database);
        $earlier = preg_replace('/^function bms_finish_migration_steps\(\): array\R\{\R.*?^\}\R/ms', '', $current, 1, $removed);
        if (!is_string($earlier) || $removed !== 1) {
            throw new RuntimeException('bms_finish_migration_steps() was not found in database.php.');
        }
        file_put_contents($database, $earlier);
        // Signing in compiles it, as the requests before an upgrade did.
        $owner = bts_login($id);
        file_put_contents($database, $current);
        $nobody = [];
        $probe = json_decode(bts_request($id, '/opcache-probe.php?load=1', $nobody)['body'], true);
        bts_check(!empty($probe['cached']) && ($probe['loaded_has_function'] ?? null) === false, 'The opcode cache runs the earlier database.php, though the file on disk is the new one');

        $offset = $logSize();
        $page = bts_request($id, '/admin/', $owner);
        bts_check($page['status'] === 500 && str_contains($logSince($offset), 'Call to undefined function bms_finish_migration_steps()'), 'In that state an Admin page stops with a fatal error (HTTP ' . $page['status'] . '), as after an upgrade by an earlier upgrader that leaves the cache as it is');

        // What every upgrader does next: run the new release's pending SQL
        // migrations in its own process, each loaded with require inside a
        // function of the runner.
        file_put_contents($root . '/run-pending-migration.php', <<<'PHP'
<?php
function bms_runner_fixture(string $file): array
{
    $name = basename($file, '.php');
    $pdo = 'the runner connection';
    $prefix = 'the runner prefix';
    $root = 'the runner root';
    $manifest = 'the runner manifest';
    $path = 'the runner path';
    $statements = require $file;
    return ['statements' => $statements, 'variables' => [$name, $pdo, $prefix, $root, $manifest, $path]];
}
ob_start();
$result = bms_runner_fixture(__DIR__ . '/_bonumark_stream/migrations/0038_refresh_compiled_code.php');
$result['output'] = ob_get_clean();
header('Content-Type: application/json');
echo json_encode($result);
PHP);
        $offset = $logSize();
        $run = json_decode(bts_request($id, '/run-pending-migration.php', $nobody)['body'], true);
        bts_check(($run['statements'] ?? null) === ['DO 0'] && ($run['output'] ?? null) === '' && $logSince($offset) === '', 'Migration 0038 returns a statement that changes nothing, prints nothing and logs nothing');
        bts_check(($run['variables'] ?? null) === ['0038_refresh_compiled_code', 'the runner connection', 'the runner prefix', 'the runner root', 'the runner manifest', 'the runner path'], "Migration 0038 changes none of the runner's variables");

        $offset = $logSize();
        $page = bts_request($id, '/admin/', $owner);
        bts_check($page['status'] === 200 && str_contains($page['body'], 'Dashboard'), 'The next Admin page answers HTTP 200 (HTTP ' . $page['status'] . ')');
        bts_check($logSince($offset) === '', 'The next Admin page logs no PHP error, warning or notice');
        $probe = json_decode(bts_request($id, '/opcache-probe.php?load=1', $nobody)['body'], true);
        bts_check(($probe['loaded_has_function'] ?? null) === true, 'The opcode cache now runs the new database.php');
    });

    bts_section('Site files missing from the site', function () use ($id, $root, $rulesFiles, $release, $logSince, $logSize, &$owner): void {
        foreach (array_keys($rulesFiles) as $relative) {
            if (is_file($root . '/' . $relative)) {
                unlink($root . '/' . $relative);
            }
        }
        // Only an Admin page opened by the owner installs them.
        $nobody = [];
        bts_request($id, '/', $nobody);
        bts_request($id, '/admin/login.php', $nobody);
        clearstatcache();
        bts_check(!array_filter(array_keys($rulesFiles), static fn(string $relative): bool => file_exists($root . '/' . $relative)), 'A public page and the sign-in page install nothing');

        $offset = $logSize();
        $page = bts_request($id, '/admin/', $owner);
        clearstatcache();
        $installed = array_filter(array_keys($rulesFiles), static fn(string $relative): bool => is_file($root . '/' . $relative) && (string)file_get_contents($root . '/' . $relative) === $release[$relative]);
        bts_check(count($installed) === count($rulesFiles), 'The next Admin page installs all ' . count($rulesFiles) . ' .htaccess files of the release, byte for byte (' . count($installed) . ')');
        bts_check($page['status'] === 200 && str_contains($page['body'], 'Installed .htaccess, _bonumark_stream/.htaccess, admin/.htaccess, api/v1/media/.htaccess, assets/themes/.htaccess, media/.htaccess and scripts/.htaccess from this release. They were missing from the site.'), 'The owner is told which files were installed');
        $temporary = [];
        foreach (array_keys($rulesFiles) as $relative) {
            $temporary = array_merge($temporary, glob(dirname($root . '/' . $relative) . '/.htaccess.*') ?: []);
        }
        bts_check($logSince($offset) === '' && $temporary === [], 'Installing them logs nothing and leaves no temporary file');
        $check = bts_request($id, '/admin/system-check.php', $owner);
        bts_check(str_contains($check['body'], 'Server rules files') && str_contains($check['body'], 'Every .htaccess file of this release outside media/ and assets/themes/ is in place.'), 'System Check finds the .htaccess files in place');

        // A copy that does not match the release manifest is not used.
        $copy = $root . '/_bonumark_stream/app/server-rules/scripts.htaccess';
        $copyBytes = (string)file_get_contents($copy);
        file_put_contents($copy, "# Not the release copy\n");
        if (is_file($root . '/scripts/.htaccess')) {
            unlink($root . '/scripts/.htaccess');
        }
        $check = bts_request($id, '/admin/system-check.php', $owner);
        clearstatcache();
        bts_check(!file_exists($root . '/scripts/.htaccess') && str_contains($check['body'], 'scripts/.htaccess is missing. Opening an Admin page installs a missing one from this release, but this one could not be installed'), 'A copy that differs from the release manifest is not installed, and System Check reports the missing file');
        file_put_contents($copy, $copyBytes);
        bts_request($id, '/admin/', $owner);
        clearstatcache();
        bts_check((string)@file_get_contents($root . '/scripts/.htaccess') === $release['scripts/.htaccess'], 'Once the copy matches again, the next Admin page installs the file');

        // A file that is there is never changed, and a folder the site does
        // not have gets none.
        file_put_contents($root . '/.htaccess', $release['.htaccess'] . "# The owner's own rule\n");
        rename($root . '/api/v1/media', $root . '/api/v1/media-moved');
        bts_request($id, '/admin/', $owner);
        clearstatcache();
        bts_check(str_ends_with((string)file_get_contents($root . '/.htaccess'), "# The owner's own rule\n") && !is_dir($root . '/api/v1/media'), 'A changed file stays as it is, and no folder is created');
        rename($root . '/api/v1/media-moved', $root . '/api/v1/media');
    });
} catch (Throwable $e) {
    bts_check(false, 'The test ran without error (' . get_class($e) . ': ' . $e->getMessage() . ')');
}

@unlink($errorLog);
bts_finish('After-upgrade runtime test');
