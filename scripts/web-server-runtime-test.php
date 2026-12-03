<?php
/**
 * Web server URL and routing regression test (#69, #58).
 *
 * Installs Bonumark in disposable document roots, once at the domain root and
 * once in a /blog folder, and serves each over real HTTP: always with PHP's
 * built-in server, and with Apache 2.4 (the shipped .htaccess files) and
 * Nginx (the shipped example server block, with its routes prefixed for the
 * folder as docs/server/NGINX.md describes) through a private PHP-FPM pool
 * when those programs are installed. No system service or configuration is
 * touched: every server runs from files in a temporary directory on a free
 * loopback port and is stopped afterwards.
 *
 * For each install it checks the absolute URLs Bonumark builds with the site
 * URL: canonical links of Home, the Stream archive, a Stream Post, a Page,
 * search, and a Profile; the RSS feeds; the sitemap and robots.txt; the
 * email verification, email change, and password reset links in captured
 * mail, each of which must also open; and the URLs the Remote API returns.
 * The feeds, the sitemap and its stylesheet, and robots.txt must set no
 * cookie and carry one five-minute expiry, which the web server leaves alone.
 * It also checks the Remote API media endpoints: POST /api/v1/media with a
 * valid token uploads (Apache used to answer 301), /api/v1/media.php still
 * uploads, and /api/v1/media/import still reaches the API. With navigation
 * on, the menu names the folder once in every link, each link opens, each
 * destination appears once though stored items and the items Bonumark adds
 * (Sign in, Dashboard, My Profile, the owner's Profile) overlap, every page,
 * the home page included, shows the same menu, with Create account while
 * registration is open, and each page marks its own item as current.
 * A direct request for an Admin partial (admin/_*.php) is refused with 403;
 * on Apache and Nginx the shipped server rules refuse it on their own, and a
 * file whose name starts with an underscore outside admin/ is served.
 * Anonymous page views set no cookie and write no session file, signing in
 * with a form's signed token works, and X-Forwarded-Proto: https makes the
 * session cookie Secure only on the folder install, which lists the loopback
 * address in trusted_proxies.
 *
 * BMS_WEB_SERVER_TEST_SOURCE optionally selects the application tree to test,
 * for example a checkout of an earlier commit; never an installed site.
 * BMS_WEB_SERVER_TEST_SERVERS selects servers (default builtin,apache,nginx);
 * a server that is not installed is reported as skipped. Name servers in
 * BMS_WEB_SERVER_TEST_REQUIRE to make their absence a failure.
 * BMS_WEB_SERVER_TEST_REPORT optionally names a directory that receives each
 * fetched document, with the port and per-request tokens normalized, so the
 * output of two trees can be compared byte for byte.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_websrv_ci_* tables are created and
 * removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}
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

$source = (string)getenv('BMS_WEB_SERVER_TEST_SOURCE') ?: dirname(__DIR__);
$work = sys_get_temp_dir() . '/bms-web-server-' . bin2hex(random_bytes(5));
$run = bin2hex(random_bytes(3));
$report = (string)getenv('BMS_WEB_SERVER_TEST_REPORT');
$checks = 0;
$failures = [];
$processes = [];
$pdo = null;
$prefixes = [];
$isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
const WS_PASSWORD = 'Web-Server-Owner-Pass-49!';
const WS_READER_PASSWORD = 'Web-Server-Reader-Pass-49!';

function ws_expect(bool $condition, string $label): void
{
    global $checks, $failures;
    $checks++;
    fwrite(STDOUT, ($condition ? 'PASS ' : 'FAIL ') . $label . "\n");
    if (!$condition) {
        $failures[] = $label;
    }
}

function ws_skip(string $label): void
{
    fwrite(STDOUT, 'SKIP ' . $label . "\n");
}

function ws_remove_tree(string $path): void
{
    if (!is_dir($path) || is_link($path)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        $file->isDir() && !$file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
    }
    @rmdir($path);
}

/** An executable from PATH or the usual sbin folders, or ''. */
function ws_binary(array $names): string
{
    $dirs = array_unique(array_merge(array_filter(explode(PATH_SEPARATOR, (string)getenv('PATH'))), ['/usr/sbin', '/usr/local/sbin', '/sbin', '/usr/bin', '/usr/local/bin']));
    foreach ($names as $name) {
        foreach ($dirs as $dir) {
            $path = rtrim($dir, '/') . '/' . $name;
            if (is_file($path) && is_executable($path)) {
                return $path;
            }
        }
    }
    return '';
}

function ws_free_port(): int
{
    $listener = stream_socket_server('tcp://127.0.0.1:0', $error, $message);
    if ($listener === false) {
        throw new RuntimeException('Cannot reserve a loopback port: ' . $message);
    }
    $name = (string)stream_socket_get_name($listener, false);
    fclose($listener);
    return (int)substr($name, strrpos($name, ':') + 1);
}

function ws_wait_for_port(int $port, string $label): void
{
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, $error, $message, 0.1);
        if ($socket !== false) {
            fclose($socket);
            return;
        }
        usleep(100000);
    }
    throw new RuntimeException($label . ' did not start on port ' . $port . '.');
}

/** Start a foreground process whose output goes to a log file. */
function ws_start(array $command, string $log, string $cwd, array $environment = []): void
{
    global $processes;
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $cwd, $environment !== [] ? $environment : null);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start ' . basename((string)$command[0]) . '.');
    }
    fclose($pipes[0]);
    $processes[] = $process;
}

function ws_stop_all(): void
{
    global $processes;
    foreach (array_reverse($processes) as $process) {
        if (is_resource($process)) {
            $status = proc_get_status($process);
            if (!empty($status['running']) && function_exists('posix_kill')) {
                posix_kill((int)$status['pid'], 15);
            } else {
                proc_terminate($process);
            }
            for ($i = 0; $i < 50 && proc_get_status($process)['running']; $i++) {
                usleep(100000);
            }
            if (proc_get_status($process)['running']) {
                proc_terminate($process, 9);
            }
            proc_close($process);
        }
    }
    $processes = [];
}

/**
 * One HTTP request. $body is a form array, a raw string, or null for GET.
 *
 * @return array{status:int,body:string,location:string,headers:list<string>}
 */
function ws_request(string $url, array &$cookies, array|string|null $body = null, array $headers = [], string $method = ''): array
{
    $headers[] = 'User-Agent: Bonumark Web Server Regression';
    $headers[] = 'Connection: close';
    if ($cookies !== []) {
        $headers[] = 'Cookie: ' . implode('; ', array_map(static fn(string $key, string $value): string => $key . '=' . $value, array_keys($cookies), $cookies));
    }
    $options = ['method' => $method !== '' ? $method : ($body === null ? 'GET' : 'POST'), 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 60, 'protocol_version' => 1.1];
    if (is_array($body)) {
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        $options['content'] = http_build_query($body);
    } elseif (is_string($body)) {
        $options['content'] = $body;
    }
    $options['header'] = implode("\r\n", $headers);
    // Headers come from the stream; PHP 8.5 deprecates the variable file_get_contents() fills.
    $stream = @fopen($url, 'rb', false, stream_context_create(['http' => $options]));
    $result = $stream === false ? false : stream_get_contents($stream);
    $responseHeaders = $stream === false ? [] : (array)(stream_get_meta_data($stream)['wrapper_data'] ?? []);
    if ($stream !== false) {
        fclose($stream);
    }
    if ($result === false || !isset($responseHeaders[0])) {
        throw new RuntimeException('HTTP request failed: ' . $url);
    }
    // Nginx sends no reason phrase for some codes, such as "HTTP/1.1 422".
    preg_match('#^HTTP/\S+\s+(\d{3})#', $responseHeaders[0], $status);
    $location = '';
    foreach ($responseHeaders as $header) {
        if (preg_match('/^Set-Cookie:\s*([^=;]+)=([^;]*)/i', $header, $match)) {
            if ($match[2] === '' || $match[2] === 'deleted') {
                unset($cookies[$match[1]]);
            } else {
                $cookies[$match[1]] = $match[2];
            }
        }
        if (stripos($header, 'Location:') === 0) {
            $location = trim(substr($header, 9));
        }
    }
    // PHP's http wrapper already decodes a chunked body.
    $body = $result;
    return ['status' => (int)($status[1] ?? 0), 'body' => $body, 'location' => $location, 'headers' => $responseHeaders];
}

