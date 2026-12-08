<?php
/**
 * Upgrade finish HTTP regression test against a disposable install
 * (scripts/fixtures/disposable-site.php).
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 * The site, the release packages, sessions, and the loopback HTTP server
 * are temporary.
 *
 * A package of the installed version is refused at upload: Admin > Upgrade
 * tells the owner it is not newer, names both versions, and stages nothing.
 *
 * No upgrader writes inside media/ while it copies package files: the
 * upgraders of v0.8.5 and earlier skip media/, and so does this one. A
 * release package of this tree, numbered 99.0.0, goes through Admin > Upgrade
 * over real HTTP. The request after the redirect runs the upgraded code,
 * which must install media/.htaccess, keep every uploaded media file
 * byte-identical, and remove the root CLAUDE.md and .gitattributes and
 * nothing else. The owner-run helper, run from an extracted package with
 * --site-root, and scripts/run-migrations.php --run finish the same files.
 * The deployment check that the owner-run helper of an earlier version loads
 * into its own process finishes the upgrade, and runs the check, in new
 * processes that run this release; where PHP cannot start a process, the
 * check runs in the helper's process and still reports what is missing.
 * When the test runs as a user other than root, a media folder the upgrading
 * account cannot write must not stop Admin > Upgrade or the owner-run helper,
 * and both must report it.
 *
 * On PHP's opcode cache, told not to check file times, the request after
 * Admin > Upgrade runs the files the upgrade installed, not code the cache
 * compiled before it.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}
require_once __DIR__ . '/fixtures/export-ignore.php';
require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = dirname(__DIR__);
$isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;

/** Git's folder and the repository-only paths this tree's .gitattributes export-ignores, which git archive leaves out of release packages. */
function bms_finish_repository_only(string $relative): bool
{
    static $paths = null;
    $paths ??= bm_export_ignored_paths(dirname(__DIR__)) ?? [];
    // A folder is named without its slash while the tree is walked.
    return $relative === '.git' || str_starts_with($relative, '.git/') || bm_export_ignored($relative, $paths) || bm_export_ignored($relative . '/', $paths);
}

/** Install state and generated output that never belong to a package or a fresh copy. */
function bms_finish_runtime_path(string $relative): bool
{
    if (in_array($relative, ['_bonumark_stream/config.php', '_bonumark_stream/installed.lock', '_bonumark_stream/setup-key.php', 'index.html', 'stream', 'feed.xml', 'sitemap.xml', 'sitemap.xsl', 'robots.txt'], true)) {
        return true;
    }
    if (str_ends_with($relative, '/.gitkeep')) {
        // Tracked placeholders are part of the package.
        return false;
    }
    foreach (['_bonumark_stream/data/', '_bonumark_stream/tmp/', '_bonumark_stream/backups/', '_bonumark_stream/content/', '_bonumark_stream/import-staging/', 'stream/'] as $directory) {
        if (str_starts_with($relative . '/', $directory)) {
            return true;
        }
    }
    if (str_starts_with($relative, 'media/') && !in_array($relative, ['media/.gitkeep', 'media/.htaccess'], true)) {
        return true;
    }
    return preg_match('/\.(?:log|sql|sqlite|zip|tar|tar\.gz|tgz)$/i', $relative) === 1;
}

/** Copy the tree, keeping only paths the filter accepts. */
function bms_finish_copy(string $from, string $to, callable $keep): void
{
    if (!is_dir($to) && !mkdir($to, 0755, true)) {
        throw new RuntimeException('Could not create ' . $to);
    }
    $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), static function (SplFileInfo $file) use ($from, $keep): bool {
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($from) + 1));
        return !$file->isLink() && $keep($relative);
    }), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($iterator as $file) {
        $target = $to . substr($file->getPathname(), strlen($from));
        $file->isDir() ? @mkdir($target, 0755, true) : copy($file->getPathname(), $target);
    }
}

/**
 * Build a release package of this tree as git archive would, with a new
 * version number and a manifest of every packaged file.
 *
 * @return array{zip:string, root:string}
 */
