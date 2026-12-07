<?php
/**
 * Upgrade finish HTTP regression test against a disposable install.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_finish_ci_* tables are created and
 * removed. The site, the release packages, sessions, and the loopback HTTP
 * server are temporary.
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
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}
require_once __DIR__ . '/fixtures/export-ignore.php';
if ((string)getenv('BMS_DB_DANGER_RESET') !== '1') {
    fwrite(STDERR, "Refusing to run without BMS_DB_DANGER_RESET=1.\n");
    exit(1);
}
foreach (['BMS_DB_HOST', 'BMS_DB_NAME', 'BMS_DB_USER'] as $required) {
    if ((string)getenv($required) === '') {
        fwrite(STDERR, $required . " is required.\n");
        exit(1);
    }
}

$source = dirname(__DIR__);
$work = sys_get_temp_dir() . '/bms-finish-runtime-' . bin2hex(random_bytes(6));
$site = $work . '/site';
$prefix = 'bms_finish_ci_' . bin2hex(random_bytes(5)) . '_';
$process = null;
$pdo = null;
$checks = 0;
$failures = [];
$isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;

function bms_finish_expect(bool $condition, string $label): void
{
    global $checks, $failures;
    $checks++;
    if ($condition) {
        fwrite(STDOUT, 'PASS ' . $label . "\n");
        return;
    }
    $failures[] = $label;
    fwrite(STDOUT, 'FAIL ' . $label . "\n");
}

/**
 * @param array<string,string> $cookies
 * @param array<string,mixed>|null $form
 * @param array{field:string,name:string,bytes:string}|null $upload
 */
function bms_finish_request(string $base, string $path, array &$cookies, ?array $form = null, ?array $upload = null): array
{
    $headers = ['User-Agent: Bonumark Upgrade Finish Regression', 'Connection: close'];
    if ($cookies !== []) {
        $headers[] = 'Cookie: ' . implode('; ', array_map(static fn(string $key, string $value): string => $key . '=' . $value, array_keys($cookies), $cookies));
    }
    $options = ['method' => $form === null ? 'GET' : 'POST', 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 120];
    if ($form !== null) {
        if ($upload !== null) {
            $boundary = 'bms-finish-' . bin2hex(random_bytes(8));
            $headers[] = 'Content-Type: multipart/form-data; boundary=' . $boundary;
            $body = '';
            foreach ($form as $key => $value) {
                $body .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"" . $key . "\"\r\n\r\n" . $value . "\r\n";
            }
            $body .= '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"" . $upload['field'] . '"; filename="' . $upload['name'] . "\"\r\nContent-Type: application/zip\r\n\r\n" . $upload['bytes'] . "\r\n--" . $boundary . "--\r\n";
            $options['content'] = $body;
        } else {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
            $options['content'] = http_build_query($form);
        }
    }
    $options['header'] = implode("\r\n", $headers);
    // Headers come from the stream; PHP 8.5 deprecates the variable file_get_contents() fills.
    $stream = @fopen($base . $path, 'rb', false, stream_context_create(['http' => $options]));
    $body = $stream === false ? false : stream_get_contents($stream);
    $responseHeaders = $stream === false ? [] : (array)(stream_get_meta_data($stream)['wrapper_data'] ?? []);
    if ($stream !== false) {
        fclose($stream);
    }
    if ($body === false || !isset($responseHeaders[0])) {
        throw new RuntimeException('HTTP request failed: ' . $path);
    }
    preg_match('/\s(\d{3})\s/', $responseHeaders[0], $status);
    $location = '';
    foreach ($responseHeaders as $header) {
        if (preg_match('/^Set-Cookie:\s*([^=;]+)=([^;]*)/i', $header, $match)) {
            $cookies[$match[1]] = $match[2];
        }
        if (stripos($header, 'Location:') === 0) {
            $location = trim(substr($header, 9));
        }
    }
    return ['status' => (int)($status[1] ?? 0), 'body' => $body, 'location' => $location];
}

function bms_finish_token(string $html): string
{
    if (!preg_match('/name="csrf_token"\s+value="([^"]+)"/', $html, $match)) {
        throw new RuntimeException('Missing CSRF token in rendered form.');
    }
    return html_entity_decode($match[1], ENT_QUOTES, 'UTF-8');
}