/** The first form's token, or with $action, the token of the form whose hidden action is $action. */
function ws_token(string $html, string $action = ''): string
{
    $pattern = $action === '' ? '/name="csrf_token"\s+value="([^"]+)"/' : '/name="csrf_token"\s+value="([^"]+)">\s*<input type="hidden" name="action" value="' . preg_quote($action, '/') . '"/';
    if (!preg_match($pattern, $html, $match)) {
        throw new RuntimeException('Missing CSRF token in rendered form.');
    }
    return html_entity_decode($match[1], ENT_QUOTES, 'UTF-8');
}

/** An attribute of the first tag matching $tagPattern, HTML-decoded. */
function ws_attribute(string $html, string $tagPattern, string $attribute): string
{
    if (preg_match('/<' . $tagPattern . '[^>]*>/i', $html, $tag) !== 1) {
        return '';
    }
    return preg_match('/\s' . preg_quote($attribute, '/') . '="([^"]*)"/i', $tag[0], $value) === 1 ? html_entity_decode($value[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
}

function ws_canonical(string $html): string
{
    return ws_attribute($html, 'link\s[^>]*rel="canonical"', 'href');
}

function ws_mail_files(string $mailDir): array
{
    clearstatcache();
    $files = glob($mailDir . '/*.eml') ?: [];
    sort($files);
    return $files;
}

function ws_mail_text(string $file): string
{
    $raw = (string)file_get_contents($file);
    return stripos($raw, 'Content-Transfer-Encoding: quoted-printable') !== false ? quoted_printable_decode($raw) : $raw;
}

/** The first emailed account link for $action among $files, or ''. */
function ws_mail_link(array $files, string $action): string
{
    foreach ($files as $file) {
        if (preg_match('#https?://[^\s"<>]+/account\.php\?action=' . preg_quote($action, '#') . '&token=[a-f0-9]{64}#', ws_mail_text($file), $match) === 1) {
            return $match[0];
        }
    }
    return '';
}

/** Path and query of an absolute URL, to request it from the same server. */
function ws_url_target(string $url): string
{
    $parts = parse_url($url);
    return (string)($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
}

/** The shipped Apache rewrite rules, to reach clean routes on the built-in server. */
function ws_rewrite_rules(string $appRoot): array
{
    $rules = [];
    foreach (file($appRoot . '/.htaccess') ?: [] as $line) {
        if (preg_match('/^\s*RewriteRule\s+(\S+)\s+(index\.php\?\S+)\s+\[/', $line, $match) === 1) {
            $rules[] = [$match[1], $match[2]];
        }
    }
    return $rules;
}

/** A path within the site as this server is asked for it. */
function ws_path(array $site, string $relative): string
{
    if ($site['server'] !== 'builtin') {
        return $site['url'] . '/' . $relative;
    }
    $query = '';
    if (str_contains($relative, '?')) {
        [$relative, $query] = explode('?', $relative, 2);
    }
    foreach ($site['rules'] as [$pattern, $target]) {
        if (preg_match('#' . str_replace('#', '\#', $pattern) . '#', $relative, $match) === 1) {
            $target = preg_replace_callback('/\$(\d)/', static fn(array $group): string => (string)($match[(int)$group[1]] ?? ''), $target);
            return $site['url'] . '/' . $target . ($query !== '' ? '&' . $query : '');
        }
    }
    return $site['url'] . '/' . $relative . ($query !== '' ? '?' . $query : '');
}

function ws_record(array $site, string $name, string $body): void
{
    global $report;
    if ($report === '' || $site['layout'] !== '') {
        return;
    }
    $normalized = str_replace($site['origin'], 'http://127.0.0.1:PORT', $body);
    $normalized = preg_replace('/(name="csrf_token"\s+value=")[^"]+/', '$1TOKEN', $normalized) ?? $normalized;
    $normalized = preg_replace('/(nonce=")[^"]+/', '$1NONCE', $normalized) ?? $normalized;
    $normalized = preg_replace('/(name="composer_request_key"\s+value=")[^"]+/', '$1KEY', $normalized) ?? $normalized;
    $normalized = preg_replace('#<lastBuildDate>[^<]+</lastBuildDate>#', '<lastBuildDate>BUILD-TIME</lastBuildDate>', $normalized) ?? $normalized;
    $directory = rtrim($report, '/') . '/' . $site['server'];
    if (!is_dir($directory)) {
        mkdir($directory, 0777, true);
    }
    file_put_contents($directory . '/' . preg_replace('/[^a-z0-9.-]+/i', '-', $name), $normalized);
}

const WS_FIXTURE = <<<'PHP'
<?php
// Disposable web server fixture. Runs only inside a temporary install.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit; }
require __DIR__ . '/_bonumark_stream/app/database.php';
require_once __DIR__ . '/_bonumark_stream/app/api.php';
$arguments = json_decode((string)($argv[1] ?? '[]'), true) ?: [];
$pdo = bms_db();
$prefix = bms_table_prefix();
bms_database_require_supported($pdo);
bms_install_schema($pdo, $prefix);
$setting = $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
foreach (bms_config() as $key => $value) {
    if (is_string($value) && $key !== 'mail_sendmail_path') {
        $setting->execute([$key, $value]);
    }
}
foreach ((array)$arguments['settings'] as $key => $value) {
    $setting->execute([(string)$key, (string)$value]);
}
$user = $pdo->prepare('INSERT INTO `' . $prefix . "users` (username, display_name, email, email_normalized, email_verified_at, password_hash, role, status, profile_visibility, created_at, updated_at) VALUES (?, ?, ?, ?, '2026-01-01 00:00:00', ?, ?, 'active', 'public', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
$user->execute(['owner', 'Owner', 'owner@example.test', 'owner@example.test', password_hash((string)$arguments['owner_password'], PASSWORD_DEFAULT), 'admin']);
$ownerId = (int)$pdo->lastInsertId();
$user->execute(['reader', 'Reader', 'reader@example.test', 'reader@example.test', password_hash((string)$arguments['reader_password'], PASSWORD_DEFAULT), 'commenter']);
$post = $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, content_hash, created_at, updated_at, published_at) VALUES (?, ?, ?, 'published', ?, ?, ?, '{}', ?, ?, ?, ?, '2026-03-01', ?, '2026-03-01 09:00:00', '2026-03-01 09:00:00', '2026-03-01 09:00:00')");
$post->execute([$ownerId, 'URL fixture', 'url-fixture', 'stream', 'A post for URL checks.', 'A post whose links must name the right folder.', 'Stream', 'stream', 'content/published/url-fixture.md', 'stream/url-fixture/index.html', hash('sha256', 'url-fixture')]);
$post->execute([$ownerId, 'About fixture', 'about-fixture', 'page', 'A page for URL checks.', 'A page whose links must name the right folder.', 'Page', 'page', 'content/pages/published/about-fixture.md', 'pages/about-fixture/index.html', hash('sha256', 'about-fixture')]);
$token = bms_api_create_token('Web server fixture', ['status:read', 'stream:read', 'stream:draft', 'stream:publish', 'media:upload'], null, $ownerId);
echo json_encode(['token' => $token['plain_token'], 'database' => (string)$pdo->getAttribute(PDO::ATTR_SERVER_VERSION)]);
PHP;

/** Copy the application tree into $appRoot. */
function ws_copy_application(string $from, string $appRoot): void
{
    $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), static function (SplFileInfo $file) use ($from): bool {
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($from) + 1));
        return !$file->isLink()
            && !in_array($relative, [
                '.git', '_bonumark_stream/config.php', '_bonumark_stream/installed.lock',
                '_bonumark_stream/data', '_bonumark_stream/tmp', '_bonumark_stream/backups', '_bonumark_stream/import-staging',
                'media', 'index.html', 'stream', 'feed.xml', 'sitemap.xml', 'sitemap.xsl', 'robots.txt',
            ], true)
            && preg_match('/\.(?:log|sql|sqlite|zip|tar|tar\.gz|tgz)$/i', $relative) !== 1;
    }), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($iterator as $file) {
        $target = $appRoot . substr($file->getPathname(), strlen($from));
        $file->isDir() ? @mkdir($target, 0755, true) : copy($file->getPathname(), $target);
    }
    // The package's media folder holds only its server rules.
    @mkdir($appRoot . '/media', 0777, true);
    foreach (['media/.htaccess', 'media/.gitkeep'] as $packaged) {
        if (is_file($from . '/' . $packaged)) {
            copy($from . '/' . $packaged, $appRoot . '/' . $packaged);
        }
    }
}

