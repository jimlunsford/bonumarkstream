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
 * Finishing also installs a missing root NOTICE, byte for byte, from the
 * release's copy in _bonumark_stream/app/root-files/, since the upgrader of
 * an earlier version does not install it.
 * The deployment check that the owner-run helper of an earlier version loads
 * into its own process finishes the upgrade, and runs the check, in new
 * processes that run this release; where PHP cannot start a process, the
 * check runs in the helper's process and still reports what is missing.
 * When the test runs as a user other than root, a media folder the upgrading
 * account cannot write must not stop Admin > Upgrade or the owner-run helper,
 * and both must report it.
 *
 * The same upgrade replaces the root files the release manages that the owner
 * changed or deleted (CHANGELOG.md, analytics.php, manifest.php,
 * profile-export.php, pwa-icon.php, sw.js), removes the leftovers of the
 * retired profile-editorial and profile-split themes but keeps an owner's
 * theme that reuses a retired name, and leaves uploads/ alone and out of its
 * backup. Its backup's copy of config.php has mode 0640, as the installer
 * writes config.php. The request after it creates a missing runtime folder and names
 * one it cannot create. The deployment check prints each section it passes;
 * given a changed, a missing and an obsolete package file, a missing runtime
 * folder and a pending migration, it names each and changes nothing; and it
 * skips manifest entries for repository files. The package smoke test
 * refuses to run in an installed site.
 *
 * A second site, installed from a release package, has upgrades stop part
 * way. One is refused before it changes anything, since the site has a file
 * where the release has a folder. One stops at its last file, once it has
 * removed the files the release no longer has, and puts back only what it
 * changed. The
 * owner-run helper shows its plan and stops when run as root without
 * --allow-root, without --yes where no one can answer, on an answer other
 * than UPGRADE (in any capitalization), and without a confirmed database
 * backup. An upgrade whose migration stops keeps the new software and
 * records the recovery; the helper refuses another package of that version
 * until the owner accepts it, then the upgrade runs the SQL migration and
 * the new release's code the PHP step.
 *
 * On PHP's opcode cache, told not to check file times, the request after
 * Admin > Upgrade runs the files the upgrade installed, not code the cache
 * compiled before it. Where no site may clear that cache, the old code runs on,
 * and Admin > Upgrade says to restart PHP.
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
 * version number and a manifest of every packaged file. $leaveOut names
 * files the package does not have; $extra adds files (path => contents).
 *
 * @return array{zip:string, root:string}
 */
function bms_finish_package(string $source, string $work, string $version, array $leaveOut = [], array $extra = []): array
{
    $root = $work . '/package-' . $version . '/bonumark-stream-v' . $version;
    mkdir($root, 0755, true);
    bms_finish_copy($source, $root, static fn(string $relative): bool => !bms_finish_repository_only($relative) && !bms_finish_runtime_path($relative) && !in_array($relative, $leaveOut, true));
    foreach ($extra as $relative => $contents) {
        @mkdir(dirname($root . '/' . $relative), 0755, true);
        file_put_contents($root . '/' . $relative, $contents);
    }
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
    bms_finish_zip($root, $version, $zipPath);
    return ['zip' => $zipPath, 'root' => $root];
}

/** Zip a package folder under bonumark-stream-v<version>/. An archive comment changes the ZIP's SHA-256, not its files. */
function bms_finish_zip(string $root, string $version, string $zipPath, string $comment = ''): void
{
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Could not build the release package.');
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        $zip->addFile($file->getPathname(), 'bonumark-stream-v' . $version . '/' . str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1)));
    }
    if ($comment !== '') {
        $zip->setArchiveComment($comment);
    }
    $zip->close();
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
function bms_finish_cli(array $arguments, string $cwd, ?array $environment = null): array
{
    $run = bts_capture(array_merge([PHP_BINARY, '-d', 'opcache.enable_cli=0'], $arguments), null, 600, $environment, $cwd);
    return ['code' => $run['status'], 'output' => $run['stdout'] . $run['stderr']];
}

/**
 * Run a PHP CLI script on a terminal, as an owner does, and type each answer
 * once the script has printed its prompt. Returns null where PHP cannot give
 * a new process a terminal. A run that has not ended after 30 seconds is
 * stopped, and fails the test.
 *
 * @param list<array{0:string,1:string}> $answers each prompt, and the line typed after it
 * @return array{code:int, output:string}|null
 */
function bms_finish_tty(array $arguments, string $cwd, array $answers): ?array
{
    // A prompt is answered as it appears, which a command run to its end
    // cannot do, so this keeps its own terminal pipes; the harness tracks the
    // process, so a test that is stopped stops it too.
    $process = @proc_open(array_merge([PHP_BINARY, '-d', 'opcache.enable_cli=0'], $arguments), [0 => ['pty'], 1 => ['pty'], 2 => ['pty']], $pipes, $cwd);
    if (!is_resource($process)) {
        return null;
    }
    $pid = (string)proc_get_status($process)['pid'];
    bts_track('process', $pid, (string)$arguments[0]);
    stream_set_blocking($pipes[1], false);
    $output = '';
    $offset = 0;
    $code = -1;
    $deadline = microtime(true) + 30;
    $ended = false;
    while (microtime(true) < $deadline) {
        $read = [$pipes[1]];
        $write = null;
        $except = null;
        if (@stream_select($read, $write, $except, 0, 100000) > 0) {
            $chunk = @fread($pipes[1], 8192);
            $output .= is_string($chunk) ? $chunk : '';
        }
        if ($answers !== [] && ($at = strpos($output, $answers[0][0], $offset)) !== false) {
            fwrite($pipes[0], $answers[0][1] . "\n");
            $offset = $at + strlen($answers[0][0]);
            array_shift($answers);
        }
        $status = proc_get_status($process);
        if (!$status['running']) {
            $code = (int)$status['exitcode'];
            $ended = true;
            // What the script wrote last; the terminal reports an error once it is read.
            for ($attempt = 0; $attempt < 20; $attempt++) {
                $chunk = @fread($pipes[1], 8192);
                if (!is_string($chunk) || $chunk === '') {
                    break;
                }
                $output .= $chunk;
            }
            break;
        }
    }
    if (!$ended) {
        proc_terminate($process, 9);
    }
    foreach ($pipes as $pipe) {
        @fclose($pipe);
    }
    proc_close($process);
    bts_untrack('process', $pid);
    if (!$ended) {
        bts_check(false, 'The terminal run of ' . basename((string)$arguments[0]) . ' ended within 30 seconds');
    }
    return ['code' => $code, 'output' => str_replace("\r\n", "\n", $output)];
}

/** SHA-256 of every package-managed software file in the site, outside media/, with its modification time when $times is true. */
function bms_finish_software_snapshot(string $site, bool $times = false): array
{
    $snapshot = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($site, FilesystemIterator::SKIP_DOTS)) as $file) {
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($site) + 1));
        if (!str_starts_with($relative, 'media/') && bms_package_managed_software_path($relative)) {
            clearstatcache(true, $file->getPathname());
            $snapshot[$relative] = hash_file('sha256', $file->getPathname()) . ($times ? ' ' . filemtime($file->getPathname()) : '');
        }
    }
    ksort($snapshot);
    return $snapshot;
}

/** Every folder and file (SHA-256) in the site, except the test server's sessions and log. */
function bms_finish_tree_snapshot(string $site): array
{
    $snapshot = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($site, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $file) {
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($site) + 1));
        if ($relative !== 'http.log' && $relative !== 'sessions' && !str_starts_with($relative, 'sessions/')) {
            $snapshot[$relative] = $file->isDir() ? 'folder' : (string)hash_file('sha256', $file->getPathname());
        }
    }
    ksort($snapshot);
    return $snapshot;
}