function bms_finish_package(string $source, string $work, string $version): array
{
    $root = $work . '/package-' . $version . '/bonumark-stream-v' . $version;
    mkdir($root, 0755, true);
    bms_finish_copy($source, $root, static fn(string $relative): bool => !bms_finish_repository_only($relative) && !bms_finish_runtime_path($relative));
    file_put_contents($root . '/VERSION', $version . "\n");
    file_put_contents($root . '/_bonumark_stream/VERSION', $version . "\n");
    $package = json_decode((string)file_get_contents($root . '/_bonumark_stream/PACKAGE.json'), true);
    $package['version'] = $version;
    file_put_contents($root . '/_bonumark_stream/PACKAGE.json', (string)json_encode($package, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    @unlink($root . '/_bonumark_stream/RELEASE-MANIFEST.json');
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        $files[] = ['path' => str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1)), 'sha256' => hash_file('sha256', $file->getPathname())];
    }
    usort($files, static fn(array $a, array $b): int => strcmp($a['path'], $b['path']));
    file_put_contents($root . '/_bonumark_stream/RELEASE-MANIFEST.json', (string)json_encode(['name' => 'bonumark-stream', 'version' => $version, 'generated_at' => gmdate('c'), 'files' => $files], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    $zipPath = $work . '/bonumark-stream-v' . $version . '.zip';
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Could not build the release package.');
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        $zip->addFile($file->getPathname(), 'bonumark-stream-v' . $version . '/' . str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1)));
    }
    $zip->close();
    return ['zip' => $zipPath, 'root' => $root];
}

/** Uploaded media an owner has, with times an upgrade must not change. */
function bms_finish_seed_media(string $site): void
{
    foreach (['media/2026/11', 'media/_generated/2026/11'] as $directory) {
        @mkdir($site . '/' . $directory, 0755, true);
    }
    foreach ([
        'media/2026/11/photo.jpg' => random_bytes(6144),
        'media/2026/11/clip.mp4' => random_bytes(4096),
        'media/_generated/2026/11/photo-480w.jpg' => random_bytes(2048),
        'media/CLAUDE.md' => "# An uploaded file with a repository file name\n",
    ] as $relative => $bytes) {
        file_put_contents($site . '/' . $relative, $bytes);
        touch($site . '/' . $relative, 1700000000);
    }
}

/** SHA-256 and modification time of every file under media/ except .htaccess. */
function bms_finish_media_snapshot(string $site): array
{
    $snapshot = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($site . '/media', FilesystemIterator::SKIP_DOTS)) as $file) {
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($site) + 1));
        if ($relative !== 'media/.htaccess') {
            clearstatcache(true, $file->getPathname());
            $snapshot[$relative] = hash_file('sha256', $file->getPathname()) . ' ' . filemtime($file->getPathname());
        }
    }
    ksort($snapshot);
    return $snapshot;
}

/** The repository files a fresh v0.8.4 or v0.8.5 install left in the site root. */
function bms_finish_seed_repository_files(string $site): void
{
    file_put_contents($site . '/CLAUDE.md', "# Contributor notes from an earlier package\n");
    file_put_contents($site . '/.gitattributes', "/CLAUDE.md export-ignore\n");
}

/** The upgrade backup folders in the site, oldest first. */
function bms_finish_backup_folders(string $site): array
{
    $upgrades = $site . '/_bonumark_stream/backups/upgrades';
    clearstatcache();
    $folders = array_values(array_filter(scandir($upgrades) ?: [], static fn(string $name): bool => preg_match('/^\d{8}-\d{6}(?:-\d{6}(?:-finish)?|-finish-[0-9a-f]{6})?$/', $name) === 1 && is_dir($upgrades . '/' . $name) && !is_link($upgrades . '/' . $name)));
    sort($folders);
    return $folders;
}

/** Run a PHP CLI script and return its exit code and output. */
function bms_finish_cli(array $arguments, string $cwd): array
{
    $run = bts_capture(array_merge([PHP_BINARY, '-d', 'opcache.enable_cli=0'], $arguments), null, 600, null, $cwd);
    return ['code' => $run['status'], 'output' => $run['stdout'] . $run['stderr']];
}