/** Install one disposable site and return how to reach it. */
function ws_install(string $server, string $layout, int $port): array
{
    global $source, $work, $run, $prefixes;
    $id = $server . ($layout === '' ? '-root' : '-folder');
    $directory = $work . '/' . $id;
    $docroot = $directory . '/www';
    $appRoot = $docroot . $layout;
    mkdir($appRoot, 0755, true);
    ws_copy_application($source, $appRoot);
    foreach (['sessions', 'mail'] as $folder) {
        mkdir($directory . '/' . $folder, 0777, true);
    }
    foreach (['_bonumark_stream/tmp', '_bonumark_stream/data', '_bonumark_stream/backups'] as $folder) {
        @mkdir($appRoot . '/' . $folder, 0777, true);
    }
    $sendmail = $directory . '/capture-sendmail';
    file_put_contents($sendmail, "#!/bin/sh\nn=\$(date +%s%N)\ncat > " . escapeshellarg($directory . '/mail') . "/message-\$n.eml\nexit 0\n");
    chmod($sendmail, 0755);
    $origin = 'http://127.0.0.1:' . $port;
    $prefix = 'bms_websrv_ci_' . $run . '_' . substr(md5($id), 0, 6) . '_';
    $prefixes[] = $prefix;
    // base_url and base_path exactly as the installer writes them.
    $config = [
        'site_name' => 'Web Server Fixture', 'site_tagline' => 'Disposable', 'site_admin_email' => 'owner@example.test',
        'timezone' => 'UTC', 'base_url' => $origin . $layout, 'base_path' => $layout, 'public_path' => '', 'security_salt' => bin2hex(random_bytes(24)),
        'scheduled_tasks_public_traffic_enabled' => '0', 'scheduled_tasks_heartbeat_enabled' => '0',
        'activitypub_enabled' => '0', 'pwa_enabled' => '0', 'mail_sendmail_path' => $sendmail,
        // The folder install sits behind the loopback address as a listed
        // proxy, and the root install lists none, so X-Forwarded-Proto is
        // honored on one and ignored on the other.
        'trusted_proxies' => $layout === '' ? [] : ['127.0.0.1'],
        'database' => ['host' => (string)getenv('BMS_DB_HOST'), 'name' => (string)getenv('BMS_DB_NAME'),
            'user' => (string)getenv('BMS_DB_USER'), 'password' => (string)getenv('BMS_DB_PASS'), 'charset' => 'utf8mb4', 'prefix' => $prefix],
    ];
    file_put_contents($appRoot . '/_bonumark_stream/config.php', "<?php\nreturn " . var_export($config, true) . ";\n");
    touch($appRoot . '/_bonumark_stream/installed.lock');
    file_put_contents($appRoot . '/ws-fixture.php', WS_FIXTURE);
    $settings = [
        'mail_transport' => 'sendmail', 'mail_from_email' => 'sender@example.test', 'mail_from_name' => 'Web Server Fixture',
        'registration_mode' => 'open', 'registration_require_email_verification' => '1', 'registration_require_admin_approval' => '0',
        'registration_honeypot_enabled' => '1', 'comments_enabled' => '1',
        'sitemap_enabled' => '1', 'sitemap_include_stream_posts' => '1', 'sitemap_include_pages' => '1', 'sitemap_include_profiles' => '1',
        'remote_posting_enabled' => '1', 'remote_posting_direct_publish_enabled' => '1', 'remote_posting_publish_confirmation_required' => '1',
        'remote_media_upload_enabled' => '1', 'analytics_enabled' => '0',
        // Navigation on, with stored items beside the ones Bonumark adds:
        // the custom Owner item and the owner's Profile name one page.
        'primary_navigation_enabled' => '1', 'public_navigation_account_links_enabled' => '1',
        'primary_navigation' => (string)json_encode([
            ['label' => 'Home', 'url' => '/', 'target' => '_self', 'order' => 10, 'source' => 'system'],
            ['label' => 'Stream', 'url' => '/stream/', 'target' => '_self', 'order' => 20, 'source' => 'custom'],
            ['label' => 'About', 'url' => '/pages/about-fixture/', 'target' => '_self', 'order' => 30, 'source' => 'page', 'object_type' => 'page', 'object_slug' => 'about-fixture'],
            ['label' => 'Owner', 'url' => '/profile/owner', 'target' => '_self', 'order' => 40, 'source' => 'custom'],
        ], JSON_UNESCAPED_SLASHES),
    ];
    $output = [];
    $code = 0;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($appRoot . '/ws-fixture.php') . ' ' . escapeshellarg((string)json_encode(['settings' => $settings, 'owner_password' => WS_PASSWORD, 'reader_password' => WS_READER_PASSWORD])) . ' 2>&1', $output, $code);
    $installed = json_decode(implode("\n", $output), true);
    unlink($appRoot . '/ws-fixture.php');
    if ($code !== 0 || !is_array($installed)) {
        throw new RuntimeException('The ' . $id . ' fixture install failed: ' . implode("\n", $output));
    }
    return [
        'id' => $id, 'server' => $server, 'layout' => $layout, 'directory' => $directory, 'docroot' => $docroot, 'app' => $appRoot,
        'port' => $port, 'origin' => $origin, 'url' => $origin . $layout, 'token' => (string)$installed['token'], 'prefix' => $prefix,
        'database' => (string)$installed['database'], 'rules' => ws_rewrite_rules($appRoot),
    ];
}

/** Make a tree readable by an unprivileged web server account. */
function ws_open_tree(string $path): void
{
    exec('chmod -R a+rX ' . escapeshellarg($path) . ' 2>&1');
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $file) {
        if ($file->isDir() && preg_match('#/(sessions|mail|media|_bonumark_stream/(tmp|data|backups))(/|$)#', $file->getPathname()) === 1) {
            @chmod($file->getPathname(), 0777);
        }
    }
}

/** Find a PHP-FPM that loads pdo_mysql, preferring this PHP version. */
function ws_php_fpm(): string
{
    $names = ['php-fpm' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, 'php-fpm', 'php-fpm8.4', 'php-fpm8.3', 'php-fpm8.2', 'php-fpm8.1'];
    foreach (array_unique($names) as $name) {
        $binary = ws_binary([$name]);
        if ($binary !== '' && str_contains((string)shell_exec(escapeshellarg($binary) . ' -m 2>/dev/null'), 'pdo_mysql')) {
            return $binary;
        }
    }
    return '';
}

/** Start one private PHP-FPM pool for the Apache and Nginx sites. */
function ws_start_fpm(string $binary): string
{
    global $work, $isRoot;
    $directory = $work . '/php-fpm';
    mkdir($directory, 0755, true);
    $socket = $directory . '/php-fpm.sock';
    $pool = "[global]\npid = {$directory}/php-fpm.pid\nerror_log = {$directory}/php-fpm.log\ndaemonize = no\n\n[bms]\n"
        . ($isRoot ? "user = root\ngroup = root\n" : '')
        . "listen = {$socket}\nlisten.mode = 0666\npm = static\npm.max_children = 6\ncatch_workers_output = yes\nclear_env = no\n"
        . "php_admin_value[upload_max_filesize] = 64M\nphp_admin_value[post_max_size] = 64M\nphp_admin_value[error_log] = {$directory}/php-error.log\nphp_admin_flag[log_errors] = on\n";
    file_put_contents($directory . '/php-fpm.conf', $pool);
    ws_start(array_merge([$binary, '-y', $directory . '/php-fpm.conf', '-F'], $isRoot ? ['-R'] : []), $directory . '/php-fpm.out', $directory);
    for ($attempt = 0; $attempt < 100 && !file_exists($socket); $attempt++) {
        usleep(100000);
    }
    if (!file_exists($socket)) {
        throw new RuntimeException('PHP-FPM did not create its socket: ' . @file_get_contents($directory . '/php-fpm.out'));
    }
    return $socket;
}