/** Each Admin notice on a page, as "<title>: <message>". */
function bms_finish_notices(string $body): array
{
    preg_match_all('#<div class="flash notice [a-z]+" role="[a-z]+"><span class="notice-icon" aria-hidden="true">[^<]*</span><div class="notice-copy"><strong>([^<]*)</strong><p>(.*?)</p></div></div>#s', $body, $matches, PREG_SET_ORDER);
    return array_map(static fn(array $match): string => html_entity_decode($match[1] . ': ' . $match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'), $matches);
}

/**
 * Upload a release ZIP to Admin > Upgrade and run it, for an upgrade that
 * stops: returns the precheck, the run, and the upgrade page it returns to.
 *
 * @return array{precheck:array, run:array, page:array}
 */
function bms_finish_admin_upgrade(string $site, array &$owner, string $zip, string $name): array
{
    $upgradePage = bts_request($site, '/admin/upgrade.php', $owner);
    $precheck = bts_request($site, '/admin/upgrade.php', $owner, ['csrf_token' => bts_token($upgradePage['body'])], ['files' => ['upgrade_zip' => [$name, 'application/zip', (string)file_get_contents($zip)]]]);
    $run = bts_request($site, '/admin/upgrade.php', $owner, ['csrf_token' => bts_token($precheck['body']), 'confirm_upgrade' => '1']);
    $page = bts_request($site, '/admin/upgrade.php', $owner);
    clearstatcache();
    return ['precheck' => $precheck, 'run' => $run, 'page' => $page];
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
    // Root files the release manages, which the owner changed or deleted.
    $ownerChanged = ['CHANGELOG.md', 'manifest.php', 'profile-export.php', 'pwa-icon.php', 'sw.js'];
    foreach ($ownerChanged as $relative) {
        file_put_contents($root . '/' . $relative, $relative === 'CHANGELOG.md' ? "\nOwner note.\n" : "\n// Owner change\n", FILE_APPEND);
    }
    unlink($root . '/analytics.php');
    // Leftovers of the declarative proof themes that earlier packages
    // bundled, and the owner's own theme under a retired name.
    foreach (['profile-editorial' => 'bundled-declarative-proof-theme', 'profile-split' => 'bundled-declarative-proof-theme', 'microblog-stream' => 'custom'] as $slug => $marker) {
        @mkdir($root . '/_bonumark_stream/themes/' . $slug, 0755, true);
        @mkdir($root . '/assets/themes/' . $slug, 0755, true);
        file_put_contents($root . '/_bonumark_stream/themes/' . $slug . '/theme.json', (string)json_encode(['name' => $slug, 'slug' => $slug, 'version' => '1.0.0', 'package' => $marker], JSON_PRETTY_PRINT) . "\n");
        file_put_contents($root . '/assets/themes/' . $slug . '/theme.css', '/* ' . $slug . " */\n");
    }
    $ownerTheme = [(string)file_get_contents($root . '/_bonumark_stream/themes/microblog-stream/theme.json'), (string)file_get_contents($root . '/assets/themes/microblog-stream/theme.css')];
    // The owner edited assets/themes/.htaccess.
    $themeRulesEdited = (string)file_get_contents($root . '/assets/themes/.htaccess') . "# Owner change\n";
    file_put_contents($root . '/assets/themes/.htaccess', $themeRulesEdited);
    // An upload an earlier release kept in uploads/.
    @mkdir($root . '/uploads/2026', 0755, true);
    file_put_contents($root . '/uploads/2026/old-upload.jpg', random_bytes(3072));
    touch($root . '/uploads/2026/old-upload.jpg', 1700000000);
    $upload = hash_file('sha256', $root . '/uploads/2026/old-upload.jpg') . ' 1700000000';
    $media = bms_finish_media_snapshot($root);
    $package = bms_finish_package($source, $work, '99.0.0');
    $rules = (string)file_get_contents($package['root'] . '/media/.htaccess');
    bts_check($rules !== '' && filesize($package['zip']) < 20 * 1024 * 1024, 'The release package carries media/.htaccess and fits the Admin upload limit');
    require_once $root . '/_bonumark_stream/app/upgrader.php';
    $copied = bms_upgrade_software_items($package['root']);
    bts_check($copied !== [] && !array_filter($copied, static fn(string $item): bool => $item === 'media' || str_starts_with($item, 'media/')), "The site's upgrader copies nothing into media/, like the upgraders of v0.8.5 and earlier");
    // A package without a file list gets the upgrader's own list of software.
    @mkdir($work . '/unlisted/_bonumark_stream/app', 0755, true);
    file_put_contents($work . '/unlisted/_bonumark_stream/RELEASE-MANIFEST.json', "{}\n");
    $unlisted = bms_upgrade_software_items($work . '/unlisted');
    bts_check(in_array('profile-export.php', $unlisted, true) && in_array('_bonumark_stream/app', $unlisted, true), "Given a package without a file list, the site's upgrader still selects profile-export.php among the software it replaces");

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
    bts_check((string)file_get_contents($root . '/assets/themes/.htaccess') === (string)file_get_contents($package['root'] . '/assets/themes/.htaccess'), "Before the redirect, the file copy has replaced the owner's assets/themes/.htaccess with the release's copy");
    bts_check(trim((string)file_get_contents($root . '/VERSION')) === '99.0.0' && hash_file('sha256', $root . '/_bonumark_stream/app/upgrader.php') === hash_file('sha256', $package['root'] . '/_bonumark_stream/app/upgrader.php'), 'The package replaced the site software, the upgrader included');
    // Runtime storage for the request after the upgrade: a folder that is
    // missing, and one whose name a file holds.
    bts_remove_tree($root . '/_bonumark_stream/import-staging');
    bts_remove_tree($root . '/_bonumark_stream/tmp/exports');
    file_put_contents($root . '/_bonumark_stream/tmp/exports', "A file where a folder belongs\n");

    $finish = bts_request($site, '/admin/upgrade.php?post_upgrade=1', $owner);
    bts_check($finish['status'] === 302, 'The post-upgrade request completes');
    clearstatcache();
    bts_check(is_dir($root . '/_bonumark_stream/import-staging') && is_writable($root . '/_bonumark_stream/import-staging'), 'The request after the upgrade creates the missing runtime folder _bonumark_stream/import-staging');
    bts_check(is_file($root . '/media/.htaccess') && (string)file_get_contents($root . '/media/.htaccess') === $rules, 'Admin > Upgrade installs media/.htaccess from the release, byte for byte');
    bts_check(bms_finish_media_snapshot($root) === $media, 'Every uploaded media file is byte-identical, keeps its time, and no other file appears in media/');
    bts_check(!file_exists($root . '/CLAUDE.md') && !file_exists($root . '/.gitattributes'), 'Admin > Upgrade removes the root CLAUDE.md and .gitattributes');
    bts_check(is_file($root . '/CLAUDE.md.bak') && is_file($root . '/_bonumark_stream/data/CLAUDE.md') && is_file($root . '/media/CLAUDE.md') && is_file($root . '/.github/workflows/compatibility.yml'), 'Files with similar names elsewhere stay');
    $removedCopies = glob($root . '/_bonumark_stream/backups/upgrades/*/_removed-software/CLAUDE.md') ?: [];
    bts_check(count($removedCopies) === 1 && (string)file_get_contents($removedCopies[0]) === "# Contributor notes from an earlier package\n", 'The removed CLAUDE.md is kept in the upgrade backup');
    $dashboard = bts_request($site, '/admin/', $owner);
    bts_check(str_contains($dashboard['body'], 'Installed media/.htaccess from this release.') && str_contains($dashboard['body'], 'Removed CLAUDE.md and .gitattributes from the site root.'), 'The owner is told what the upgrade installed and removed');
    bts_check((string)file_get_contents($root . '/assets/themes/.htaccess') === $themeRulesEdited, "Finishing Admin > Upgrade puts back the owner's edited assets/themes/.htaccess from the upgrade backup");
    bts_check(in_array("Warning: assets/themes/.htaccess was edited on this site, so the upgrade kept it. This release's copy may hold rules it lacks: compare it with _bonumark_stream/app/server-rules/theme-assets.htaccess. System Check reports it until the two match.", bms_finish_notices($dashboard['body']), true),
        'The owner is told the upgrade left the edited assets/themes/.htaccess as it is');
    $backups = bms_finish_backup_folders($root);
    bts_check(count($backups) === 3 && array_slice($backups, 0, 2) === ['20010301-000000', '20010401-000000'] && is_file($root . '/_bonumark_stream/backups/upgrades/' . $backups[2] . '/UPGRADE.txt'), 'Admin > Upgrade keeps the three newest upgrade backups, its own included');
    bts_check(str_contains($dashboard['body'], 'Removed 2 older upgrade backups from _bonumark_stream/backups/upgrades/: 20010101-000000, 20010201-000000.'), 'The owner is told which older upgrade backups were removed');
    bts_check(in_array('Warning: Upgrade completed, but some runtime storage still needs hosting attention: _bonumark_stream/tmp/exports. Run System Check for details.', bms_finish_notices($dashboard['body']), true),
        'The owner is told which runtime folder still needs hosting attention, and only that one');
    unlink($root . '/_bonumark_stream/tmp/exports');
    mkdir($root . '/_bonumark_stream/tmp/exports', 0755);

    // The root files the release manages are the release's copies again.
    clearstatcache();
    $notReplaced = static fn(array $files): array => array_values(array_filter($files, static fn(string $relative): bool => (string)@file_get_contents($root . '/' . $relative) !== (string)file_get_contents($package['root'] . '/' . $relative)));
    bts_check($notReplaced(['profile-export.php']) === [], 'Admin > Upgrade replaces a changed profile-export.php with the release copy');
    bts_check($notReplaced(['CHANGELOG.md', 'analytics.php']) === [], 'Admin > Upgrade replaces a changed CHANGELOG.md and restores a deleted analytics.php' . ($notReplaced(['CHANGELOG.md', 'analytics.php']) === [] ? '' : ' (not: ' . implode(', ', $notReplaced(['CHANGELOG.md', 'analytics.php'])) . ')'));
    bts_check($notReplaced(['manifest.php', 'pwa-icon.php', 'sw.js']) === [], 'Admin > Upgrade replaces a changed manifest.php, pwa-icon.php and sw.js' . ($notReplaced(['manifest.php', 'pwa-icon.php', 'sw.js']) === [] ? '' : ' (not: ' . implode(', ', $notReplaced(['manifest.php', 'pwa-icon.php', 'sw.js'])) . ')'));
    // Retired proof themes go, the owner's theme under a retired name stays.
    $backupRoot = $root . '/_bonumark_stream/backups/upgrades/' . $backups[2];
    $leftovers = array_values(array_filter(['_bonumark_stream/themes/profile-editorial', 'assets/themes/profile-editorial', '_bonumark_stream/themes/profile-split', 'assets/themes/profile-split'], static fn(string $relative): bool => file_exists($root . '/' . $relative)));
    bts_check($leftovers === [], 'Admin > Upgrade removes the leftovers of the retired profile-editorial and profile-split themes, folders included' . ($leftovers === [] ? '' : ' (left: ' . implode(', ', $leftovers) . ')'));
    bts_check(is_file($backupRoot . '/_removed-software/_bonumark_stream/themes/profile-editorial/theme.json') && is_file($backupRoot . '/_removed-software/assets/themes/profile-split/theme.css'), 'The removed theme files are kept in the upgrade backup');
    bts_check([(string)@file_get_contents($root . '/_bonumark_stream/themes/microblog-stream/theme.json'), (string)@file_get_contents($root . '/assets/themes/microblog-stream/theme.css')] === $ownerTheme,
        "The owner's theme under the retired name microblog-stream, without a bundled marker, stays as it was");
    // uploads/ is owner data, like media/.
    bts_check(hash_file('sha256', $root . '/uploads/2026/old-upload.jpg') . ' ' . filemtime($root . '/uploads/2026/old-upload.jpg') === $upload, 'An upload in uploads/ is byte-identical and keeps its time');
    bts_check(is_file($backupRoot . '/admin/upgrade.php') && !file_exists($backupRoot . '/media') && !file_exists($backupRoot . '/uploads'), 'The upgrade backup holds the software it replaced, and neither media/ nor uploads/');
    $backupConfig = $backupRoot . '/_bonumark_stream/config.php';
    $backupConfigMode = is_file($backupConfig) ? fileperms($backupConfig) & 0777 : -1;
    bts_check($backupConfigMode === 0640 && (string)file_get_contents($backupConfig) === (string)file_get_contents($root . '/_bonumark_stream/config.php'),
        'The upgrade backup holds a copy of config.php with mode 0640, as the installer writes config.php, so only its owner and group can read it (' . ($backupConfigMode < 0 ? 'missing' : sprintf('%04o', $backupConfigMode)) . ')');

    $systemCheck = bts_request($site, '/admin/system-check.php', $owner);
    bts_check(str_contains($systemCheck['body'], 'Media folder rules') && str_contains($systemCheck['body'], 'media/.htaccess matches this release.'), 'System Check reports media/.htaccess as current');
    bts_check(str_contains($systemCheck['body'], 'Theme folder rules') && str_contains($systemCheck['body'], 'assets/themes/.htaccess was edited on this site, so upgrades keep it.'), 'System Check reports the edited assets/themes/.htaccess');
    // The owner replaces it with this release's copy.
    file_put_contents($root . '/assets/themes/.htaccess', (string)file_get_contents($package['root'] . '/assets/themes/.htaccess'));
    $systemCheck = bts_request($site, '/admin/system-check.php', $owner);
    bts_check(str_contains($systemCheck['body'], 'assets/themes/.htaccess matches this release.'), 'Once it is this release\'s copy, System Check reports assets/themes/.htaccess as current');
    $deployment = bms_finish_cli([$root . '/scripts/deployment-check.php'], $root);
    bts_check($deployment['code'] === 0 && str_contains($deployment['output'], 'Deployment check passed.'), 'The deployment check passes after the upgrade');
    $databaseVersion = (string)$pdo->query('SELECT VERSION()')->fetchColumn();
    preg_match('/^\d+\.\d+\.\d+/', $databaseVersion, $databaseNumber);
    $databaseServer = (stripos($databaseVersion, 'mariadb') !== false ? 'MariaDB ' : 'MySQL ') . ($databaseNumber[0] ?? $databaseVersion);
    $lines = explode("\n", $deployment['output']);
    $missing = array_values(array_diff(['Version markers: PASS (99.0.0)', 'Package-managed file integrity: PASS', 'Obsolete package files: PASS (0 found)', 'Runtime directory presence: PASS', 'Database compatibility: PASS ' . $databaseServer, 'Pending database migrations: PASS (0)', 'Deployment check passed.',
        'Next: open Admin > System Check for PHP runtime writability, private HTTP protection, web-based upgrade capability, and theme ZIP installation capability.'], $lines));
    bts_check($missing === [], 'The deployment check reports each section it passed: version markers, file integrity, obsolete files, runtime folders, the database server and pending migrations' . ($missing === [] ? '' : ' (missing: ' . implode(' | ', $missing) . ')'));

    // A changed, a missing and an obsolete package file, a missing runtime
    // folder and a pending migration: the check names each, and changes
    // nothing. Files the release does not manage are not reported.
    $readme = (string)file_get_contents($root . '/README.md');
    $license = (string)file_get_contents($root . '/LICENSE');
    file_put_contents($root . '/README.md', $readme . "\nOwner change\n");
    unlink($root . '/LICENSE');
    file_put_contents($root . '/docs/HISTORY.md', "A file an earlier release had.\n");
    file_put_contents($root . '/admin/upgrade-finish-own.php', "<?php\n// A file of the owner's.\n");
    file_put_contents($root . '/_bonumark_stream/migrations/9999_upgrade_finish_probe.php', "<?php\nreturn ['DO 0'];\n");
    bts_remove_tree($root . '/_bonumark_stream/import-staging');
    file_put_contents($root . '/owner-notes.txt', "Owner file\n");
    @mkdir($root . '/assets/themes/owner-theme', 0755, true);
    file_put_contents($root . '/assets/themes/owner-theme/theme.css', "/* Owner theme */\n");
    $tree = bms_finish_tree_snapshot($root);
    $ledger = $pdo->query('SELECT migration FROM `' . bms_table('migrations') . '` ORDER BY migration')->fetchAll(PDO::FETCH_COLUMN);
    $failing = bms_finish_cli([$root . '/scripts/deployment-check.php'], $root);
    $lines = explode("\n", $failing['output']);
    bts_check($failing['code'] === 1 && in_array('FAIL: Package-managed file hash mismatch: README.md', $lines, true) && in_array('FAIL: Package-managed file is missing: LICENSE', $lines, true) && !in_array('Package-managed file integrity: PASS', $lines, true),
        'The deployment check fails with exit code 1 and names the changed and the missing package file');
    bts_check(in_array('FAIL: Obsolete package-managed files remain from an older release: docs/HISTORY.md', $lines, true)
        && preg_grep('/^NOTE: Files in the release\'s folders that no release shipped, kept by upgrades as yours: _bonumark_stream\/migrations\/9999_upgrade_finish_probe\.php, admin\/upgrade-finish-own\.php\b.*\. Delete any you did not put there\.$/', $lines) !== []
        && !str_contains($failing['output'], 'owner-notes') && !str_contains($failing['output'], 'owner-theme') && !str_contains($failing['output'], 'microblog-stream') && !str_contains($failing['output'], 'uploads/'),
        "The deployment check names the obsolete package files, in order, says which file is the owner's, and names no other owner file, owner theme, or upload");
    bts_check(in_array('FAIL: Required runtime directory is missing: _bonumark_stream/import-staging', $lines, true) && !in_array('Runtime directory presence: PASS', $lines, true), 'The deployment check names the missing runtime folder');
    bts_check(in_array('FAIL: Pending database migrations: 9999_upgrade_finish_probe. Run php scripts/run-migrations.php --check and complete the owner-run migration workflow.', $lines, true) && !in_array('Pending database migrations: PASS (0)', $lines, true),
        'The deployment check names the pending migration and the owner-run workflow');
    bts_check(in_array('Database compatibility: PASS ' . $databaseServer, $lines, true) && in_array('Admin > System Check remains authoritative for PHP runtime writability, private HTTP protection, web-based upgrades, and theme ZIP installation.', $lines, true) && !in_array('Deployment check passed.', $lines, true),
        'It still reports the database server it checked, and says System Check remains authoritative');
    bts_check(bms_finish_tree_snapshot($root) === $tree && $pdo->query('SELECT migration FROM `' . bms_table('migrations') . '` ORDER BY migration')->fetchAll(PDO::FETCH_COLUMN) === $ledger, 'The deployment check changes no file, folder or migration record');
    file_put_contents($root . '/README.md', $readme);
    file_put_contents($root . '/LICENSE', $license);
    unlink($root . '/docs/HISTORY.md');
    unlink($root . '/admin/upgrade-finish-own.php');
    unlink($root . '/_bonumark_stream/migrations/9999_upgrade_finish_probe.php');
    mkdir($root . '/_bonumark_stream/import-staging', 0755);
    unlink($root . '/owner-notes.txt');
    bts_remove_tree($root . '/assets/themes/owner-theme');
    // The manifest of an earlier release also listed repository files, here
    // one that differs and one that is gone. They are not checked.
    $manifestPath = $root . '/_bonumark_stream/RELEASE-MANIFEST.json';
    $manifestBytes = (string)file_get_contents($manifestPath);
    $earlier = json_decode($manifestBytes, true);
    $earlier['files'][] = ['path' => '.github/workflows/compatibility.yml', 'sha256' => str_repeat('0', 64)];
    $earlier['files'][] = ['path' => 'CLAUDE.md', 'sha256' => str_repeat('0', 64)];
    file_put_contents($manifestPath, (string)json_encode($earlier, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    $listed = bms_finish_cli([$root . '/scripts/deployment-check.php'], $root);
    file_put_contents($manifestPath, $manifestBytes);
    bts_check($listed['code'] === 0 && str_contains($listed['output'], 'Package-managed file integrity: PASS') && !str_contains($listed['output'], '.github') && !str_contains($listed['output'], 'CLAUDE.md'),
        'The deployment check skips manifest entries for repository files the release does not manage');

    // The site was copied from this tree, tests included. The packages it
    // upgraded to leave the tests out, as release packages do, so the
    // upgrades removed them as obsolete package files.
    bts_check(!file_exists($root . '/scripts/smoke-test.php') && is_file($root . '/scripts/deploy-update.php'),
        'The upgrades removed the tests the site had, which the packages do not hold, and kept the owner tools');

    // The package smoke test is for a release tree, not an installed site:
    // either installed.lock or config.php marks one. A site installed from
    // a checkout has it, so this tree's copy runs from inside the site.
    $smokeRefusal = 'Bonumark package smoke test is for a clean source/release tree, not an installed site. Use Admin > System Check for live installation diagnostics.';
    copy($source . '/scripts/smoke-test.php', $root . '/scripts/smoke-test.php');
    $smoke = bms_finish_cli([$root . '/scripts/smoke-test.php'], $root);
    unlink($root . '/scripts/smoke-test.php');
    bts_check($smoke['code'] === 2 && trim($smoke['output']) === $smokeRefusal, 'The package smoke test refuses to run in an installed site, with exit code 2, and points to Admin > System Check');
    $marked = [];
    foreach (['installed.lock', 'config.php'] as $marker) {
        @mkdir($work . '/smoke-' . $marker . '/scripts', 0755, true);
        @mkdir($work . '/smoke-' . $marker . '/_bonumark_stream', 0755, true);
        copy($source . '/scripts/smoke-test.php', $work . '/smoke-' . $marker . '/scripts/smoke-test.php');
        file_put_contents($work . '/smoke-' . $marker . '/_bonumark_stream/' . $marker, $marker === 'config.php' ? "<?php\nreturn [];\n" : '');
        $run = bms_finish_cli([$work . '/smoke-' . $marker . '/scripts/smoke-test.php'], $work . '/smoke-' . $marker);
        $marked[] = $marker . ': ' . $run['code'] . ' ' . (trim($run['output']) === $smokeRefusal ? 'refused' : 'ran');
    }
    bts_check($marked === ['installed.lock: 2 refused', 'config.php: 2 refused'], 'It refuses a tree with _bonumark_stream/installed.lock alone, and one with config.php alone (' . implode(', ', $marked) . ')');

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
$functions = $site . '/_bonumark_stream/app/functions-files.php';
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
    // NOTICE is a root file the upgrader of an earlier version does not
    // install, so the site it upgraded has none.
    unlink($root . '/NOTICE');
    $older = bms_finish_cli([$work . '/older-helper.php', $root], $root);
    clearstatcache();
    bts_check($older['code'] === 0 && str_contains($older['output'], "Finishing the upgrade with this release's code:") && str_contains($older['output'], 'media/.htaccess: installed')
        && str_contains($older['output'], 'Deployment check passed.') && (string)@file_get_contents($root . '/media/.htaccess') === $rules,
        'The deployment check an older owner-run helper loads finishes the upgrade in new processes, which install media/.htaccess, and passes');
    bts_check(str_contains($older['output'], 'Installed NOTICE from this release. It was missing from the site root.')
        && (string)@file_get_contents($root . '/NOTICE') === (string)file_get_contents($package['root'] . '/NOTICE'),
        'The same finish installs the missing NOTICE from this release, byte for byte, before the check');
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
    unlink($root . '/NOTICE');
    $manual = bms_finish_cli([$root . '/scripts/run-migrations.php', '--run'], $root);
    clearstatcache();
    bts_check(str_contains($manual['output'], 'Installed NOTICE from this release. It was missing from the site root.')
        && (string)@file_get_contents($root . '/NOTICE') === (string)file_get_contents($package['root'] . '/NOTICE')
        && (glob($root . '/.NOTICE.*') ?: []) === [],
        'run-migrations.php --run installs the missing NOTICE, byte for byte, and leaves no temporary file');
    bts_check($manual['code'] === 0 && str_contains($manual['output'], 'media/.htaccess: installed') && (string)@file_get_contents($root . '/media/.htaccess') === $rules, 'run-migrations.php --run installs media/.htaccess');
    bts_check(str_contains($manual['output'], 'Installed admin/.htaccess and api/v1/media/.htaccess from this release. They were missing from the site.')
        && (string)@file_get_contents($root . '/admin/.htaccess') === (string)file_get_contents($package['root'] . '/admin/.htaccess')
        && (string)@file_get_contents($root . '/api/v1/media/.htaccess') === (string)file_get_contents($package['root'] . '/api/v1/media/.htaccess'),
        'run-migrations.php --run installs the missing admin/.htaccess and api/v1/media/.htaccess, byte for byte');
    bts_check(!file_exists($root . '/CLAUDE.md') && !file_exists($root . '/.gitattributes') && str_contains($manual['output'], 'Removed CLAUDE.md and .gitattributes'), 'run-migrations.php --run removes the root repository files');
    // A copy the owner edited is left as it is and reported; a copy an
    // earlier release shipped is updated. A NOTICE that is there, even one
    // that differs from this release's, is never changed.
    file_put_contents($root . '/NOTICE', "An owner's notice\n");
    file_put_contents($root . '/media/.htaccess', $rules . "# Owner change\n");
    $manual = bms_finish_cli([$root . '/scripts/run-migrations.php', '--run'], $root);
    clearstatcache();
    $saved = glob($root . '/_bonumark_stream/backups/upgrades/*-finish*/media/.htaccess') ?: [];
    bts_check($manual['code'] === 0 && str_contains($manual['output'], 'media/.htaccess: edited') && str_contains($manual['output'], 'WARNING: media/.htaccess was edited on this site, so the upgrade kept it.')
        && (string)file_get_contents($root . '/media/.htaccess') === $rules . "# Owner change\n" && $saved === [],
        'run-migrations.php --run leaves an edited media/.htaccess as it is, and says so');
    bts_check((string)file_get_contents($root . '/NOTICE') === "An owner's notice\n" && !str_contains($manual['output'], 'NOTICE'),
        'run-migrations.php --run leaves a NOTICE that is there as it is, and says nothing of it');
    file_put_contents($root . '/NOTICE', (string)file_get_contents($package['root'] . '/NOTICE'));
    $deployment = bms_finish_cli([$root . '/scripts/deployment-check.php'], $root);
    bts_check($deployment['code'] !== 0 && str_contains($deployment['output'], 'Package-managed file hash mismatch: media/.htaccess. It was edited on this site, so upgrades keep it: compare it with _bonumark_stream/app/server-rules/media.htaccess'),
        'The deployment check names the edited media/.htaccess and where this release\'s copy is');
    file_put_contents($root . '/media/.htaccess', (string)file_get_contents(__DIR__ . '/fixtures/server-rules/media-v0.8.7.htaccess'));
    $deployment = bms_finish_cli([$root . '/scripts/deployment-check.php'], $root);
    bts_check($deployment['code'] !== 0 && str_contains($deployment['output'], 'Package-managed file hash mismatch: media/.htaccess. It is not this release\'s copy and was not edited on this site: run php scripts/run-migrations.php --run to update it'),
        'The deployment check names an earlier release\'s media/.htaccess and the repair');
    $manual = bms_finish_cli([$root . '/scripts/run-migrations.php', '--run'], $root);
    clearstatcache();
    bts_check($manual['code'] === 0 && str_contains($manual['output'], 'media/.htaccess: updated') && str_contains($manual['output'], 'assets/themes/.htaccess: current') && (string)file_get_contents($root . '/media/.htaccess') === $rules,
        'run-migrations.php --run updates an earlier release\'s media/.htaccess to this release\'s copy');
    $check = bms_finish_cli([$root . '/scripts/run-migrations.php', '--check'], $root);
    bts_check($check['code'] === 0 && !str_contains($check['output'], 'media/.htaccess'), 'run-migrations.php --check changes and reports no site files');
    bts_check(bms_finish_media_snapshot($root) === $media, 'run-migrations.php leaves uploaded media byte-identical');

    // The owner-run helper of v0.8.7, run from inside the site, copies the
    // package over the site, assets/themes/.htaccess included, and its own
    // finish step replaces a media/.htaccess that is not this release's
    // copy; it keeps both copies in the upgrade's backup. The deployment
    // check it loads passes that backup to the finish step it runs with
    // this release's code, which puts back each copy the owner had edited.
    file_put_contents($work . '/v087-helper.php', <<<'PHP'
<?php
// The helper of every version since v0.7.2 holds the upgrade's result in
// $result when it loads the deployment check.
$result = ['backup' => $argv[2]];
require $argv[1] . '/scripts/deployment-check.php';
PHP);
    // The backup is named older than every other, so the finish step, which
    // keeps the three newest upgrade backups, removes it and no other.
    $helperBackup = $root . '/_bonumark_stream/backups/upgrades/20000101-000000';
    $seedHelperBackup = static function (string $mediaRules, string $themeRules) use ($helperBackup): void {
        @mkdir($helperBackup . '/media', 0755, true);
        @mkdir($helperBackup . '/assets/themes', 0755, true);
        file_put_contents($helperBackup . '/media/.htaccess', $mediaRules);
        file_put_contents($helperBackup . '/assets/themes/.htaccess', $themeRules);
    };
    $backupsBefore = bms_finish_backup_folders($root);
    $themeRules = (string)file_get_contents($package['root'] . '/assets/themes/.htaccess');
    $seedHelperBackup($rules . "# Owner change\n", $themeRules . "# Owner change\n");
    file_put_contents($root . '/assets/themes/.htaccess', $themeRules);
    $older = bms_finish_cli([$work . '/v087-helper.php', $root, $helperBackup], $root);
    clearstatcache();
    bts_check(str_contains($older['output'], 'media/.htaccess: edited') && str_contains($older['output'], 'assets/themes/.htaccess: edited')
        && (string)file_get_contents($root . '/media/.htaccess') === $rules . "# Owner change\n" && (string)file_get_contents($root . '/assets/themes/.htaccess') === $themeRules . "# Owner change\n",
        "The deployment check an owner-run helper loads gives the finish step the upgrade's backup, which puts back the edited media/.htaccess and assets/themes/.htaccess the helper replaced");
    bts_check($older['code'] !== 0 && str_contains($older['output'], 'WARNING: assets/themes/.htaccess was edited on this site, so the upgrade kept it.')
        && str_contains($older['output'], 'Package-managed file hash mismatch: assets/themes/.htaccess. It was edited on this site, so upgrades keep it'),
        'The owner is told the upgrade kept the edited file, and the deployment check reports it');
    // An earlier release's copies in the backup stay replaced.
    $seedHelperBackup((string)file_get_contents(__DIR__ . '/fixtures/server-rules/media-v0.8.7.htaccess'), (string)file_get_contents(__DIR__ . '/fixtures/server-rules/theme-assets-v0.8.7.htaccess'));
    file_put_contents($root . '/media/.htaccess', $rules);
    file_put_contents($root . '/assets/themes/.htaccess', $themeRules);
    $older = bms_finish_cli([$work . '/v087-helper.php', $root, $helperBackup], $root);
    clearstatcache();
    bts_check($older['code'] === 0 && str_contains($older['output'], 'media/.htaccess: current') && str_contains($older['output'], 'assets/themes/.htaccess: current') && str_contains($older['output'], 'Deployment check passed.')
        && (string)file_get_contents($root . '/media/.htaccess') === $rules && (string)file_get_contents($root . '/assets/themes/.htaccess') === $themeRules,
        "An earlier release's copies in the upgrade's backup are not put back, and the deployment check passes");
    $refused = bms_finish_cli([$root . '/scripts/run-migrations.php', '--finish', '--upgrade-backup=' . $root . '/media'], $root);
    bts_check($refused['code'] !== 0 && str_contains($refused['output'], '--upgrade-backup must name a folder in _bonumark_stream/backups/upgrades/.') && (string)file_get_contents($root . '/media/.htaccess') === $rules,
        'run-migrations.php --finish refuses an --upgrade-backup outside the upgrade backups folder');
    bts_remove_tree($helperBackup);
    bts_check(bms_finish_backup_folders($root) === $backupsBefore, 'Finishing removed only the oldest upgrade backup, the one the helper of this check left');

    // The owner-run helper, run from an extracted package with --site-root.
    unlink($root . '/media/.htaccess');
    bms_finish_seed_repository_files($root);
    $next = bms_finish_package($source, $work, '99.0.1');
    $helper = bms_finish_cli(array_merge([$next['root'] . '/scripts/deploy-update.php', '--site-root=' . $root, '--yes', '--confirm-db-backup'], $isRoot ? ['--allow-root'] : [], [$next['zip']]), $next['root']);
    clearstatcache();
    bts_check($helper['code'] === 0 && trim((string)@file_get_contents($root . '/VERSION')) === '99.0.1' && str_contains($helper['output'], 'Deployment check passed.'), 'The owner-run helper upgrades the site to v99.0.1 and passes its deployment check');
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

    // Upgrades that stop part way, on a second site installed from the
    // release package of the installed version, so it holds exactly the files
    // a package installs, and the runtime folders the installer creates.
    $recovery = bts_site_start([
        'source' => $same['root'],
        'config' => ['site_name' => 'Upgrade Recovery Fixture'],
        'php_ini' => ['display_errors=0', 'opcache.enable=0', 'upload_max_filesize=24M', 'post_max_size=25M', 'memory_limit=256M'],
    ]);
    $recoveryRoot = bts_site($recovery)['root'];
    $recoveryPrefix = bts_site($recovery)['prefix'];
    bts_run($recovery, 'bms_ensure_runtime_directories();');
    $recoveryOwner = bts_sign_in($recovery)['cookies'];
    bts_request($recovery, '/admin/', $recoveryOwner);
    $recoveryInstalled = trim((string)file_get_contents($recoveryRoot . '/_bonumark_stream/VERSION'));
    $recoveryState = static fn(): array => [
        trim((string)file_get_contents($recoveryRoot . '/VERSION')),
        bms_finish_backup_folders($recoveryRoot),
        $pdo->query('SELECT migration FROM `' . $recoveryPrefix . 'migrations` ORDER BY migration')->fetchAll(PDO::FETCH_COLUMN),
        bms_finish_software_snapshot($recoveryRoot),
    ];
    // A release that no longer has CHANGELOG.md or analytics.php.
    $smaller = bms_finish_package($same['root'], $work, '99.1.0', ['CHANGELOG.md', 'analytics.php']);

    // The site has a file where the release has a folder: the upgrade is
    // refused before it changes anything, and names it.
    $ownerReadme = (string)file_get_contents($recoveryRoot . '/README.md') . "\nOwner change\n";
    file_put_contents($recoveryRoot . '/README.md', $ownerReadme);
    bts_remove_tree($recoveryRoot . '/docs/server');
    file_put_contents($recoveryRoot . '/docs/server', "A file where the release has a folder\n");
    $before = bms_finish_tree_snapshot($recoveryRoot);
    $attempt = bms_finish_admin_upgrade($recovery, $recoveryOwner, $smaller['zip'], 'bonumark-stream-v99.1.0.zip');
    bts_check($attempt['run']['status'] === 302 && preg_grep('/^Needs attention: This PHP process cannot safely replace package-managed application files\. First blocked path: docs\/server\./', bms_finish_notices($attempt['page']['body'])) !== [],
        'Where the site has a file in place of one of the release\'s folders, Admin > Upgrade refuses the upgrade and names it');
    $after = array_filter(bms_finish_tree_snapshot($recoveryRoot), static fn(string $relative): bool => preg_match('#^_bonumark_stream/tmp/#', $relative) !== 1, ARRAY_FILTER_USE_KEY);
    bts_check(array_diff_assoc($after, $before) === [] && array_filter(array_diff_key($before, $after), static fn(string $relative): bool => preg_match('#^_bonumark_stream/tmp/#', $relative) !== 1, ARRAY_FILTER_USE_KEY) === [],
        'Nothing on the site has changed, and no backup is left');
    unlink($recoveryRoot . '/docs/server');
    bms_finish_copy($same['root'] . '/docs/server', $recoveryRoot . '/docs/server', static fn(string $relative): bool => true);

    // The attempt puts the package's files in place, removes CHANGELOG.md
    // and analytics.php, which it no longer has, and stops at the last file:
    // its copy of VERSION is taken away while the upgrade waits for requests
    // that began on the old files. It removes the one file it added,
    // SECURITY.md, which the site lacked, and puts back the two it removed
    // and those it replaced, README.md with the owner's change among them.
    unlink($recoveryRoot . '/SECURITY.md');
    foreach (array_keys(bms_finish_software_snapshot($recoveryRoot)) as $relative) {
        touch($recoveryRoot . '/' . $relative, 1700000000);
    }
    $before = bms_finish_software_snapshot($recoveryRoot, true);
    $backupsBefore = bms_finish_backup_folders($recoveryRoot);
    $upgradePage = bts_request($recovery, '/admin/upgrade.php', $recoveryOwner);
    $precheck = bts_request($recovery, '/admin/upgrade.php', $recoveryOwner, ['csrf_token' => bts_token($upgradePage['body'])], ['files' => ['upgrade_zip' => ['bonumark-stream-v99.1.0.zip', 'application/zip', (string)file_get_contents($smaller['zip'])]]]);
    $running = bts_send($recovery, '/admin/upgrade.php', $recoveryOwner, ['csrf_token' => bts_token($precheck['body']), 'confirm_upgrade' => '1']);
    $taken = false;
    for ($until = microtime(true) + 30; !$taken && microtime(true) < $until; usleep(1000)) {
        if (str_contains((string)@file_get_contents($recoveryRoot . '/_bonumark_stream/data/upgrade-recovery.json'), '"placing"')) {
            foreach (glob($recoveryRoot . '/.bms-upgrade-*-VERSION') ?: [] as $staged) {
                $taken = unlink($staged);
            }
        }
    }
    $run = bts_answer($running);
    $page = bts_request($recovery, '/admin/upgrade.php', $recoveryOwner);
    clearstatcache();
    $after = bms_finish_software_snapshot($recoveryRoot, true);
    $restored = -1;
    foreach (bms_finish_notices($page['body']) as $notice) {
        if (preg_match('/^Needs attention: Upgrade failed before database migration began\. Bonumark Stream restored only the software changed during this attempt: (\d+) previous file\(s\), 1 newly copied file\(s\) removed, and 2 obsolete file\(s\) restored\. The reason: Could not replace VERSION\.$/', $notice, $match) === 1) {
            $restored = (int)$match[1];
        }
    }
    $attemptBackup = array_values(array_diff(bms_finish_backup_folders($recoveryRoot), $backupsBefore));
    $kept = $recoveryRoot . '/_bonumark_stream/backups/upgrades/' . ($attemptBackup[0] ?? 'none') . '/_removed-software/';
    $bytes = static fn(array $snapshot): array => array_map(static fn(string $value): string => substr($value, 0, 64), $snapshot);
    $rewritten = array_keys(array_diff_assoc($after, $before));
    bts_check($taken && $run['status'] === 302 && $restored > 0, 'An upgrade that stops while it puts the package in place tells the owner why, and that it restored only the files this attempt changed: ' . $restored . ' previous file(s), the one it added, and the two it removed');
    bts_check($bytes($after) === $bytes($before) && trim((string)file_get_contents($recoveryRoot . '/VERSION')) === $recoveryInstalled && (string)file_get_contents($recoveryRoot . '/README.md') === $ownerReadme && !file_exists($recoveryRoot . '/SECURITY.md') && is_file($recoveryRoot . '/CHANGELOG.md') && is_file($recoveryRoot . '/analytics.php'),
        "Every software file has its bytes back, VERSION v{$recoveryInstalled} and the owner's README.md included, SECURITY.md is still absent, and CHANGELOG.md and analytics.php are back");
    bts_check(count($rewritten) === $restored + 2 && !in_array('sw.js', $rewritten, true) && !in_array('scripts/deploy-update.php', $rewritten, true),
        'Only the ' . $restored . ' files the attempt replaced and the two it removed were written; a file the package holds unchanged, such as scripts/deploy-update.php, was not written at all');
    bts_check(count($attemptBackup) === 1 && is_file($kept . 'CHANGELOG.md') && is_file($kept . 'analytics.php'), "The attempt's backup keeps the two removed files under _removed-software/");
    bts_check(!file_exists($recoveryRoot . '/_bonumark_stream/data/upgrade-recovery.json') && glob($recoveryRoot . '/{,*/,_bonumark_stream/,_bonumark_stream/*/}.bms-upgrade-*', GLOB_BRACE) === [] && glob($recoveryRoot . '/_bonumark_stream/tmp/upgrades/[0-9]*') === [],
        'No recovery is recorded, and neither a waiting copy nor the unpacked package is left');
    copy($same['root'] . '/SECURITY.md', $recoveryRoot . '/SECURITY.md');

    // The owner-run helper with a release that has an SQL migration, which
    // stops while a flag file exists, and a PHP step.
    $probe = bms_finish_package($same['root'], $work, '99.1.1', [], [
        '_bonumark_stream/migrations/9998_upgrade_finish_probe.php' => "<?php\n// Stops while _bonumark_stream/data/upgrade-finish-probe-fail exists.\nif (is_file(dirname(__DIR__) . '/data/upgrade-finish-probe-fail')) {\n    throw new RuntimeException('The upgrade finish probe migration stopped.');\n}\nreturn ['DO 0'];\n",
        '_bonumark_stream/migrations/php/9999_upgrade_finish_step.php' => "<?php\nreturn static function (PDO \$pdo, string \$prefix): void {\n};\n",
    ]);
    $ownerHelper = $recoveryRoot . '/scripts/deploy-update.php';
    $allowRoot = $isRoot ? ['--allow-root'] : [];
    $state = $recoveryState();
    $plan = bms_finish_cli(array_merge([$ownerHelper, '--check'], $allowRoot, [$probe['zip']]), $recoveryRoot);
    $lines = explode("\n", $plan['output']);
    bts_check($plan['code'] === 0 && in_array('Current version: v' . $recoveryInstalled, $lines, true) && in_array('Target version:  v99.1.1', $lines, true) && in_array('Pending migrations: 2', $lines, true) && in_array('Privilege escalation: NONE', $lines, true) && in_array('Precheck passed. No files were changed.', $lines, true),
        'The owner-run helper with --check shows its plan, both versions, two pending migrations and no privilege escalation, and changes nothing');
    $asRoot = array_merge(getenv(), ['USER' => 'root']);
    $rootRefusal = 'Refusing to run as root by default. Run the upgrade as the application owner. If root execution is intentional, rerun with --allow-root.';
    $refused = bms_finish_cli(['-d', 'disable_functions=posix_geteuid', $ownerHelper, '--check', $probe['zip']], $recoveryRoot, $asRoot);
    $allowed = bms_finish_cli(['-d', 'disable_functions=posix_geteuid', $ownerHelper, '--check', '--allow-root', $probe['zip']], $recoveryRoot, $asRoot);
    bts_check($refused['code'] === 1 && trim($refused['output']) === $rootRefusal, 'Run as root, the owner-run helper stops before its precheck and names --allow-root');
    bts_check($allowed['code'] === 0 && str_contains($allowed['output'], "CLI identity: root\n") && str_contains($allowed['output'], 'Precheck passed.'), 'With --allow-root it goes on as root');
    if ($isRoot) {
        $refused = bms_finish_cli([$ownerHelper, '--check', $probe['zip']], $recoveryRoot);
        bts_check($refused['code'] === 1 && trim($refused['output']) === $rootRefusal, 'Run by the root user, the owner-run helper stops without --allow-root');
    } else {
        bts_skip('Run by the root user, the owner-run helper stops without --allow-root', 'the test does not run as root here; the check above makes the helper see a root user instead');
    }
    $unattended = bms_finish_cli(array_merge([$ownerHelper], $allowRoot, [$probe['zip']]), $recoveryRoot);
    bts_check($unattended['code'] === 1 && str_contains($unattended['output'], "Privilege escalation: NONE\n") && str_ends_with(trim($unattended['output']), 'Non-interactive execution requires --yes after you review the plan.'),
        'Where no one can answer, the owner-run helper shows its plan and stops without --yes');
    $upgradePrompt = 'Type UPGRADE to replace package-managed software (capitalization does not matter): ';
    $declined = bms_finish_tty(array_merge([$ownerHelper], $allowRoot, [$probe['zip']]), $recoveryRoot, [[$upgradePrompt, 'nope']]);
    if ($declined === null) {
        bts_skip('The owner-run helper asks for UPGRADE on a terminal', 'PHP cannot give a new process a terminal here.');
    } else {
        $lowercase = bms_finish_tty(array_merge([$ownerHelper], $allowRoot, [$probe['zip']]), $recoveryRoot, [[$upgradePrompt, 'upgrade'], ['Type BACKUP CONFIRMED to continue: ', 'no']]);
        bts_check($declined['code'] === 1 && str_contains($declined['output'], $upgradePrompt) && str_contains($declined['output'], "Upgrade cancelled.\n") && !str_contains($declined['output'], 'BACKUP CONFIRMED'),
            'On a terminal, the owner-run helper asks the owner to type UPGRADE, and stops on another answer');
        bts_check($lowercase['code'] === 1 && str_contains($lowercase['output'], 'This release has pending database migrations. Confirm that a current external database backup exists.') && str_contains($lowercase['output'], 'Upgrade cancelled before software replacement.'),
            'It takes upgrade in lower case, then asks the owner to confirm a database backup, and stops before any software is replaced without it');
    }
    $noBackup = bms_finish_cli(array_merge([$ownerHelper, '--yes'], $allowRoot, [$probe['zip']]), $recoveryRoot);
    bts_check($noBackup['code'] === 1 && str_ends_with(trim($noBackup['output']), 'This release has pending database migrations. Back up the database and rerun with --confirm-db-backup.'),
        'With --yes and pending migrations, the owner-run helper stops until --confirm-db-backup says the database is backed up');
    bts_check($recoveryState() === $state, 'None of these runs changed the version, the upgrade backups, the migration records or the software');

    // The migration stops: the upgrade keeps the new software and records
    // that recovery is required, with the package that started it.
    touch($recoveryRoot . '/_bonumark_stream/data/upgrade-finish-probe-fail');
    $attempt = bms_finish_admin_upgrade($recovery, $recoveryOwner, $probe['zip'], 'bonumark-stream-v99.1.1.zip');
    $probeSha = (string)hash_file('sha256', $probe['zip']);
    $marker = json_decode((string)@file_get_contents($recoveryRoot . '/_bonumark_stream/data/upgrade-recovery.json'), true);
    $history = $pdo->query('SELECT from_version, to_version, status, notes FROM `' . $recoveryPrefix . 'upgrade_history` ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: [];
    bts_check(in_array('Needs attention: A previous upgrade stopped after the database migration phase began. Bonumark kept the newer software files so they remain compatible with the database. Upload and retry the same v99.1.1 package to resume safely. If it stops there again, the reason is in the server\'s PHP error log. The usual one is that the database user in _bonumark_stream/config.php lacks a right: it needs CREATE, ALTER, INDEX and DROP on the site\'s database.', bms_finish_notices($attempt['page']['body']), true),
        'Admin > Upgrade tells the owner the database migration phase stopped, the newer software was kept, to retry the same v99.1.1 package, and what usually stops one');
    bts_check(str_contains($attempt['page']['body'], '<h2>Database migration recovery must be resumed.</h2>') && str_contains($attempt['page']['body'], 'Recorded target: <strong>v99.1.1</strong>') && str_contains($attempt['page']['body'], 'Recorded package SHA-256: <code class="operations-technical-value">' . $probeSha . '</code>'),
        'Admin > Upgrade shows the recovery, its target version, and the SHA-256 of the package that started it');
    bts_check(trim((string)file_get_contents($recoveryRoot . '/VERSION')) === '99.1.1' && is_file($recoveryRoot . '/_bonumark_stream/migrations/9998_upgrade_finish_probe.php'), 'The new software stays in place');
    bts_check(is_array($marker) && ($marker['status'] ?? '') === 'recovery_required' && ($marker['from_version'] ?? '') === $recoveryInstalled && ($marker['to_version'] ?? '') === '99.1.1' && ($marker['package_sha256'] ?? '') === $probeSha && is_dir((string)($marker['backup_path'] ?? '')),
        'The recovery record names both versions, the backup, and the package SHA-256');
    bts_check($history === ['from_version' => $recoveryInstalled, 'to_version' => '99.1.1', 'status' => 'recovery_required', 'notes' => 'Database migration phase began. New software files were retained because MySQL/MariaDB DDL may already be committed. Retry this exact release package to resume safely. Backup: ' . basename((string)($marker['backup_path'] ?? ''))],
        "Upgrade history records that recovery is required from v{$recoveryInstalled} to v99.1.1, with the backup");
    $deployment = bms_finish_cli([$recoveryRoot . '/scripts/deployment-check.php'], $recoveryRoot);
    bts_check($deployment['code'] === 1 && str_contains($deployment['output'], 'FAIL: Database migration recovery is still required for v99.1.1. Use scripts/run-migrations.php with the same installed target release.'), 'The deployment check fails while the recovery is required');

    // The same release in a ZIP with other bytes is not the package that
    // started the upgrade: the helper refuses it until the owner accepts it.
    $rebuilt = $work . '/bonumark-stream-v99.1.1-rebuilt.zip';
    bms_finish_zip($probe['root'], '99.1.1', $rebuilt, 'Rebuilt');
    $rebuiltSha = (string)hash_file('sha256', $rebuilt);
    $state = $recoveryState();
    $markerBytes = (string)file_get_contents($recoveryRoot . '/_bonumark_stream/data/upgrade-recovery.json');
    $other = bms_finish_cli(array_merge([$ownerHelper, '--yes', '--confirm-db-backup'], $allowRoot, [$rebuilt]), $recoveryRoot);
    bts_check($rebuiltSha !== $probeSha && $other['code'] === 1 && str_contains($other['output'], "This package has the recovery target version, but it is not the package that started the interrupted upgrade.\nRecorded package SHA-256: {$probeSha}\nThis package SHA-256:     {$rebuiltSha}\n")
        && str_ends_with(trim($other['output']), 'Retry with the package that started the interrupted upgrade, or rerun with --accept-different-recovery-package to resume with this one.'),
        'The owner-run helper refuses another package of the recovery version, shows both SHA-256 values, and names --accept-different-recovery-package');
    bts_check($recoveryState() === $state && (string)file_get_contents($recoveryRoot . '/_bonumark_stream/data/upgrade-recovery.json') === $markerBytes, 'The refusal changes nothing');
    unlink($recoveryRoot . '/_bonumark_stream/data/upgrade-finish-probe-fail');
    $resumed = bms_finish_cli(array_merge([$ownerHelper, '--yes', '--confirm-db-backup', '--accept-different-recovery-package'], $allowRoot, [$rebuilt]), $recoveryRoot);
    $history = $pdo->query('SELECT from_version, to_version, status, notes FROM `' . $recoveryPrefix . 'upgrade_history` ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: [];
    $ledger = $pdo->query('SELECT migration FROM `' . $recoveryPrefix . "migrations` WHERE migration IN ('9998_upgrade_finish_probe', '9999_upgrade_finish_step') ORDER BY migration")->fetchAll(PDO::FETCH_COLUMN);
    bts_check($resumed['code'] === 0 && str_contains($resumed['output'], "Bonumark Stream upgrade completed.\nVersion: v{$recoveryInstalled} -> v99.1.1\n") && str_contains($resumed['output'], "\nDatabase migrations: 1\n")
        && str_contains($resumed['output'], "PHP steps completed: 1\n  - 9999_upgrade_finish_step\n") && str_contains($resumed['output'], "\nDeployment check passed.\n"),
        "Accepted, the owner-run helper resumes the upgrade from v{$recoveryInstalled}: the upgrade runs the SQL migration, the new release's code then runs the PHP step, and the deployment check passes");
    bts_check(($history['status'] ?? '') === 'complete' && ($history['from_version'] ?? '') === $recoveryInstalled && ($history['to_version'] ?? '') === '99.1.1' && str_starts_with((string)($history['notes'] ?? ''), 'Migrations: 9998_upgrade_finish_probe;')
        && str_ends_with((string)($history['notes'] ?? ''), '; recovery resumed with a different package than the one recorded, acknowledged by the owner (SHA-256 ' . $rebuiltSha . ')'),
        'Upgrade history records the resumed upgrade, the different package, and its SHA-256');
    bts_check(!file_exists($recoveryRoot . '/_bonumark_stream/data/upgrade-recovery.json') && $ledger === ['9998_upgrade_finish_probe', '9999_upgrade_finish_step'], 'The recovery record is cleared, and both migrations are recorded');
    bts_site_stop($recovery);

    // Admin > Upgrade on PHP's opcode cache, told not to check file times:
    // it keeps running what it compiled until it is told the files changed.
    // The upgrader tells it, so the request after an upgrade runs the files
    // the upgrade installed. Where the host keeps sites from telling it, the
    // old code runs on, and Upgrade says for how long, or to restart PHP
    // (Work 93).
    foreach ([
        '' => [],
        ' that no site may clear' => ['opcache.restrict_api=/nowhere'],
        ' that looks at the files every ten minutes, and that no site may clear' => ['opcache.validate_timestamps=1', 'opcache.revalidate_freq=600', 'opcache.restrict_api=/nowhere'],
    ] as $kind => $settings) {
        $allowed = $settings === [];
        $says = count($settings) === 1 ? 'PHP on this server still runs the code from before, because it keeps it in memory and lets no site tell it to read the files again. Restart PHP now,' : 'PHP on this server can run the code from before for up to 10 minutes, because it keeps it in memory, looks for changed files only that often, and lets no site tell it to look now.';
        $cached = bts_site_start([
            'config' => ['site_name' => 'Upgrade Opcode Cache Fixture'],
            'php_ini' => array_merge(['opcache.enable=1', 'opcache.validate_timestamps=0', 'opcache.file_update_protection=0', 'upload_max_filesize=24M', 'post_max_size=25M', 'memory_limit=256M'], $settings),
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
            'With an opcode cache' . $kind . ' on, the home page keeps running code compiled from a file since replaced on disk');
        $cachedOwner = bts_sign_in($cached)['cookies'];
        $upgradePage = bts_request($cached, '/admin/upgrade.php', $cachedOwner);
        $precheck = bts_request($cached, '/admin/upgrade.php', $cachedOwner, ['csrf_token' => bts_token($upgradePage['body'])], ['files' => ['upgrade_zip' => ['bonumark-stream-v99.0.0.zip', 'application/zip', (string)file_get_contents($package['zip'])]]]);
        $run = bts_request($cached, '/admin/upgrade.php', $cachedOwner, ['csrf_token' => bts_token($precheck['body']), 'confirm_upgrade' => '1']);
        $finish = bts_request($cached, '/admin/upgrade.php?post_upgrade=1', $cachedOwner);
        $after = bts_request($cached, '/', $visitor);
        clearstatcache();
        bts_check($run['status'] === 302 && str_contains($run['location'], 'post_upgrade=1') && $finish['status'] === 302 && trim((string)file_get_contents($cachedRoot . '/VERSION')) === '99.0.0',
            'Admin > Upgrade completes on an opcode cache' . $kind);
        bts_check($after['status'] === 200 && str_contains($after['body'], '</html>') && str_contains($after['body'], '<!-- bms-compiled-before-upgrade -->') === !$allowed,
            $allowed ? 'The home page after the upgrade runs the files the upgrade installed, not code compiled before it' : 'The home page after it still runs the code compiled before it');
        $said = implode(' ', bms_finish_notices(bts_request($cached, '/admin/index.php', $cachedOwner)['body']));
        bts_check(str_contains($said, 'Upgrade complete.') && str_contains($said, 'Dynamic public routes now use the upgraded code.') === $allowed && str_contains($said, $says) === !$allowed && substr_count($said, 'estart PHP') === ($allowed ? 0 : 1),
            $allowed ? 'Upgrade says that the new code runs' : 'Upgrade says so, and what ends it (' . $said . ')');
        if (!$allowed) {
            bts_site_restart($cached);
            $restarted = bts_request($cached, '/', $visitor);
            bts_check($restarted['status'] === 200 && str_contains($restarted['body'], '</html>') && !str_contains($restarted['body'], '<!-- bms-compiled-before-upgrade -->'), 'Restarted, PHP runs the files the upgrade installed');
        }
        bts_site_stop($cached);
    }
} catch (Throwable $e) {
    bts_check(false, 'Unexpected ' . get_class($e) . ': ' . $e->getMessage());
    if (isset($root) && is_file($root . '/http.log')) {
        fwrite(STDOUT, substr((string)file_get_contents($root . '/http.log'), -3000) . "\n");
    }
}

bts_finish('Upgrade finish runtime test');