try {
    $work = bts_temp_dir('finish-runtime');
    // OPcache off, so each request compiles the files on disk. The server
    // starts once the earlier release's state is in place.
    $site = bts_site_start([
        'config' => ['site_name' => 'Upgrade Finish Fixture'],
        'php_ini' => ['opcache.enable=0', 'upload_max_filesize=24M', 'post_max_size=25M', 'memory_limit=256M'],
        'serve' => false,
    ]);
    $root = bts_site($site)['root'];
    foreach (['_bonumark_stream/data', '_bonumark_stream/tmp', '_bonumark_stream/backups/upgrades', 'media'] as $directory) {
        @mkdir($root . '/' . $directory, 0755, true);
    }
    require $root . '/_bonumark_stream/app/database.php';
    $pdo = bms_db();

    // The state an earlier release leaves: no media/.htaccess, uploaded
    // media, and repository files in the site root.
    @unlink($root . '/media/.htaccess');
    bms_finish_seed_media($root);
    bms_finish_seed_repository_files($root);
    file_put_contents($root . '/CLAUDE.md.bak', "# Owner file next to it\n");
    file_put_contents($root . '/_bonumark_stream/data/CLAUDE.md', "# Runtime data\n");
    // Packages of v0.8.5 and earlier also shipped .github/, which stays. This
    // test may run from an extracted package, which has none of its own.
    @mkdir($root . '/.github/workflows', 0755, true);
    file_put_contents($root . '/.github/workflows/compatibility.yml', "name: Compatibility\n");
    $media = bms_finish_media_snapshot($root);
    $package = bms_finish_package($source, $work, '99.0.0');
    $rules = (string)file_get_contents($package['root'] . '/media/.htaccess');
    bts_check($rules !== '' && filesize($package['zip']) < 20 * 1024 * 1024, 'The release package carries media/.htaccess and fits the Admin upload limit');
    require_once $root . '/_bonumark_stream/app/upgrader.php';
    $copied = bms_upgrade_software_items($package['root']);
    bts_check($copied !== [] && !array_filter($copied, static fn(string $item): bool => $item === 'media' || str_starts_with($item, 'media/')), "The site's upgrader copies nothing into media/, like the upgraders of v0.8.5 and earlier");

    bts_server_launch($site);
    fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

    $login = bts_sign_in($site);
    if ($login['response']['status'] !== 302) {
        throw new RuntimeException('Owner fixture could not sign in.');
    }
    $owner = $login['cookies'];

    // Backups of four earlier upgrades, older than any this test makes.
    foreach (['20010101-000000', '20010201-000000', '20010301-000000', '20010401-000000'] as $name) {
        @mkdir($root . '/_bonumark_stream/backups/upgrades/' . $name, 0755, true);
        file_put_contents($root . '/_bonumark_stream/backups/upgrades/' . $name . '/UPGRADE.txt', "Bonumark Stream upgrade\n");
    }

    // A package of the installed version is refused at upload: the owner is
    // told why, and nothing is staged.
    $installed = trim((string)file_get_contents($root . '/_bonumark_stream/VERSION'));
    $same = bms_finish_package($source, $work, $installed);
    $upgradePage = bts_request($site, '/admin/upgrade.php', $owner);
    $refused = bts_request($site, '/admin/upgrade.php', $owner, ['csrf_token' => bts_token($upgradePage['body'])], ['files' => ['upgrade_zip' => ['bonumark-stream-v' . $installed . '.zip', 'application/zip', (string)file_get_contents($same['zip'])]]]);
    $shown = bts_request($site, '/admin/upgrade.php', $owner);
    clearstatcache();
    bts_check($refused['status'] === 302 && str_contains($shown['body'], 'This package is not newer than the installed version. Installed: ' . $installed . '. Package: ' . $installed . '.'), 'Admin > Upgrade tells the owner a package of the installed version is not newer, and names both versions');
    bts_check(!str_contains($shown['body'], 'name="confirm_upgrade"') && str_contains($shown['body'], '<dt>Package</dt><dd>Not uploaded</dd>')
        && (glob($root . '/_bonumark_stream/tmp/upgrades/pending/*') ?: []) === [] && (glob($root . '/_bonumark_stream/tmp/upgrades/precheck-*') ?: []) === []
        && trim((string)file_get_contents($root . '/_bonumark_stream/VERSION')) === $installed, 'The refused package is not staged, leaves no file behind, and changes nothing');

    // Admin > Upgrade: upload, precheck, and run.
    $upgradePage = bts_request($site, '/admin/upgrade.php', $owner);
    $precheck = bts_request($site, '/admin/upgrade.php', $owner, ['csrf_token' => bts_token($upgradePage['body'])], ['files' => ['upgrade_zip' => ['bonumark-stream-v99.0.0.zip', 'application/zip', (string)file_get_contents($package['zip'])]]]);
    bts_check($precheck['status'] === 200 && str_contains($precheck['body'], 'v99.0.0') && str_contains($precheck['body'], 'name="confirm_upgrade"'), 'Admin > Upgrade accepts the package');
    // Opening an Admin page installs a missing media/.htaccess, so the
    // upgrade page did; the upgrade starts from a site without one again.
    @unlink($root . '/media/.htaccess');
    $run = bts_request($site, '/admin/upgrade.php', $owner, ['csrf_token' => bts_token($precheck['body']), 'confirm_upgrade' => '1']);
    bts_check($run['status'] === 302 && str_contains($run['location'], 'post_upgrade=1'), 'The upgrade redirects to the upgraded code');
    clearstatcache();
    bts_check(!file_exists($root . '/media/.htaccess') && is_file($root . '/CLAUDE.md'), 'Before the redirect, the file copy has installed no media/.htaccess and left CLAUDE.md');
    bts_check(trim((string)file_get_contents($root . '/VERSION')) === '99.0.0' && hash_file('sha256', $root . '/_bonumark_stream/app/upgrader.php') === hash_file('sha256', $package['root'] . '/_bonumark_stream/app/upgrader.php'), 'The package replaced the site software, the upgrader included');

    $finish = bts_request($site, '/admin/upgrade.php?post_upgrade=1', $owner);
    bts_check($finish['status'] === 302, 'The post-upgrade request completes');
    clearstatcache();
    bts_check(is_file($root . '/media/.htaccess') && (string)file_get_contents($root . '/media/.htaccess') === $rules, 'Admin > Upgrade installs media/.htaccess from the release, byte for byte');
    bts_check(bms_finish_media_snapshot($root) === $media, 'Every uploaded media file is byte-identical, keeps its time, and no other file appears in media/');
    bts_check(!file_exists($root . '/CLAUDE.md') && !file_exists($root . '/.gitattributes'), 'Admin > Upgrade removes the root CLAUDE.md and .gitattributes');
    bts_check(is_file($root . '/CLAUDE.md.bak') && is_file($root . '/_bonumark_stream/data/CLAUDE.md') && is_file($root . '/media/CLAUDE.md') && is_file($root . '/.github/workflows/compatibility.yml'), 'Files with similar names elsewhere stay');
    $removedCopies = glob($root . '/_bonumark_stream/backups/upgrades/*/_removed-software/CLAUDE.md') ?: [];
    bts_check(count($removedCopies) === 1 && (string)file_get_contents($removedCopies[0]) === "# Contributor notes from an earlier package\n", 'The removed CLAUDE.md is kept in the upgrade backup');
    $dashboard = bts_request($site, '/admin/', $owner);
    bts_check(str_contains($dashboard['body'], 'Installed media/.htaccess from this release.') && str_contains($dashboard['body'], 'Removed CLAUDE.md and .gitattributes from the site root.'), 'The owner is told what the upgrade installed and removed');
    $backups = bms_finish_backup_folders($root);
    bts_check(count($backups) === 3 && array_slice($backups, 0, 2) === ['20010301-000000', '20010401-000000'] && is_file($root . '/_bonumark_stream/backups/upgrades/' . $backups[2] . '/UPGRADE.txt'), 'Admin > Upgrade keeps the three newest upgrade backups, its own included');
    bts_check(str_contains($dashboard['body'], 'Removed 2 older upgrade backups from _bonumark_stream/backups/upgrades/: 20010101-000000, 20010201-000000.'), 'The owner is told which older upgrade backups were removed');
    $systemCheck = bts_request($site, '/admin/system-check.php', $owner);
    bts_check(str_contains($systemCheck['body'], 'Media folder rules') && str_contains($systemCheck['body'], 'media/.htaccess matches this release.'), 'System Check reports media/.htaccess as current');
    $deployment = bms_finish_cli([$root . '/scripts/deployment-check.php'], $root);
    bts_check($deployment['code'] === 0 && str_contains($deployment['output'], 'Deployment check passed.'), 'The deployment check passes after the upgrade');

    // A missing media/.htaccess fails the deployment check, which names the repair.
    unlink($root . '/media/.htaccess');
    $deployment = bms_finish_cli([$root . '/scripts/deployment-check.php'], $root);
    bts_check($deployment['code'] !== 0 && str_contains($deployment['output'], 'Package-managed file is missing: media/.htaccess. Run php scripts/run-migrations.php --run'), 'The deployment check names the repair for a missing media/.htaccess');

    // The owner-run helper of v0.8.5 or earlier, run from inside the site,
    // loads the upgraded deployment check into its own process, where its
    // older list of managed paths is already loaded. The check finishes the
    // upgrade with this release's code in a new process, which installs the
    // missing file, then runs the check in another.
    file_put_contents($work . '/older-helper.php', <<<'PHP'
<?php
$site = $argv[1];
$functions = $site . '/_bonumark_stream/app/functions.php';
$current = (string)file_get_contents($functions);
$older = str_replace("'media/.htaccess' => true,", '', $current);
if ($older === $current) {
    fwrite(STDERR, "The managed path list was not found.\n");
    exit(3);
}
file_put_contents($functions, $older);
try {
    require $site . '/_bonumark_stream/app/database.php';
} finally {
    file_put_contents($functions, $current);
}
require $site . '/scripts/deployment-check.php';
PHP);
    $older = bms_finish_cli([$work . '/older-helper.php', $root], $root);
    clearstatcache();
    bts_check($older['code'] === 0 && str_contains($older['output'], "Finishing the upgrade with this release's code:") && str_contains($older['output'], 'media/.htaccess: installed')
        && str_contains($older['output'], 'Deployment check passed.') && (string)@file_get_contents($root . '/media/.htaccess') === $rules,
        'The deployment check an older owner-run helper loads finishes the upgrade in new processes, which install media/.htaccess, and passes');
    // Where PHP cannot start a process, the check runs in the helper's
    // process, with its older list, and must still report the missing file.
    unlink($root . '/media/.htaccess');
    $older = bms_finish_cli(['-d', 'disable_functions=proc_open', $work . '/older-helper.php', $root], $root);
    clearstatcache();
    bts_check($older['code'] !== 0 && $older['code'] !== 3 && str_contains($older['output'], 'PHP could not start a new process. Open Admin to finish the upgrade, or run php scripts/run-migrations.php --finish.')
        && str_contains($older['output'], 'Package-managed file is missing: media/.htaccess. Run php scripts/run-migrations.php --run') && !file_exists($root . '/media/.htaccess'),
        'Where PHP cannot start a process, the check runs in the older helper\'s process and still reports a missing media/.htaccess');

    // scripts/run-migrations.php --run finishes the files with no pending
    // migration, and installs any other .htaccess file of the release that
    // is missing.
    bms_finish_seed_repository_files($root);
    unlink($root . '/admin/.htaccess');
    unlink($root . '/api/v1/media/.htaccess');
    $manual = bms_finish_cli([$root . '/scripts/run-migrations.php', '--run'], $root);
    clearstatcache();
    bts_check($manual['code'] === 0 && str_contains($manual['output'], 'media/.htaccess: installed') && (string)@file_get_contents($root . '/media/.htaccess') === $rules, 'run-migrations.php --run installs media/.htaccess');
    bts_check(str_contains($manual['output'], 'Installed admin/.htaccess and api/v1/media/.htaccess from this release. They were missing from the site.')
        && (string)@file_get_contents($root . '/admin/.htaccess') === (string)file_get_contents($package['root'] . '/admin/.htaccess')
        && (string)@file_get_contents($root . '/api/v1/media/.htaccess') === (string)file_get_contents($package['root'] . '/api/v1/media/.htaccess'),
        'run-migrations.php --run installs the missing admin/.htaccess and api/v1/media/.htaccess, byte for byte');
    bts_check(!file_exists($root . '/CLAUDE.md') && !file_exists($root . '/.gitattributes') && str_contains($manual['output'], 'Removed CLAUDE.md and .gitattributes'), 'run-migrations.php --run removes the root repository files');
    file_put_contents($root . '/media/.htaccess', $rules . "# Owner change\n");
    $manual = bms_finish_cli([$root . '/scripts/run-migrations.php', '--run'], $root);
    clearstatcache();
    $saved = glob($root . '/_bonumark_stream/backups/upgrades/*-finish*/media/.htaccess') ?: [];
    bts_check($manual['code'] === 0 && str_contains($manual['output'], 'media/.htaccess: repaired') && (string)file_get_contents($root . '/media/.htaccess') === $rules && count($saved) === 1 && str_ends_with((string)file_get_contents($saved[0]), "# Owner change\n"), 'run-migrations.php --run repairs a changed media/.htaccess and keeps the changed copy in a backup');
    $check = bms_finish_cli([$root . '/scripts/run-migrations.php', '--check'], $root);
    bts_check($check['code'] === 0 && !str_contains($check['output'], 'media/.htaccess'), 'run-migrations.php --check changes and reports no site files');
    bts_check(bms_finish_media_snapshot($root) === $media, 'run-migrations.php leaves uploaded media byte-identical');

    // The owner-run helper, run from an extracted package with --site-root.
    unlink($root . '/media/.htaccess');
    bms_finish_seed_repository_files($root);
    $next = bms_finish_package($source, $work, '99.0.1');
    $helper = bms_finish_cli(array_merge([$next['root'] . '/scripts/deploy-update.php', '--site-root=' . $root, '--yes', '--confirm-db-backup'], $isRoot ? ['--allow-root'] : [], [$next['zip']]), $next['root']);
    clearstatcache();
    bts_check($helper['code'] === 0 && str_contains($helper['output'], 'Deployment check passed.'), 'The owner-run helper upgrades and passes its deployment check');
    bts_check((string)@file_get_contents($root . '/media/.htaccess') === $rules && !file_exists($root . '/CLAUDE.md') && !file_exists($root . '/.gitattributes') && str_contains($helper['output'], 'Removed CLAUDE.md and .gitattributes'), 'The owner-run helper leaves media/.htaccess current and removes the root repository files');
    bts_check(bms_finish_media_snapshot($root) === $media, 'The owner-run helper leaves uploaded media byte-identical');
    bts_check(count(bms_finish_backup_folders($root)) === 3 && str_contains($helper['output'], 'older upgrade backup'), 'The owner-run helper keeps the three newest upgrade backups and says which it removed');

    // A media folder the upgrading account cannot write: the upgrade goes
    // ahead on both paths, and the post-upgrade step says so.
    if ($isRoot) {
        fwrite(STDOUT, "NOTE Running as root, which can write any folder; the unwritable media folder checks run only as another user.\n");
    } else {
        unlink($root . '/media/.htaccess');
        chmod($root . '/media', 0555);
        try {
            // Admin > Upgrade.
            $third = bms_finish_package($source, $work, '99.0.2');
            $upgradePage = bts_request($site, '/admin/upgrade.php', $owner);
            $precheck = bts_request($site, '/admin/upgrade.php', $owner, ['csrf_token' => bts_token($upgradePage['body'])], ['files' => ['upgrade_zip' => ['bonumark-stream-v99.0.2.zip', 'application/zip', (string)file_get_contents($third['zip'])]]]);
            bts_check($precheck['status'] === 200 && str_contains($precheck['body'], '<span>Software write access</span><strong>Ready</strong>') && preg_match('/name="confirm_upgrade"[^>]*disabled/', $precheck['body']) !== 1, 'Admin > Upgrade offers the upgrade when the media folder is not writable');
            $run = bts_request($site, '/admin/upgrade.php', $owner, ['csrf_token' => bts_token($precheck['body']), 'confirm_upgrade' => '1']);
            bts_request($site, '/admin/upgrade.php?post_upgrade=1', $owner);
            $dashboard = bts_request($site, '/admin/', $owner);
            clearstatcache();
            bts_check($run['status'] === 302 && str_contains($run['location'], 'post_upgrade=1') && trim((string)file_get_contents($root . '/VERSION')) === '99.0.2', 'Admin > Upgrade completes when the media folder is not writable');
            bts_check(!file_exists($root . '/media/.htaccess') && str_contains($dashboard['body'], 'media/.htaccess was not installed because the account running the upgrade cannot write to the media folder. Uploaded media was not changed. Copy media/.htaccess from the release ZIP'), 'Admin > Upgrade reports the unwritable media folder and the manual step');
            bts_check(bms_finish_media_snapshot($root) === $media, 'Admin > Upgrade leaves uploaded media byte-identical when the media folder is not writable');

            // The owner-run helper inside the site.
            $fourth = bms_finish_package($source, $work, '99.0.3');
            $precheck = bms_finish_cli([$root . '/scripts/deploy-update.php', '--check', $fourth['zip']], $root);
            bts_check($precheck['code'] === 0 && str_contains($precheck['output'], 'Precheck passed.') && !str_contains($precheck['output'], 'BLOCKED'), 'The owner-run helper precheck passes when the media folder is not writable');
            $helper = bms_finish_cli([$root . '/scripts/deploy-update.php', '--yes', '--confirm-db-backup', $fourth['zip']], $root);
            clearstatcache();
            bts_check(str_contains($helper['output'], 'Bonumark Stream upgrade completed.') && trim((string)file_get_contents($root . '/VERSION')) === '99.0.3', 'The owner-run helper completes the upgrade when the media folder is not writable');
            bts_check(str_contains($helper['output'], 'media/.htaccess: not_writable') && str_contains($helper['output'], 'WARNING: media/.htaccess was not installed because the account running the upgrade cannot write to the media folder.') && str_contains($helper['output'], 'Package-managed file is missing: media/.htaccess'), 'The owner-run helper reports the unwritable media folder, and its closing check names the file');
            bts_check(bms_finish_media_snapshot($root) === $media, 'The owner-run helper leaves uploaded media byte-identical when the media folder is not writable');
        } finally {
            chmod($root . '/media', 0755);
        }
        // Once the folder is writable, the manual migration helper finishes the files.
        $manual = bms_finish_cli([$root . '/scripts/run-migrations.php', '--run'], $root);
        $deployment = bms_finish_cli([$root . '/scripts/deployment-check.php'], $root);
        clearstatcache();
        bts_check(str_contains($manual['output'], 'media/.htaccess: installed') && (string)@file_get_contents($root . '/media/.htaccess') === $rules && $deployment['code'] === 0, 'Once the media folder is writable, run-migrations.php --run installs media/.htaccess and the deployment check passes');
    }

    // Admin > Upgrade on PHP's opcode cache, told not to check file times:
    // it keeps running what it compiled until it is told the files changed.
    // The upgrader tells it, so the request after an upgrade runs the files
    // the upgrade installed.
    $cached = bts_site_start([
        'config' => ['site_name' => 'Upgrade Opcode Cache Fixture'],
        'php_ini' => ['opcache.enable=1', 'opcache.validate_timestamps=0', 'opcache.file_update_protection=0', 'upload_max_filesize=24M', 'post_max_size=25M', 'memory_limit=256M'],
    ]);
    $cachedRoot = bts_site($cached)['root'];
    $homeTemplate = $cachedRoot . '/_bonumark_stream/app/views/default/templates/home.php';
    $homeSource = (string)file_get_contents($homeTemplate);
    file_put_contents($homeTemplate, $homeSource . "<!-- bms-compiled-before-upgrade -->\n");
    $visitor = [];
    $compiled = bts_request($cached, '/', $visitor);
    file_put_contents($homeTemplate, $homeSource);
    $stale = bts_request($cached, '/', $visitor);
    bts_check(str_contains($compiled['body'], '<!-- bms-compiled-before-upgrade -->') && str_contains($stale['body'], '<!-- bms-compiled-before-upgrade -->'),
        'With the opcode cache on, the home page keeps running code compiled from a file since replaced on disk');
    $cachedOwner = bts_sign_in($cached)['cookies'];
    $upgradePage = bts_request($cached, '/admin/upgrade.php', $cachedOwner);
    $precheck = bts_request($cached, '/admin/upgrade.php', $cachedOwner, ['csrf_token' => bts_token($upgradePage['body'])], ['files' => ['upgrade_zip' => ['bonumark-stream-v99.0.0.zip', 'application/zip', (string)file_get_contents($package['zip'])]]]);
    $run = bts_request($cached, '/admin/upgrade.php', $cachedOwner, ['csrf_token' => bts_token($precheck['body']), 'confirm_upgrade' => '1']);
    $finish = bts_request($cached, '/admin/upgrade.php?post_upgrade=1', $cachedOwner);
    $after = bts_request($cached, '/', $visitor);
    clearstatcache();
    bts_check($run['status'] === 302 && str_contains($run['location'], 'post_upgrade=1') && $finish['status'] === 302 && trim((string)file_get_contents($cachedRoot . '/VERSION')) === '99.0.0',
        'Admin > Upgrade completes on the opcode cache');
    bts_check($after['status'] === 200 && str_contains($after['body'], '</html>') && !str_contains($after['body'], '<!-- bms-compiled-before-upgrade -->'),
        'The home page after the upgrade runs the files the upgrade installed, not code compiled before it');
    bts_site_stop($cached);
} catch (Throwable $e) {
    bts_check(false, 'Unexpected ' . get_class($e) . ': ' . $e->getMessage());
    if (isset($root) && is_file($root . '/http.log')) {
        fwrite(STDOUT, substr((string)file_get_contents($root . '/http.log'), -3000) . "\n");
    }
}

bts_finish('Upgrade finish runtime test');