function ws_apache_config(string $binary, array $site, string $socket): string
{
    global $isRoot;
    $compiled = (string)shell_exec(escapeshellarg($binary) . ' -l 2>/dev/null');
    $moduleDirs = ['/usr/lib/apache2/modules', '/usr/lib64/httpd/modules', '/usr/lib/httpd/modules', '/usr/local/apache2/modules'];
    $moduleDir = '';
    foreach ($moduleDirs as $candidate) {
        if (is_file($candidate . '/mod_rewrite.so')) {
            $moduleDir = $candidate;
            break;
        }
    }
    if ($moduleDir === '') {
        throw new RuntimeException('Apache modules were not found.');
    }
    $load = '';
    foreach (['mpm_event', 'unixd', 'log_config', 'authz_core', 'authz_host', 'dir', 'mime', 'rewrite', 'setenvif', 'headers', 'expires', 'proxy', 'proxy_fcgi', 'alias'] as $module) {
        if (str_contains($compiled, 'mod_' . $module . '.c')) {
            continue;
        }
        if (!is_file($moduleDir . '/mod_' . $module . '.so')) {
            throw new RuntimeException('Apache module mod_' . $module . ' is not installed.');
        }
        $load .= 'LoadModule ' . $module . '_module ' . $moduleDir . '/mod_' . $module . ".so\n";
    }
    $directory = $site['directory'];
    $user = $isRoot ? (function_exists('posix_getpwnam') && posix_getpwnam('www-data') ? "User www-data\nGroup www-data\n" : "User nobody\nGroup nogroup\n") : '';
    $types = is_file('/etc/mime.types') ? "TypesConfig /etc/mime.types\n" : "AddType text/css .css\nAddType text/javascript .js\nAddType image/png .png\n";
    return "ServerRoot \"{$directory}\"\nServerName 127.0.0.1\nListen 127.0.0.1:{$site['port']}\nPidFile {$directory}/apache.pid\nDefaultRuntimeDir {$directory}\nMutex file:{$directory} default\n"
        . "ErrorLog {$directory}/apache-error.log\nLogLevel warn\n{$user}{$load}{$types}"
        . "LogFormat \"%h \\\"%r\\\" %>s %b\" common\nCustomLog {$directory}/apache-access.log common\nDirectoryIndex index.html\n"
        . "<Directory />\n  Options FollowSymLinks\n  AllowOverride None\n  Require all denied\n</Directory>\n"
        . "DocumentRoot \"{$site['docroot']}\"\n<Directory \"{$site['docroot']}\">\n  Options FollowSymLinks\n  AllowOverride All\n  Require all granted\n</Directory>\n"
        . "<FilesMatch \"\\.php\$\">\n  SetHandler \"proxy:unix:{$socket}|fcgi://localhost\"\n</FilesMatch>\n";
}

/**
 * The shipped Nginx example as a complete configuration for this site. For a
 * folder install, the route and deny locations are prefixed with the folder,
 * as docs/server/NGINX.md describes.
 */
function ws_nginx_config(array $site, string $socket): string
{
    global $isRoot;
    $example = (string)file_get_contents($site['app'] . '/docs/server/bonumark-stream-nginx.conf');
    if (preg_match('/^server \{.*^\}/ms', $example, $block) !== 1) {
        throw new RuntimeException('The shipped Nginx example has no server block.');
    }
    $server = $block[0];
    // A low request limit lets the test reach Nginx's 413 with a small upload.
    $server = str_replace(['listen 80;', 'server_name example.com;', 'root /var/www/example.com;', 'fastcgi_pass unix:/run/php/php8.3-fpm.sock;', 'client_max_body_size 40m;'],
        ['listen 127.0.0.1:' . $site['port'] . ';', 'server_name 127.0.0.1;', 'root ' . $site['docroot'] . ';', 'fastcgi_pass unix:' . $socket . ';', 'client_max_body_size 2m;'], $server);
    $layout = $site['layout'];
    if ($layout !== '') {
        $server = str_replace(['rewrite ^/', 'rewrite "^/', ' /index.php?', 'location / {', 'location ^~ /_bonumark_stream/', 'location ^~ /scripts/', 'location ~* ^/media/', 'location ~ ^/assets/themes/', 'location ~ ^/media/', 'location = /admin/import.php', 'error_page 413 /admin/import.php', 'location ~ ^/admin/_'],
            ['rewrite ^' . $layout . '/', 'rewrite "^' . $layout . '/', ' ' . $layout . '/index.php?', 'location ' . $layout . '/ {', 'location ^~ ' . $layout . '/_bonumark_stream/', 'location ^~ ' . $layout . '/scripts/', 'location ~* ^' . $layout . '/media/', 'location ~ ^' . $layout . '/assets/themes/', 'location ~ ^' . $layout . '/media/', 'location = ' . $layout . '/admin/import.php', 'error_page 413 ' . $layout . '/admin/import.php', 'location ~ ^' . $layout . '/admin/_'], $server);
    }
    $directory = $site['directory'];
    foreach (['fastcgi_params', 'mime.types'] as $include) {
        if (is_file('/etc/nginx/' . $include)) {
            copy('/etc/nginx/' . $include, $directory . '/' . $include);
        }
    }
    if (!is_file($directory . '/fastcgi_params')) {
        $params = '';
        foreach (['QUERY_STRING' => '$query_string', 'REQUEST_METHOD' => '$request_method', 'CONTENT_TYPE' => '$content_type', 'CONTENT_LENGTH' => '$content_length', 'SCRIPT_NAME' => '$fastcgi_script_name', 'REQUEST_URI' => '$request_uri', 'DOCUMENT_URI' => '$document_uri', 'DOCUMENT_ROOT' => '$document_root', 'SERVER_PROTOCOL' => '$server_protocol', 'REQUEST_SCHEME' => '$scheme', 'GATEWAY_INTERFACE' => 'CGI/1.1', 'SERVER_SOFTWARE' => 'nginx', 'REMOTE_ADDR' => '$remote_addr', 'REMOTE_PORT' => '$remote_port', 'SERVER_ADDR' => '$server_addr', 'SERVER_PORT' => '$server_port', 'SERVER_NAME' => '$server_name', 'REDIRECT_STATUS' => '200'] as $key => $value) {
            $params .= "fastcgi_param {$key} {$value};\n";
        }
        file_put_contents($directory . '/fastcgi_params', $params);
    }
    $types = is_file($directory . '/mime.types') ? "include {$directory}/mime.types;\n" : "types { text/html html; text/css css; text/javascript js; image/png png; application/xml xml; }\n";
    $temp = '';
    foreach (['client_body', 'proxy', 'fastcgi', 'uwsgi', 'scgi'] as $kind) {
        @mkdir($directory . '/nginx-' . $kind, 0777, true);
        $temp .= "{$kind}_temp_path {$directory}/nginx-{$kind};\n";
    }
    return ($isRoot ? "user www-data;\n" : '') . "worker_processes 1;\ndaemon off;\npid {$directory}/nginx.pid;\nerror_log {$directory}/nginx-error.log warn;\n"
        . "events { worker_connections 256; }\nhttp {\n{$types}default_type application/octet-stream;\naccess_log {$directory}/nginx-access.log;\n{$temp}{$server}\n}\n";
}

/** Start the server for one installed site. */
function ws_serve(array $site, string $fpm, string $socket): void
{
    global $isRoot;
    $directory = $site['directory'];
    if ($site['server'] === 'builtin') {
        ws_start([PHP_BINARY, '-d', 'session.save_path=' . $directory . '/sessions', '-d', 'upload_max_filesize=64M', '-d', 'post_max_size=64M', '-S', '127.0.0.1:' . $site['port'], '-t', $site['docroot']],
            $directory . '/http.log', $site['docroot'], array_merge(getenv(), ['PHP_CLI_SERVER_WORKERS' => '4']));
    } elseif ($site['server'] === 'apache') {
        file_put_contents($site['app'] . '/.user.ini', "session.save_path = \"{$directory}/sessions\"\n");
        file_put_contents($directory . '/apache.conf', ws_apache_config((string)$GLOBALS['servers']['apache'], $site, $socket));
        if ($isRoot) {
            ws_open_tree($site['directory']);
        }
        ws_start([(string)$GLOBALS['servers']['apache'], '-f', $directory . '/apache.conf', '-DFOREGROUND'], $directory . '/apache.out', $directory);
    } else {
        file_put_contents($site['app'] . '/.user.ini', "session.save_path = \"{$directory}/sessions\"\n");
        file_put_contents($directory . '/nginx.conf', ws_nginx_config($site, $socket));
        if ($isRoot) {
            ws_open_tree($site['directory']);
        }
        $test = [];
        $code = 0;
        exec(escapeshellarg((string)$GLOBALS['servers']['nginx']) . ' -t -e ' . escapeshellarg($directory . '/nginx-startup.log') . ' -c ' . escapeshellarg($directory . '/nginx.conf') . ' -p ' . escapeshellarg($directory) . ' 2>&1', $test, $code);
        if ($code !== 0) {
            throw new RuntimeException('nginx -t rejected the generated configuration: ' . implode(' ', $test));
        }
        ws_start([(string)$GLOBALS['servers']['nginx'], '-e', $directory . '/nginx-startup.log', '-c', $directory . '/nginx.conf', '-p', $directory], $directory . '/nginx.out', $directory);
    }
    ws_wait_for_port($site['port'], $site['id']);
}