function bms_finish_remove_tree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        if (!$file->isLink() && $file->isDir()) {
            @chmod($file->getPathname(), 0700);
            @rmdir($file->getPathname());
        } else {
            @unlink($file->getPathname());
        }
    }
    @rmdir($path);
}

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
    $process = proc_open(array_merge([PHP_BINARY, '-d', 'opcache.enable_cli=0'], $arguments), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not run ' . implode(' ', $arguments));
    }
    fclose($pipes[0]);
    $output = (string)stream_get_contents($pipes[1]) . (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return ['code' => proc_close($process), 'output' => $output];
}

try {
    mkdir($work, 0700);
    mkdir($work . '/sessions', 0700);
    bms_finish_copy($source, $site, static fn(string $relative): bool => $relative !== '.git' && !str_starts_with($relative, '.git/') && !bms_finish_runtime_path($relative));
    foreach (['_bonumark_stream/data', '_bonumark_stream/tmp', '_bonumark_stream/backups/upgrades', 'media'] as $directory) {
        @mkdir($site . '/' . $directory, 0755, true);
    }

    $listener = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
    if ($listener === false) {
        throw new RuntimeException('Cannot reserve a loopback port: ' . $errorMessage);
    }
    $address = (string)stream_socket_get_name($listener, false);
    fclose($listener);
    $base = 'http://' . $address;
    $config = [
        'site_name' => 'Upgrade Finish Fixture', 'site_tagline' => 'Disposable', 'site_admin_email' => 'owner@example.test',
        'timezone' => 'UTC', 'base_url' => $base, 'base_path' => '', 'security_salt' => bin2hex(random_bytes(24)),
        'scheduled_tasks_public_traffic_enabled' => '0', 'scheduled_tasks_heartbeat_enabled' => '0',
        'activitypub_enabled' => '0', 'pwa_enabled' => '0', 'mail_transport' => 'disabled',
        'database' => ['host' => (string)getenv('BMS_DB_HOST'), 'name' => (string)getenv('BMS_DB_NAME'),
            'user' => (string)getenv('BMS_DB_USER'), 'password' => (string)getenv('BMS_DB_PASS'), 'charset' => 'utf8mb4', 'prefix' => $prefix],
    ];
    file_put_contents($site . '/_bonumark_stream/config.php', "<?php\nreturn " . var_export($config, true) . ";\n");
    file_put_contents($site . '/_bonumark_stream/installed.lock', "Installed: disposable\n");
    require $site . '/_bonumark_stream/app/database.php';
    $pdo = bms_db();
    bms_database_require_supported($pdo);
    bms_install_schema($pdo, $prefix);
    $insertSetting = $pdo->prepare("INSERT INTO `{$prefix}settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
    foreach ($config as $key => $value) {
        if (is_string($value)) {
            $insertSetting->execute([$key, $value]);
        }
    }
    $pdo->prepare("INSERT INTO `{$prefix}users` (username,display_name,email,email_verified_at,password_hash,role,status,created_at,updated_at) VALUES (?,?,?,UTC_TIMESTAMP(),?,?,'active',UTC_TIMESTAMP(),UTC_TIMESTAMP())")
        ->execute(['owner', 'Owner', 'owner@example.test', password_hash('disposable-password', PASSWORD_DEFAULT), 'admin']);

    // The state an earlier release leaves: no media/.htaccess, uploaded
    // media, and repository files in the site root.
    @unlink($site . '/media/.htaccess');
    bms_finish_seed_media($site);
    bms_finish_seed_repository_files($site);
    file_put_contents($site . '/CLAUDE.md.bak', "# Owner file next to it\n");
    file_put_contents($site . '/_bonumark_stream/data/CLAUDE.md', "# Runtime data\n");
    // Packages of v0.8.5 and earlier also shipped .github/, which stays. This
    // test may run from an extracted package, which has none of its own.
    @mkdir($site . '/.github/workflows', 0755, true);
    file_put_contents($site . '/.github/workflows/compatibility.yml', "name: Compatibility\n");
    $media = bms_finish_media_snapshot($site);
    $package = bms_finish_package($source, $work, '99.0.0');
    $rules = (string)file_get_contents($package['root'] . '/media/.htaccess');
    bms_finish_expect($rules !== '' && filesize($package['zip']) < 20 * 1024 * 1024, 'The release package carries media/.htaccess and fits the Admin upload limit');
    require_once $site . '/_bonumark_stream/app/upgrader.php';
    $copied = bms_upgrade_software_items($package['root']);
    bms_finish_expect($copied !== [] && !array_filter($copied, static fn(string $item): bool => $item === 'media' || str_starts_with($item, 'media/')), "The site's upgrader copies nothing into media/, like the upgraders of v0.8.5 and earlier");

    // OPcache off, so each request compiles the files on disk.
    $process = proc_open([PHP_BINARY, '-d', 'opcache.enable=0', '-d', 'upload_max_filesize=24M', '-d', 'post_max_size=25M', '-d', 'memory_limit=256M', '-d', 'session.save_path=' . $work . '/sessions', '-S', $address, '-t', $site], [0 => ['pipe', 'r'], 1 => ['file', $work . '/http.log', 'a'], 2 => ['file', $work . '/http.log', 'a']], $pipes, $site, ['PHP_CLI_SERVER_WORKERS' => '4'] + getenv());
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start the isolated PHP HTTP server.');
    }
    fclose($pipes[0]);
    for ($attempt = 0, $ready = false; $attempt < 50 && !$ready; $attempt++) {
        $socket = @stream_socket_client('tcp://' . $address, $errorCode, $errorMessage, 0.1);
        $ready = $socket !== false;
        $ready ? fclose($socket) : usleep(100000);
    }
    if (!$ready) {
        throw new RuntimeException('Isolated loopback server did not start.');
    }
    fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

    $owner = [];
    $login = bms_finish_request($base, '/admin/login.php', $owner);
    $login = bms_finish_request($base, '/admin/login.php', $owner, ['csrf_token' => bms_finish_token($login['body']), 'username' => 'owner', 'password' => 'disposable-password']);
    if ($login['status'] !== 302) {
        throw new RuntimeException('Owner fixture could not sign in.');
    }

    // Backups of four earlier upgrades, older than any this test makes.
    foreach (['20010101-000000', '20010201-000000', '20010301-000000', '20010401-000000'] as $name) {
        @mkdir($site . '/_bonumark_stream/backups/upgrades/' . $name, 0755, true);
        file_put_contents($site . '/_bonumark_stream/backups/upgrades/' . $name . '/UPGRADE.txt', "Bonumark Stream upgrade\n");
    }

    // Admin > Upgrade: upload, precheck, and run.
    $upgradePage = bms_finish_request($base, '/admin/upgrade.php', $owner);
    $precheck = bms_finish_request($base, '/admin/upgrade.php', $owner, ['csrf_token' => bms_finish_token($upgradePage['body'])], ['field' => 'upgrade_zip', 'name' => 'bonumark-stream-v99.0.0.zip', 'bytes' => (string)file_get_contents($package['zip'])]);
    bms_finish_expect($precheck['status'] === 200 && str_contains($precheck['body'], 'v99.0.0') && str_contains($precheck['body'], 'name="confirm_upgrade"'), 'Admin > Upgrade accepts the package');
    // Opening an Admin page installs a missing media/.htaccess, so the
    // upgrade page did; the upgrade starts from a site without one again.
    @unlink($site . '/media/.htaccess');
    $run = bms_finish_request($base, '/admin/upgrade.php', $owner, ['csrf_token' => bms_finish_token($precheck['body']), 'confirm_upgrade' => '1']);
    bms_finish_expect($run['status'] === 302 && str_contains($run['location'], 'post_upgrade=1'), 'The upgrade redirects to the upgraded code');
    clearstatcache();
    bms_finish_expect(!file_exists($site . '/media/.htaccess') && is_file($site . '/CLAUDE.md'), 'Before the redirect, the file copy has installed no media/.htaccess and left CLAUDE.md');
    bms_finish_expect(trim((string)file_get_contents($site . '/VERSION')) === '99.0.0' && hash_file('sha256', $site . '/_bonumark_stream/app/upgrader.php') === hash_file('sha256', $package['root'] . '/_bonumark_stream/app/upgrader.php'), 'The package replaced the site software, the upgrader included');

    $finish = bms_finish_request($base, '/admin/upgrade.php?post_upgrade=1', $owner);
    bms_finish_expect($finish['status'] === 302, 'The post-upgrade request completes');
    clearstatcache();
    bms_finish_expect(is_file($site . '/media/.htaccess') && (string)file_get_contents($site . '/media/.htaccess') === $rules, 'Admin > Upgrade installs media/.htaccess from the release, byte for byte');
    bms_finish_expect(bms_finish_media_snapshot($site) === $media, 'Every uploaded media file is byte-identical, keeps its time, and no other file appears in media/');
    bms_finish_expect(!file_exists($site . '/CLAUDE.md') && !file_exists($site . '/.gitattributes'), 'Admin > Upgrade removes the root CLAUDE.md and .gitattributes');
    bms_finish_expect(is_file($site . '/CLAUDE.md.bak') && is_file($site . '/_bonumark_stream/data/CLAUDE.md') && is_file($site . '/media/CLAUDE.md') && is_file($site . '/.github/workflows/compatibility.yml'), 'Files with similar names elsewhere stay');
    $removedCopies = glob($site . '/_bonumark_stream/backups/upgrades/*/_removed-software/CLAUDE.md') ?: [];
    bms_finish_expect(count($removedCopies) === 1 && (string)file_get_contents($removedCopies[0]) === "# Contributor notes from an earlier package\n", 'The removed CLAUDE.md is kept in the upgrade backup');
    $dashboard = bms_finish_request($base, '/admin/', $owner);
    bms_finish_expect(str_contains($dashboard['body'], 'Installed media/.htaccess from this release.') && str_contains($dashboard['body'], 'Removed CLAUDE.md and .gitattributes from the site root.'), 'The owner is told what the upgrade installed and removed');
    $backups = bms_finish_backup_folders($site);
    bms_finish_expect(count($backups) === 3 && array_slice($backups, 0, 2) === ['20010301-000000', '20010401-000000'] && is_file($site . '/_bonumark_stream/backups/upgrades/' . $backups[2] . '/UPGRADE.txt'), 'Admin > Upgrade keeps the three newest upgrade backups, its own included');
    bms_finish_expect(str_contains($dashboard['body'], 'Removed 2 older upgrade backups from _bonumark_stream/backups/upgrades/: 20010101-000000, 20010201-000000.'), 'The owner is told which older upgrade backups were removed');
    $systemCheck = bms_finish_request($base, '/admin/system-check.php', $owner);
    bms_finish_expect(str_contains($systemCheck['body'], 'Media folder rules') && str_contains($systemCheck['body'], 'media/.htaccess matches this release.'), 'System Check reports media/.htaccess as current');
    $deployment = bms_finish_cli([$site . '/scripts/deployment-check.php'], $site);
    bms_finish_expect($deployment['code'] === 0 && str_contains($deployment['output'], 'Deployment check passed.'), 'The deployment check passes after the upgrade');

    // A missing media/.htaccess fails the deployment check, which names the repair.
    unlink($site . '/media/.htaccess');
    $deployment = bms_finish_cli([$site . '/scripts/deployment-check.php'], $site);
    bms_finish_expect($deployment['code'] !== 0 && str_contains($deployment['output'], 'Package-managed file is missing: media/.htaccess. Run php scripts/run-migrations.php --run'), 'The deployment check names the repair for a missing media/.htaccess');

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
    $older = bms_finish_cli([$work . '/older-helper.php', $site], $site);
    clearstatcache();
    bms_finish_expect($older['code'] === 0 && str_contains($older['output'], "Finishing the upgrade with this release's code:") && str_contains($older['output'], 'media/.htaccess: installed')
        && str_contains($older['output'], 'Deployment check passed.') && (string)@file_get_contents($site . '/media/.htaccess') === $rules,
        'The deployment check an older owner-run helper loads finishes the upgrade in new processes, which install media/.htaccess, and passes');
    // Where PHP cannot start a process, the check runs in the helper's
    // process, with its older list, and must still report the missing file.
    unlink($site . '/media/.htaccess');
    $older = bms_finish_cli(['-d', 'disable_functions=proc_open', $work . '/older-helper.php', $site], $site);
    clearstatcache();
    bms_finish_expect($older['code'] !== 0 && $older['code'] !== 3 && str_contains($older['output'], 'PHP could not start a new process. Open Admin to finish the upgrade, or run php scripts/run-migrations.php --finish.')
        && str_contains($older['output'], 'Package-managed file is missing: media/.htaccess. Run php scripts/run-migrations.php --run') && !file_exists($site . '/media/.htaccess'),
        'Where PHP cannot start a process, the check runs in the older helper\'s process and still reports a missing media/.htaccess');

    // scripts/run-migrations.php --run finishes the files with no pending
    // migration, and installs any other .htaccess file of the release that
    // is missing.
    bms_finish_seed_repository_files($site);
    unlink($site . '/admin/.htaccess');
    unlink($site . '/api/v1/media/.htaccess');
    $manual = bms_finish_cli([$site . '/scripts/run-migrations.php', '--run'], $site);
    clearstatcache();
    bms_finish_expect($manual['code'] === 0 && str_contains($manual['output'], 'media/.htaccess: installed') && (string)@file_get_contents($site . '/media/.htaccess') === $rules, 'run-migrations.php --run installs media/.htaccess');
    bms_finish_expect(str_contains($manual['output'], 'Installed admin/.htaccess and api/v1/media/.htaccess from this release. They were missing from the site.')
        && (string)@file_get_contents($site . '/admin/.htaccess') === (string)file_get_contents($package['root'] . '/admin/.htaccess')
        && (string)@file_get_contents($site . '/api/v1/media/.htaccess') === (string)file_get_contents($package['root'] . '/api/v1/media/.htaccess'),
        'run-migrations.php --run installs the missing admin/.htaccess and api/v1/media/.htaccess, byte for byte');
    bms_finish_expect(!file_exists($site . '/CLAUDE.md') && !file_exists($site . '/.gitattributes') && str_contains($manual['output'], 'Removed CLAUDE.md and .gitattributes'), 'run-migrations.php --run removes the root repository files');
    file_put_contents($site . '/media/.htaccess', $rules . "# Owner change\n");
    $manual = bms_finish_cli([$site . '/scripts/run-migrations.php', '--run'], $site);
    clearstatcache();
    $saved = glob($site . '/_bonumark_stream/backups/upgrades/*-finish*/media/.htaccess') ?: [];
    bms_finish_expect($manual['code'] === 0 && str_contains($manual['output'], 'media/.htaccess: repaired') && (string)file_get_contents($site . '/media/.htaccess') === $rules && count($saved) === 1 && str_ends_with((string)file_get_contents($saved[0]), "# Owner change\n"), 'run-migrations.php --run repairs a changed media/.htaccess and keeps the changed copy in a backup');
    $check = bms_finish_cli([$site . '/scripts/run-migrations.php', '--check'], $site);
    bms_finish_expect($check['code'] === 0 && !str_contains($check['output'], 'media/.htaccess'), 'run-migrations.php --check changes and reports no site files');
    bms_finish_expect(bms_finish_media_snapshot($site) === $media, 'run-migrations.php leaves uploaded media byte-identical');

    // The owner-run helper, run from an extracted package with --site-root.
    unlink($site . '/media/.htaccess');
    bms_finish_seed_repository_files($site);
    $next = bms_finish_package($source, $work, '99.0.1');
    $helper = bms_finish_cli(array_merge([$next['root'] . '/scripts/deploy-update.php', '--site-root=' . $site, '--yes', '--confirm-db-backup'], $isRoot ? ['--allow-root'] : [], [$next['zip']]), $next['root']);
    clearstatcache();
    bms_finish_expect($helper['code'] === 0 && str_contains($helper['output'], 'Deployment check passed.'), 'The owner-run helper upgrades and passes its deployment check');
    bms_finish_expect((string)@file_get_contents($site . '/media/.htaccess') === $rules && !file_exists($site . '/CLAUDE.md') && !file_exists($site . '/.gitattributes') && str_contains($helper['output'], 'Removed CLAUDE.md and .gitattributes'), 'The owner-run helper leaves media/.htaccess current and removes the root repository files');
    bms_finish_expect(bms_finish_media_snapshot($site) === $media, 'The owner-run helper leaves uploaded media byte-identical');
    bms_finish_expect(count(bms_finish_backup_folders($site)) === 3 && str_contains($helper['output'], 'older upgrade backup'), 'The owner-run helper keeps the three newest upgrade backups and says which it removed');

    // A media folder the upgrading account cannot write: the upgrade goes
    // ahead on both paths, and the post-upgrade step says so.
    if ($isRoot) {
        fwrite(STDOUT, "NOTE Running as root, which can write any folder; the unwritable media folder checks run only as another user.\n");
    } else {
        unlink($site . '/media/.htaccess');
        chmod($site . '/media', 0555);
        try {
            // Admin > Upgrade.
            $third = bms_finish_package($source, $work, '99.0.2');
            $upgradePage = bms_finish_request($base, '/admin/upgrade.php', $owner);
            $precheck = bms_finish_request($base, '/admin/upgrade.php', $owner, ['csrf_token' => bms_finish_token($upgradePage['body'])], ['field' => 'upgrade_zip', 'name' => 'bonumark-stream-v99.0.2.zip', 'bytes' => (string)file_get_contents($third['zip'])]);
            bms_finish_expect($precheck['status'] === 200 && str_contains($precheck['body'], '<span>Software write access</span><strong>Ready</strong>') && preg_match('/name="confirm_upgrade"[^>]*disabled/', $precheck['body']) !== 1, 'Admin > Upgrade offers the upgrade when the media folder is not writable');
            $run = bms_finish_request($base, '/admin/upgrade.php', $owner, ['csrf_token' => bms_finish_token($precheck['body']), 'confirm_upgrade' => '1']);
            bms_finish_request($base, '/admin/upgrade.php?post_upgrade=1', $owner);
            $dashboard = bms_finish_request($base, '/admin/', $owner);
            clearstatcache();
            bms_finish_expect($run['status'] === 302 && str_contains($run['location'], 'post_upgrade=1') && trim((string)file_get_contents($site . '/VERSION')) === '99.0.2', 'Admin > Upgrade completes when the media folder is not writable');
            bms_finish_expect(!file_exists($site . '/media/.htaccess') && str_contains($dashboard['body'], 'media/.htaccess was not installed because the account running the upgrade cannot write to the media folder. Uploaded media was not changed. Copy media/.htaccess from the release ZIP'), 'Admin > Upgrade reports the unwritable media folder and the manual step');
            bms_finish_expect(bms_finish_media_snapshot($site) === $media, 'Admin > Upgrade leaves uploaded media byte-identical when the media folder is not writable');

            // The owner-run helper inside the site.
            $fourth = bms_finish_package($source, $work, '99.0.3');
            $precheck = bms_finish_cli([$site . '/scripts/deploy-update.php', '--check', $fourth['zip']], $site);
            bms_finish_expect($precheck['code'] === 0 && str_contains($precheck['output'], 'Precheck passed.') && !str_contains($precheck['output'], 'BLOCKED'), 'The owner-run helper precheck passes when the media folder is not writable');
            $helper = bms_finish_cli([$site . '/scripts/deploy-update.php', '--yes', '--confirm-db-backup', $fourth['zip']], $site);
            clearstatcache();
            bms_finish_expect(str_contains($helper['output'], 'Bonumark Stream upgrade completed.') && trim((string)file_get_contents($site . '/VERSION')) === '99.0.3', 'The owner-run helper completes the upgrade when the media folder is not writable');
            bms_finish_expect(str_contains($helper['output'], 'media/.htaccess: not_writable') && str_contains($helper['output'], 'WARNING: media/.htaccess was not installed because the account running the upgrade cannot write to the media folder.') && str_contains($helper['output'], 'Package-managed file is missing: media/.htaccess'), 'The owner-run helper reports the unwritable media folder, and its closing check names the file');
            bms_finish_expect(bms_finish_media_snapshot($site) === $media, 'The owner-run helper leaves uploaded media byte-identical when the media folder is not writable');
        } finally {
            chmod($site . '/media', 0755);
        }
        // Once the folder is writable, the manual migration helper finishes the files.
        $manual = bms_finish_cli([$site . '/scripts/run-migrations.php', '--run'], $site);
        $deployment = bms_finish_cli([$site . '/scripts/deployment-check.php'], $site);
        clearstatcache();
        bms_finish_expect(str_contains($manual['output'], 'media/.htaccess: installed') && (string)@file_get_contents($site . '/media/.htaccess') === $rules && $deployment['code'] === 0, 'Once the media folder is writable, run-migrations.php --run installs media/.htaccess and the deployment check passes');
    }
} catch (Throwable $e) {
    $checks++;
    $failures[] = 'Unexpected ' . get_class($e) . ': ' . $e->getMessage();
    fwrite(STDOUT, 'FAIL Unexpected ' . get_class($e) . ': ' . $e->getMessage() . "\n");
    if (is_file($work . '/http.log')) {
        fwrite(STDOUT, substr((string)file_get_contents($work . '/http.log'), -3000) . "\n");
    }
} finally {
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
    if ($pdo instanceof PDO) {
        foreach ($pdo->query("SHOW TABLES LIKE '" . str_replace('_', '\\_', $prefix) . "%'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', (string)$table) . '`');
        }
    }
    bms_finish_remove_tree($work);
}

fwrite(STDOUT, sprintf("\nUpgrade finish runtime test: %d passed, %d failed.\n", $checks - count($failures), count($failures)));
if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, 'FAILED ' . $failure . "\n");
    }
    exit(1);
}