/** A small real photograph-like PNG for upload checks. */
function ws_png(): string
{
    $image = imagecreatetruecolor(96, 64);
    imagefilledrectangle($image, 0, 0, 96, 64, imagecolorallocate($image, 30, 90, 140));
    imagefilledellipse($image, 48, 32, 40, 30, imagecolorallocate($image, 230, 200, 60));
    ob_start();
    imagepng($image);
    unset($image);
    return (string)ob_get_clean();
}

function ws_multipart(string $field, string $filename, string $bytes, array $fields = []): array
{
    $boundary = 'bms-ws-' . bin2hex(random_bytes(10));
    $body = '';
    foreach ($fields as $key => $value) {
        $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$key}\"\r\n\r\n{$value}\r\n";
    }
    $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$field}\"; filename=\"{$filename}\"\r\nContent-Type: image/png\r\n\r\n{$bytes}\r\n--{$boundary}--\r\n";
    return [$body, 'Content-Type: multipart/form-data; boundary=' . $boundary];
}

/**
 * The links of the primary navigation menu in a document, in order.
 *
 * @return list<array{label:string,href:string,active:bool}>
 */
function ws_navigation(string $html): array
{
    if (preg_match('#<nav[^>]*aria-label="Primary menu"[^>]*>(.*?)</nav>#s', $html, $nav) !== 1) {
        return [];
    }
    preg_match_all('#<a\s([^>]*)>(.*?)</a>#s', $nav[1], $links, PREG_SET_ORDER);
    return array_map(static fn(array $link): array => [
        'label' => trim(html_entity_decode(strip_tags($link[2]), ENT_QUOTES, 'UTF-8')),
        'href' => preg_match('/href="([^"]*)"/', $link[1], $href) === 1 ? html_entity_decode($href[1], ENT_QUOTES, 'UTF-8') : '',
        'active' => str_contains($link[1], 'aria-current="page"'),
    ], $links);
}

/** Navigation checks: links name the folder once and open, items appear once, and the current page is marked. */
function ws_check_navigation(array $site, string $label): void
{
    $url = $site['url'];
    $folder = $site['layout'];
    $visitor = [];
    $documents = [
        'Home' => '',
        'Stream' => 'stream/',
        'About' => 'pages/about-fixture/',
        'Owner' => 'profile/owner',
        'Sign in' => 'account.php',
    ];
    $menus = [];
    foreach ($documents as $item => $relative) {
        $response = ws_request(ws_path($site, $relative), $visitor);
        $menus[$item] = ws_navigation($response['body']);
    }
    $labels = array_column($menus['Home'], 'label');
    // Registration is open, so the menu offers Create account.
    $expectedLabels = ['Home', 'Stream', 'About', 'Owner', 'Sign in', 'Create account'];
    $expected = ['Home' => $folder . '/', 'Stream' => $folder . '/stream/', 'About' => $folder . '/pages/about-fixture/', 'Owner' => $folder . '/profile/owner', 'Sign in' => $folder . '/account.php', 'Create account' => $folder . '/account.php#create-account'];
    ws_expect($labels === $expectedLabels, "{$label}: Signed out, the menu lists each destination once: " . implode(', ', $labels));
    $differing = [];
    foreach ($menus as $page => $menu) {
        if (array_column($menu, 'label') !== $expectedLabels) {
            $differing[] = $page . ': ' . implode(', ', array_column($menu, 'label'));
        }
    }
    ws_expect($differing === [], "{$label}: Every page, the home page included, shows the same menu" . ($differing === [] ? '' : ' (' . implode('; ', $differing) . ')'));
    $hrefs = array_column($menus['Home'], 'href', 'label');
    ws_expect($hrefs === $expected, "{$label}: Every menu link names the folder once (" . implode(' ', $hrefs) . ')');
    $broken = [];
    foreach (array_unique(array_map(static fn(string $href): string => (string)strtok($href, '#'), $hrefs)) as $path) {
        $opened = ws_request($site['origin'] . $path, $visitor);
        if ($opened['status'] !== 200) {
            $broken[] = $path . ' (HTTP ' . $opened['status'] . ')';
        }
    }
    ws_expect($broken === [], "{$label}: Every menu link opens with HTTP 200" . ($broken === [] ? '' : ': ' . implode(', ', $broken)));
    $marking = [];
    foreach ($menus as $page => $menu) {
        // Create account is Sign in's page with a fragment, so it is left out.
        $active = [];
        foreach ($menu as $link) {
            if ($link['active'] && $link['label'] !== 'Create account') {
                $active[] = $link['label'];
            }
        }
        if ($active !== [$page]) {
            $marking[] = $page . ': ' . ($active === [] ? 'none' : implode(', ', $active));
        }
    }
    ws_expect($marking === [], "{$label}: Each page marks its own menu item as current, and only that one" . ($marking === [] ? '' : ' (' . implode('; ', $marking) . ')'));

    // Signed in as the owner, Dashboard and My Profile join the menu, and My
    // Profile is the Owner item already there.
    $owner = [];
    $login = ws_request($url . '/admin/login.php', $owner);
    ws_request($url . '/admin/login.php', $owner, ['csrf_token' => ws_token($login['body']), 'username' => 'owner', 'password' => WS_PASSWORD]);
    $menu = ws_navigation(ws_request(ws_path($site, ''), $owner)['body']);
    $hrefs = array_column($menu, 'href', 'label');
    ws_expect(array_keys($hrefs) === ['Home', 'Stream', 'About', 'Owner', 'Dashboard'] && ($hrefs['Dashboard'] ?? '') === $folder . '/admin/', "{$label}: Signed in, the menu adds Dashboard at {$folder}/admin/ and leaves out My Profile, which Owner already links (" . implode(' ', $hrefs) . ')');
    $dashboard = ws_request($site['origin'] . (string)($hrefs['Dashboard'] ?? '/'), $owner);
    ws_expect($dashboard['status'] === 200, "{$label}: The Dashboard menu link opens (HTTP {$dashboard['status']})");
}

/**
 * Sessions and X-Forwarded-Proto: anonymous page views start no session and
 * set no cookie, signing in with the form's signed token starts one, and the
 * session cookie is Secure for X-Forwarded-Proto: https only where the
 * connecting address is a listed proxy (the folder install).
 */
function ws_check_sessions(array $site, string $label): void
{
    $url = $site['url'];
    $sessions = static fn(): int => count(glob($site['directory'] . '/sessions/sess_*') ?: []);
    $before = $sessions();
    $setting = [];
    foreach (['', 'stream/', 'stream/url-fixture/', 'pages/about-fixture/', 'search.php?q=fixture', 'profile/owner', 'following/', 'comments.php?slug=url-fixture', 'account.php', 'admin/login.php', 'admin/'] as $relative) {
        $visitor = [];
        $response = ws_request(ws_path($site, $relative), $visitor);
        $cookies = array_values(array_filter($response['headers'], static fn(string $line): bool => stripos($line, 'Set-Cookie:') === 0));
        if ($cookies !== [] || !in_array($response['status'], [200, 302, 404], true)) {
            $setting[] = '/' . $relative . ' (HTTP ' . $response['status'] . ($cookies === [] ? '' : ', ' . implode(' | ', $cookies)) . ')';
        }
    }
    clearstatcache();
    ws_expect($setting === [], "{$label}: Anonymous page views send no Set-Cookie" . ($setting === [] ? '' : ': ' . implode('; ', $setting)));
    ws_expect($sessions() === $before, "{$label}: Anonymous page views write no session file");

    $reader = [];
    $accountPage = ws_request($url . '/account.php', $reader);
    $signIn = ws_request($url . '/account.php', $reader, ['csrf_token' => ws_token($accountPage['body'], 'login'), 'action' => 'login', 'username' => 'reader', 'password' => WS_READER_PASSWORD]);
    $account = ws_request($url . '/account.php', $reader);
    ws_expect($signIn['status'] === 302 && $reader !== [] && str_contains($account['body'], 'Your account'), "{$label}: Signing in on Account with the form's signed token starts a session");

    $owner = [];
    $proxied = ['X-Forwarded-Proto: https', 'Origin: https://127.0.0.1:' . $site['port']];
    $login = ws_request($url . '/admin/login.php', $owner, null, $proxied);
    $signIn = ws_request($url . '/admin/login.php', $owner, ['csrf_token' => ws_token($login['body']), 'username' => 'owner', 'password' => WS_PASSWORD], $proxied);
    $cookie = '';
    foreach ($signIn['headers'] as $line) {
        if (preg_match('/^Set-Cookie:\s*bms_session_[^=]+=[^;]+(.*)$/i', $line, $match) === 1) {
            $cookie = strtolower($match[1]);
        }
    }
    $listed = $site['layout'] !== '';
    $secure = preg_match('/;\s*secure(?:;|$)/', $cookie) === 1;
    ws_expect($signIn['status'] === 302 && $cookie !== '' && $secure === $listed, "{$label}: X-Forwarded-Proto: https from " . ($listed ? 'a listed proxy is honored: the session cookie is Secure' : 'an address that is not listed is ignored: the session cookie is not Secure') . ' (' . trim($cookie, '; ') . ')');
}

/** Every check for one installed and running site. */
function ws_check_site(array $site): void
{
    $label = $site['server'] . ($site['layout'] === '' ? ' root' : ' ' . $site['layout']);
    $url = $site['url'];
    $jar = [];
    $all = [];
    $fetch = static function (string $name, string $relative) use ($site, &$jar, &$all): array {
        $response = ws_request(ws_path($site, $relative), $jar);
        $all[$name] = $response['body'];
        ws_record($site, $name, $response['body']);
        return $response;
    };

    // Documents and their absolute links.
    $home = $fetch('home.html', '');
    ws_expect($home['status'] === 200 && ws_canonical($home['body']) === $url . '/', "{$label}: Home canonical is {$url}/");
    ws_expect(ws_attribute($home['body'], 'link\s[^>]*type="application\/rss\+xml"', 'href') === $url . '/feed.xml', "{$label}: Home feed link is {$url}/feed.xml");
    $archive = $fetch('stream.html', 'stream/');
    ws_expect($archive['status'] === 200 && ws_canonical($archive['body']) === $url . '/stream/', "{$label}: Stream archive canonical is {$url}/stream/");
    $post = $fetch('post.html', 'stream/url-fixture/');
    ws_expect($post['status'] === 200 && ws_canonical($post['body']) === $url . '/stream/url-fixture/', "{$label}: Stream Post canonical is {$url}/stream/url-fixture/");
    ws_expect(ws_attribute($post['body'], 'meta\s[^>]*property="article:author"', 'content') === $url . '/profile/owner', "{$label}: Stream Post author link is {$url}/profile/owner");
    $page = $fetch('page.html', 'pages/about-fixture/');
    ws_expect($page['status'] === 200 && ws_canonical($page['body']) === $url . '/pages/about-fixture/', "{$label}: Page canonical is {$url}/pages/about-fixture/");
    $search = $fetch('search.html', 'search.php?q=fixture');
    ws_expect($search['status'] === 200 && ws_canonical($search['body']) === $url . '/search.php?q=fixture', "{$label}: Search canonical is {$url}/search.php?q=fixture");
    $profile = $fetch('profile.html', 'profile/owner');
    ws_expect($profile['status'] === 200 && ws_canonical($profile['body']) === $url . '/profile/owner', "{$label}: Profile canonical is {$url}/profile/owner");

    ws_check_sessions($site, $label);

    // Admin partials are included by Admin pages; a direct request is refused.
    $partials = array_map('basename', glob($site['app'] . '/admin/_*.php') ?: []);
    ws_expect($partials !== [], "{$label}: The Admin partials are found");
    foreach ($partials as $partial) {
        $direct = ws_request(ws_path($site, 'admin/' . $partial), $jar);
        ws_expect($direct['status'] === 403, "{$label}: A direct request for admin/{$partial} is refused with 403 ({$direct['status']})");
    }
    // The server rules cover admin/_*.php only. A file there without the
    // partials' own check is still refused on Apache and Nginx; the built-in
    // server has no rules. A file named _*.php elsewhere on the site is served.
    $underscoreFiles = ['admin/_rule-fixture.php' => $site['server'] === 'builtin' ? 200 : 403, '_owner-fixture.php' => 200, 'owner-folder/_owner-fixture.php' => 200];
    @mkdir($site['app'] . '/owner-folder', 0755);
    foreach ($underscoreFiles as $relative => $expected) {
        file_put_contents($site['app'] . '/' . $relative, "<?php\necho 'underscore fixture served';\n");
        $response = ws_request(ws_path($site, $relative), $jar);
        $served = $response['status'] === 200 && trim($response['body']) === 'underscore fixture served';
        ws_expect($expected === 200 ? $served : $response['status'] === 403, "{$label}: A direct request for {$relative} " . ($expected === 200 ? 'is served' : 'is refused with 403') . " ({$response['status']})");
        unlink($site['app'] . '/' . $relative);
    }
    @rmdir($site['app'] . '/owner-folder');

    $feed = $fetch('feed.xml', 'feed.xml');
    $xml = @simplexml_load_string($feed['body']);
    $self = $xml ? (string)($xml->channel->children('http://www.w3.org/2005/Atom')->link->attributes()['href'] ?? '') : '';
    ws_expect($xml !== false && (string)$xml->channel->link === $url . '/' && $self === $url . '/feed.xml' && (string)($xml->channel->item[0]->link ?? '') === $url . '/stream/url-fixture/', "{$label}: Feed channel, self, and item links name {$url}");
    $streamFeed = $fetch('stream-feed.xml', 'stream/feed.xml');
    $xml = @simplexml_load_string($streamFeed['body']);
    $self = $xml ? (string)($xml->channel->children('http://www.w3.org/2005/Atom')->link->attributes()['href'] ?? '') : '';
    ws_expect($xml !== false && (string)$xml->channel->link === $url . '/stream/' && $self === $url . '/stream/feed.xml', "{$label}: Stream feed links name {$url}/stream/");

    $sitemap = $fetch('sitemap.xml', 'sitemap.xml');
    preg_match_all('#<loc>([^<]+)</loc>#', $sitemap['body'], $locations);
    $locations = array_map(static fn(string $value): string => html_entity_decode($value, ENT_QUOTES | ENT_XML1, 'UTF-8'), $locations[1]);
    sort($locations);
    $expected = [$url . '/', $url . '/pages/about-fixture/', $url . '/profile/owner', $url . '/profile/reader', $url . '/stream/', $url . '/stream/url-fixture/'];
    sort($expected);
    ws_expect($sitemap['status'] === 200 && $locations === $expected, "{$label}: Sitemap lists Home, Stream, the post, the Page, and both public Profiles under {$url}");
    $robots = $fetch('robots.txt', 'robots.txt');
    ws_expect($robots['status'] === 200 && str_contains($robots['body'], "Sitemap: {$url}/sitemap.xml\n"), "{$label}: robots.txt names {$url}/sitemap.xml");

    // The feeds, the sitemap, and robots.txt start no session, so they set no
    // cookie and caches may keep them. The web server must not add a second
    // expiry, as Apache's mod_expires does to a response that names none.
    $uncacheable = [];
    foreach (['feed.xml', 'stream/feed.xml', 'sitemap.xml', 'sitemap.xsl', 'robots.txt'] as $relative) {
        $fresh = [];
        $response = ws_request(ws_path($site, $relative), $fresh);
        $lines = static fn(string $name): array => array_values(array_map(static fn(string $line): string => trim(substr($line, strlen($name) + 1)), array_filter($response['headers'], static fn(string $line): bool => stripos($line, $name . ':') === 0)));
        $cookies = $lines('Set-Cookie');
        $control = $lines('Cache-Control');
        $expires = $lines('Expires');
        if ($response['status'] !== 200 || $cookies !== [] || $control !== ['public, max-age=300'] || count($expires) !== 1 || (int)strtotime($expires[0]) <= time()) {
            $uncacheable[] = $relative . ' (HTTP ' . $response['status'] . ($cookies === [] ? '' : ', sets a cookie') . ', Cache-Control: ' . implode(' | ', $control) . ', Expires: ' . implode(' | ', $expires) . ')';
        }
    }
    ws_expect($uncacheable === [], "{$label}: The feeds, the sitemap, and robots.txt set no cookie and may be cached for five minutes" . ($uncacheable === [] ? '' : ': ' . implode('; ', $uncacheable)));

    ws_check_navigation($site, $label);

    // Emailed links: verification, password reset, and email change.
    $mailDir = $site['directory'] . '/mail';
    $visitor = [];
    $accountPage = ws_request($url . '/account.php', $visitor);
    $before = ws_mail_files($mailDir);
    ws_request($url . '/account.php', $visitor, ['csrf_token' => ws_token($accountPage['body'], 'register'), 'action' => 'register', 'company_url' => '', 'username' => 'newreader', 'display_name' => 'New Reader', 'email' => 'newreader@example.test', 'password' => 'New-Reader-Pass-49!', 'confirm_password' => 'New-Reader-Pass-49!']);
    $link = ws_mail_link(array_diff(ws_mail_files($mailDir), $before), 'verify');
    ws_expect($link !== '' && str_starts_with($link, $url . '/account.php?action=verify&token='), "{$label}: Email verification link is {$url}/account.php?action=verify&token=…");
    $opened = $link !== '' ? ws_request($site['origin'] . ws_url_target($link), $visitor) : ['status' => 0, 'body' => ''];
    ws_expect(in_array($opened['status'], [200, 302, 303], true) && stripos($opened['body'], 'not found') === false, "{$label}: The verification link opens (HTTP {$opened['status']})");

    $visitor = [];
    $accountPage = ws_request($url . '/account.php?action=forgot', $visitor);
    $before = ws_mail_files($mailDir);
    ws_request($url . '/account.php', $visitor, ['csrf_token' => ws_token($accountPage['body'], 'forgot_password'), 'action' => 'forgot_password', 'username_or_email' => 'reader']);
    $link = ws_mail_link(array_diff(ws_mail_files($mailDir), $before), 'reset');
    ws_expect($link !== '' && str_starts_with($link, $url . '/account.php?action=reset&token='), "{$label}: Password reset link is {$url}/account.php?action=reset&token=…");
    $opened = $link !== '' ? ws_request($site['origin'] . ws_url_target($link), $visitor) : ['status' => 0, 'body' => ''];
    ws_expect($opened['status'] === 200 && str_contains($opened['body'], 'name="password"'), "{$label}: The password reset link opens the reset form");

    $reader = [];
    $accountPage = ws_request($url . '/account.php', $reader);
    ws_request($url . '/account.php', $reader, ['csrf_token' => ws_token($accountPage['body']), 'action' => 'login', 'username' => 'reader', 'password' => WS_READER_PASSWORD]);
    $accountPage = ws_request($url . '/account.php', $reader);
    $before = ws_mail_files($mailDir);
    ws_request($url . '/account.php', $reader, ['csrf_token' => ws_token($accountPage['body']), 'action' => 'account_details', 'username' => 'reader', 'display_name' => 'Reader', 'email' => 'reader-new@example.test', 'current_password' => WS_READER_PASSWORD]);
    $link = ws_mail_link(array_diff(ws_mail_files($mailDir), $before), 'confirm_email');
    ws_expect($link !== '' && str_starts_with($link, $url . '/account.php?action=confirm_email&token='), "{$label}: Email change link is {$url}/account.php?action=confirm_email&token=…");
    $opened = $link !== '' ? ws_request($site['origin'] . ws_url_target($link), $reader) : ['status' => 0, 'body' => ''];
    ws_expect(in_array($opened['status'], [200, 302, 303], true), "{$label}: The email change link opens (HTTP {$opened['status']})");

    // The Remote API: discovered endpoints, created post links, and media.
    $none = [];
    $auth = ['Authorization: Bearer ' . $site['token']];
    $status = ws_request(ws_path($site, 'api/v1/status'), $none, null, $auth);
    $payload = json_decode($status['body'], true);
    ws_expect(($payload['endpoints'] ?? null) === ['status' => $url . '/api/v1/status', 'stream_posts' => $url . '/api/v1/stream/posts', 'media' => $url . '/api/v1/media', 'media_import' => $url . '/api/v1/media/import'], "{$label}: API status lists its endpoints under {$url}/api/v1/");
    $created = ws_request(ws_path($site, 'api/v1/stream/posts'), $none, (string)json_encode(['content' => 'Posted through the Remote API.', 'slug' => 'api-fixture', 'status' => 'published', 'confirm_publish' => true]), array_merge($auth, ['Content-Type: application/json']));
    $createdJson = (string)$created['body'];
    ws_expect($created['status'] === 201 && str_contains($createdJson, json_encode($url . '/stream/api-fixture/', JSON_UNESCAPED_SLASHES)) && str_contains($createdJson, json_encode($url . '/admin/edit.php?type=published&file=api-fixture.md', JSON_UNESCAPED_SLASHES)), "{$label}: A post created through the API returns its public and edit URLs under {$url}");

    $png = ws_png();
    [$body, $type] = ws_multipart('file', 'harbor-photo.png', $png, ['alt_text' => 'A harbor at dusk']);
    // The clean route. The built-in server has no rewrite rules, so it is
    // reached there through the route the shipped rules map it to.
    $upload = ws_request(ws_path($site, 'api/v1/media'), $none, $body, array_merge($auth, [$type]));
    $media = json_decode($upload['body'], true);
    $mediaUrl = (string)($media['media']['url'] ?? '');
    ws_expect($upload['status'] === 201 && str_starts_with($mediaUrl, $url . '/media/') && str_starts_with((string)($media['media']['edit_url'] ?? ''), $url . '/admin/media-edit.php?id='), "{$label}: POST {$url}/api/v1/media with a valid token uploads (HTTP {$upload['status']}" . ($upload['location'] !== '' ? ' to ' . $upload['location'] : '') . ')');
    $image = $mediaUrl !== '' ? ws_request($site['origin'] . ws_url_target($mediaUrl), $none) : ['status' => 0, 'body' => ''];
    ws_expect($image['status'] === 200 && $image['body'] !== '' && str_starts_with($image['body'], "\x89PNG"), "{$label}: The uploaded file is served from its returned URL");
    [$body, $type] = ws_multipart('file', 'harbor-photo-two.png', $png, ['alt_text' => 'A second harbor photo']);
    $direct = ws_request($url . '/api/v1/media.php', $none, $body, array_merge($auth, [$type]));
    ws_expect($direct['status'] === 201, "{$label}: POST {$url}/api/v1/media.php still uploads (HTTP {$direct['status']})");
    $import = ws_request(ws_path($site, 'api/v1/media/import'), $none, '{}', array_merge($auth, ['Content-Type: application/json']));
    $importJson = json_decode($import['body'], true);
    ws_expect($import['status'] === 422 && is_array($importJson) && (string)($importJson['error']['code'] ?? $importJson['code'] ?? '') === 'media_import_url_required', "{$label}: POST {$url}/api/v1/media/import still reaches the API (HTTP {$import['status']})");
    $get = ws_request(ws_path($site, 'api/v1/media'), $none, null, $auth);
    ws_expect($get['status'] === 405, "{$label}: GET {$url}/api/v1/media answers 405 from the API, not a redirect (HTTP {$get['status']})");

    // An Import upload over Nginx's request limit comes back as Admin →
    // Import with an explanation, through the shipped example's error_page.
    if ($site['server'] === 'nginx') {
        $owner = [];
        $login = ws_request($url . '/admin/login.php', $owner);
        ws_request($url . '/admin/login.php', $owner, ['csrf_token' => ws_token($login['body']), 'username' => 'owner', 'password' => WS_PASSWORD]);
        $importPage = ws_request($url . '/admin/import.php', $owner);
        [$body, $type] = ws_multipart('import_file', 'too-large.zip', random_bytes(3 * 1048576), ['csrf_token' => ws_token($importPage['body']), 'import_action' => 'preview', 'import_source' => 'upload']);
        $refused = ws_request($url . '/admin/import.php', $owner, $body, [$type]);
        ws_expect($refused['status'] === 413 && str_contains($refused['body'], 'The file was too large to upload') && str_contains($refused['body'], '_bonumark_stream/imports/'),
            "{$label}: An Import upload over client_max_body_size shows Admin → Import with an explanation (HTTP {$refused['status']})");
    }

    // Pagination (Work 52). With two posts a page, Load More on Home and on
    // each archive page, the archive's page addresses, and Load More on
    // search results each open the next page, under this server and folder.
    global $pdo;
    $insert = $pdo->prepare('INSERT INTO `' . $site['prefix'] . "posts` (title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, date_published, content_hash, created_at, updated_at, published_at) VALUES (?, ?, 'published', 'stream', '', ?, '{\"scheduled_at\":\"\"}', 'Stream', 'stream', ?, '2026-03-01', 'x', ?, ?, ?)");
    for ($index = 1; $index <= 5; $index++) {
        $time = sprintf('2026-03-%02d 12:00:00', $index);
        $insert->execute(['Paginated ' . $index, 'paginated-' . $index, "\nA paginated fixture post.\n", 'content/published/paginated-' . $index . '.md', $time, $time, $time]);
    }
    $pdo->prepare('INSERT INTO `' . $site['prefix'] . "settings` (setting_key, setting_value, updated_at) VALUES ('stream_posts_per_page', '2', UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = '2'")->execute();
    $cards = static function (string $html): array {
        preg_match_all('/\bdata-stream-card\b[^>]*\bdata-stream-url="([^"]*)"/', $html, $matches);
        return $matches[1];
    };
    $older = static function (string $html): string {
        return preg_match('/<div class="pagination-older"><a href="([^"]*)"/', $html, $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
    };
    $walk = static function (string $first, string $name) use ($site, $fetch, $cards, $older, &$jar): array {
        $response = $fetch($name . '-1.html', $first);
        $seen = $cards($response['body']);
        $links = [];
        $statuses = [$response['status']];
        for ($page = 2, $link = $older($response['body']); $link !== '' && $page < 10; $page++, $link = $older($response['body'])) {
            $links[] = $link;
            $response = ws_request($site['origin'] . $link, $jar);
            ws_record($site, $name . '-' . $page . '.html', $response['body']);
            $statuses[] = $response['status'];
            $seen = array_merge($seen, $cards($response['body']));
        }
        return ['cards' => $seen, 'links' => $links, 'statuses' => $statuses];
    };
    $folder = $site['layout'];
    $everyPost = [];
    foreach (['paginated-1', 'paginated-2', 'paginated-3', 'paginated-4', 'paginated-5', 'api-fixture', 'url-fixture'] as $slug) {
        $everyPost[] = $folder . '/stream/' . $slug . '/';
    }
    sort($everyPost);
    $home = $walk('', 'paginated-home');
    $badLinks = array_filter($home['links'], static fn(string $link): bool => !str_starts_with($link, $folder . '/index.php?__bonumark_route=stream&stream_page='));
    ws_expect(count($home['links']) === 3 && $badLinks === [] && array_unique($home['statuses']) === [200], "{$label}: Load More from Home opens three more pages, each under {$folder}/index.php (" . implode(' ', $home['links']) . ')');
    $listed = $home['cards'];
    sort($listed);
    ws_expect($listed === $everyPost, "{$label}: Home and its Load More pages list every post once");
    $byAddress = [];
    $addressStatuses = [];
    for ($page = 1; $page <= 5; $page++) {
        $response = $fetch('paginated-stream-page-' . $page . '.html', 'stream/page/' . $page . '/');
        $addressStatuses[] = $response['status'];
        $byAddress[] = $cards($response['body']);
    }
    ws_expect(array_unique($addressStatuses) === [200] && array_merge(...array_slice($byAddress, 0, 4)) === $home['cards'] && $byAddress[4] === $byAddress[3], "{$label}: {$url}/stream/page/N/ lists the same pages in the same order, and a page past the last shows the last");
    $search = $walk('search.php?q=paginated', 'paginated-search');
    $badLinks = array_filter($search['links'], static fn(string $link): bool => !str_starts_with($link, $folder . '/search.php?q=paginated&page='));
    $found = $search['cards'];
    sort($found);
    $paginated = array_values(array_filter($everyPost, static fn(string $path): bool => str_contains($path, '/paginated-')));
    ws_expect(count($search['links']) === 2 && $badLinks === [] && array_unique($search['statuses']) === [200] && $found === $paginated && count($search['cards']) === 5, "{$label}: Search results page two at a time, and Load More opens {$folder}/search.php?q=paginated&page=N (" . implode(' ', $search['links']) . ')');
    $first = ws_request(ws_path($site, 'sitemap.xml?page=1'), $jar);
    $second = ws_request(ws_path($site, 'sitemap.xml?page=2'), $jar);
    ws_expect($first['status'] === 200 && str_contains($first['body'], '<urlset') && $second['status'] === 404, "{$label}: sitemap.xml?page=N reaches Bonumark: page 1 of a one-file sitemap is the sitemap, page 2 answers 404 ({$first['status']}, {$second['status']})");

    if ($site['layout'] !== '') {
        $doubled = [];
        foreach ($all as $name => $content) {
            if (str_contains($content, $site['layout'] . $site['layout'] . '/')) {
                $doubled[] = $name;
            }
        }
        ws_expect($doubled === [], "{$label}: No fetched document repeats the folder (" . ($doubled === [] ? 'none' : implode(', ', $doubled)) . ')');
    }
}

$servers = [];
try {
    mkdir($work, 0755, true);
    $pdo = new PDO('mysql:host=' . getenv('BMS_DB_HOST') . ';dbname=' . getenv('BMS_DB_NAME') . ';charset=utf8mb4', (string)getenv('BMS_DB_USER'), (string)getenv('BMS_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $wanted = array_values(array_filter(array_map('trim', explode(',', (string)(getenv('BMS_WEB_SERVER_TEST_SERVERS') ?: 'builtin,apache,nginx')))));
    $required = array_values(array_filter(array_map('trim', explode(',', (string)getenv('BMS_WEB_SERVER_TEST_REQUIRE')))));
    $fpm = '';
    $socket = '';
    foreach ($wanted as $server) {
        $binary = match ($server) {
            'builtin' => PHP_BINARY,
            'apache' => ws_binary(['apache2', 'httpd']),
            'nginx' => ws_binary(['nginx']),
            default => '',
        };
        if (in_array($server, ['apache', 'nginx'], true) && $binary !== '' && $fpm === '') {
            $fpm = ws_php_fpm();
        }
        $available = $binary !== '' && ($server === 'builtin' || $fpm !== '');
        if (!$available) {
            $reason = $binary === '' ? 'not installed' : 'no PHP-FPM with pdo_mysql';
            in_array($server, $required, true) ? ws_expect(false, $server . ' is available (' . $reason . ')') : ws_skip($server . ': ' . $reason);
            continue;
        }
        $servers[$server] = $binary;
    }
    fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\nSource: {$source}\nServers: " . implode(', ', array_keys($servers)) . ($fpm !== '' ? "\nPHP-FPM: {$fpm}" : '') . "\n");
    if ((isset($servers['apache']) || isset($servers['nginx'])) && $fpm !== '') {
        $socket = ws_start_fpm($fpm);
    }
    foreach (array_keys($servers) as $server) {
        foreach (['', '/blog'] as $layout) {
            $label = $server . ($layout === '' ? ' root' : ' ' . $layout);
            fwrite(STDOUT, "\n== {$label}\n");
            try {
                $site = ws_install($server, $layout, ws_free_port());
                ws_serve($site, $fpm, $socket);
                ws_check_site($site);
            } catch (Throwable $e) {
                ws_expect(false, $label . ' ran without error (' . get_class($e) . ': ' . $e->getMessage() . ')');
            }
        }
    }
} catch (Throwable $e) {
    ws_expect(false, 'The web server test ran without error (' . get_class($e) . ': ' . $e->getMessage() . ')');
} finally {
    ws_stop_all();
    if ($pdo instanceof PDO) {
        foreach ($prefixes as $prefix) {
            $tables = $pdo->query('SHOW TABLES LIKE ' . $pdo->quote($prefix . '%'));
            foreach ($tables ? $tables->fetchAll(PDO::FETCH_COLUMN) : [] as $table) {
                if (is_string($table) && str_starts_with($table, $prefix)) {
                    $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', $table) . '`');
                }
            }
        }
    }
    if (getenv('BMS_WEB_SERVER_TEST_KEEP') === '1') {
        fwrite(STDOUT, 'Kept ' . $work . "\n");
    } else {
        ws_remove_tree($work);
    }
}

fwrite(STDOUT, "\nWeb server test: " . ($checks - count($failures)) . ' passed, ' . count($failures) . " failed.\n");
exit($failures === [] ? 0 : 1);
