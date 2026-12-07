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
 * loopback port and is stopped afterwards. The installs and servers come from
 * scripts/fixtures/disposable-site.php, which removes them when the test
 * ends, however it ends.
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
 * a server it leaves out, or that is not installed, is reported as skipped.
 * Name servers in BMS_WEB_SERVER_TEST_REQUIRE to make their absence a
 * failure.
 * BMS_WEB_SERVER_TEST_REPORT optionally names a directory that receives each
 * fetched document, with the port and per-request tokens normalized, so the
 * output of two trees can be compared byte for byte.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 * BMS_TEST_SITE_KEEP=1 keeps the files for a look afterwards.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}
require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_WEB_SERVER_TEST_SOURCE') ?: dirname(__DIR__);
$report = (string)getenv('BMS_WEB_SERVER_TEST_REPORT');
$isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
// Every request: this test's user agent, over HTTP/1.1.
const WS_HTTP = ['user_agent' => 'Bonumark Web Server Regression', 'protocol_version' => 1.1];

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

/**
 * Install one disposable site and return how to reach it. The built-in
 * server serves it at once; ws_serve() starts Apache or Nginx for it.
 */
function ws_install(string $server, string $layout): array
{
    global $source;
    $id = $server . ($layout === '' ? '-root' : '-folder');
    // The web server's own files: its configuration, logs and captured mail.
    $directory = bts_temp_dir('web-server-' . $id);
    mkdir($directory . '/mail', 0777, true);
    $sendmail = $directory . '/capture-sendmail';
    file_put_contents($sendmail, "#!/bin/sh\nn=\$(date +%s%N)\ncat > " . escapeshellarg($directory . '/mail') . "/message-\$n.eml\nexit 0\n");
    chmod($sendmail, 0755);
    $address = bts_free_address();
    // base_url and base_path exactly as the installer writes them.
    $site = bts_site_start([
        'source' => $source,
        'path' => $layout,
        'address' => $address,
        'serve' => $server === 'builtin',
        'accounts' => ['reader' => 'commenter'],
        'config' => [
            'site_name' => 'Web Server Fixture', 'public_path' => '', 'mail_transport' => 'sendmail', 'mail_sendmail_path' => $sendmail,
            // The folder install sits behind the loopback address as a listed
            // proxy, and the root install lists none, so X-Forwarded-Proto is
            // honored on one and ignored on the other.
            'trusted_proxies' => $layout === '' ? [] : ['127.0.0.1'],
        ],
    ]);
    $installed = bts_site($site);
    // The package's media folder holds only its server rules.
    foreach (['media/.htaccess', 'media/.gitkeep'] as $packaged) {
        if (is_file($source . '/' . $packaged)) {
            copy($source . '/' . $packaged, $installed['root'] . '/' . $packaged);
        }
    }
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
    $fixture = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/api.php';
        $setting = $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        foreach ((array)$arguments['settings'] as $key => $value) {
            $setting->execute([(string)$key, (string)$value]);
        }
        // Both accounts verified, with public profiles, on fixed dates.
        $pdo->exec('UPDATE `' . $prefix . "users` SET email_normalized = email, email_verified_at = '2026-01-01 00:00:00', profile_visibility = 'public', created_at = '2026-01-01 00:00:00', updated_at = '2026-01-01 00:00:00'");
        $ownerId = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $post = $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, content_hash, created_at, updated_at, published_at) VALUES (?, ?, ?, 'published', ?, ?, ?, '{}', ?, ?, ?, ?, '2026-03-01', ?, '2026-03-01 09:00:00', '2026-03-01 09:00:00', '2026-03-01 09:00:00')");
        $post->execute([$ownerId, 'URL fixture', 'url-fixture', 'stream', 'A post for URL checks.', 'A post whose links must name the right folder.', 'Stream', 'stream', 'content/published/url-fixture.md', 'stream/url-fixture/index.html', hash('sha256', 'url-fixture')]);
        $post->execute([$ownerId, 'About fixture', 'about-fixture', 'page', 'A page for URL checks.', 'A page whose links must name the right folder.', 'Page', 'page', 'content/pages/published/about-fixture.md', 'pages/about-fixture/index.html', hash('sha256', 'about-fixture')]);
        $token = bms_api_create_token('Web server fixture', ['status:read', 'stream:read', 'stream:draft', 'stream:publish', 'media:upload'], null, $ownerId);
        bts_out(['token' => $token['plain_token'], 'database' => (string)$pdo->getAttribute(PDO::ATTR_SERVER_VERSION)]);
        PHP, ['settings' => $settings]);
    return [
        'id' => $id, 'site' => $site, 'server' => $server, 'layout' => $layout, 'directory' => $directory, 'docroot' => $installed['docroot'],
        'app' => $installed['root'], 'sessions' => $installed['root'] . '/sessions', 'port' => (int)substr($address, strrpos($address, ':') + 1),
        'origin' => $installed['origin'], 'url' => $installed['base'], 'token' => (string)$fixture['token'], 'prefix' => $installed['prefix'],
        'database' => (string)$fixture['database'], 'rules' => ws_rewrite_rules($installed['root']),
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
    global $isRoot;
    $directory = bts_temp_dir('web-server-php-fpm');
    // The web servers' accounts reach the socket in it.
    chmod($directory, 0755);
    $socket = $directory . '/php-fpm.sock';
    $pool = "[global]\npid = {$directory}/php-fpm.pid\nerror_log = {$directory}/php-fpm.log\ndaemonize = no\n\n[bms]\n"
        . ($isRoot ? "user = root\ngroup = root\n" : '')
        . "listen = {$socket}\nlisten.mode = 0666\npm = static\npm.max_children = 6\ncatch_workers_output = yes\nclear_env = no\n"
        . "php_admin_value[upload_max_filesize] = 64M\nphp_admin_value[post_max_size] = 64M\nphp_admin_value[error_log] = {$directory}/php-error.log\nphp_admin_flag[log_errors] = on\n";
    file_put_contents($directory . '/php-fpm.conf', $pool);
    bts_start(array_merge([$binary, '-y', $directory . '/php-fpm.conf', '-F'], $isRoot ? ['-R'] : []), $directory . '/php-fpm.out', $directory, null, $directory . '/php-fpm.conf');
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
    if ($site['server'] === 'builtin') {
        // bts_site_start() serves it with PHP's built-in server.
        return;
    }
    $directory = $site['directory'];
    file_put_contents($site['app'] . '/.user.ini', "session.save_path = \"{$site['sessions']}\"\n");
    if ($site['server'] === 'apache') {
        file_put_contents($directory . '/apache.conf', ws_apache_config((string)$GLOBALS['servers']['apache'], $site, $socket));
        if ($isRoot) {
            ws_open_tree($directory);
            ws_open_tree($site['docroot']);
        }
        bts_start([(string)$GLOBALS['servers']['apache'], '-f', $directory . '/apache.conf', '-DFOREGROUND'], $directory . '/apache.out', $directory, null, $directory . '/apache.conf');
    } else {
        file_put_contents($directory . '/nginx.conf', ws_nginx_config($site, $socket));
        if ($isRoot) {
            ws_open_tree($directory);
            ws_open_tree($site['docroot']);
        }
        $test = [];
        $code = 0;
        exec(escapeshellarg((string)$GLOBALS['servers']['nginx']) . ' -t -e ' . escapeshellarg($directory . '/nginx-startup.log') . ' -c ' . escapeshellarg($directory . '/nginx.conf') . ' -p ' . escapeshellarg($directory) . ' 2>&1', $test, $code);
        if ($code !== 0) {
            throw new RuntimeException('nginx -t rejected the generated configuration: ' . implode(' ', $test));
        }
        bts_start([(string)$GLOBALS['servers']['nginx'], '-e', $directory . '/nginx-startup.log', '-c', $directory . '/nginx.conf', '-p', $directory], $directory . '/nginx.out', $directory, null, $directory . '/nginx.conf');
    }
    if (!bts_wait_for_address('127.0.0.1:' . $site['port'], 10.0)) {
        throw new RuntimeException($site['id'] . ' did not start on port ' . $site['port'] . '.');
    }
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
        $response = bts_http(ws_path($site, $relative), $visitor, null, WS_HTTP);
        $menus[$item] = ws_navigation($response['body']);
    }
    $labels = array_column($menus['Home'], 'label');
    // Registration is open, so the menu offers Create account.
    $expectedLabels = ['Home', 'Stream', 'About', 'Owner', 'Sign in', 'Create account'];
    $expected = ['Home' => $folder . '/', 'Stream' => $folder . '/stream/', 'About' => $folder . '/pages/about-fixture/', 'Owner' => $folder . '/profile/owner', 'Sign in' => $folder . '/account.php', 'Create account' => $folder . '/account.php#create-account'];
    bts_check($labels === $expectedLabels, "{$label}: Signed out, the menu lists each destination once: " . implode(', ', $labels));
    $differing = [];
    foreach ($menus as $page => $menu) {
        if (array_column($menu, 'label') !== $expectedLabels) {
            $differing[] = $page . ': ' . implode(', ', array_column($menu, 'label'));
        }
    }
    bts_check($differing === [], "{$label}: Every page, the home page included, shows the same menu" . ($differing === [] ? '' : ' (' . implode('; ', $differing) . ')'));
    $hrefs = array_column($menus['Home'], 'href', 'label');
    bts_check($hrefs === $expected, "{$label}: Every menu link names the folder once (" . implode(' ', $hrefs) . ')');
    $broken = [];
    foreach (array_unique(array_map(static fn(string $href): string => (string)strtok($href, '#'), $hrefs)) as $path) {
        $opened = bts_http($site['origin'] . $path, $visitor, null, WS_HTTP);
        if ($opened['status'] !== 200) {
            $broken[] = $path . ' (HTTP ' . $opened['status'] . ')';
        }
    }
    bts_check($broken === [], "{$label}: Every menu link opens with HTTP 200" . ($broken === [] ? '' : ': ' . implode(', ', $broken)));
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
    bts_check($marking === [], "{$label}: Each page marks its own menu item as current, and only that one" . ($marking === [] ? '' : ' (' . implode('; ', $marking) . ')'));

    // Signed in as the owner, Dashboard and My Profile join the menu, and My
    // Profile is the Owner item already there.
    $owner = [];
    $login = bts_http($url . '/admin/login.php', $owner, null, WS_HTTP);
    bts_http($url . '/admin/login.php', $owner, ['csrf_token' => bts_token($login['body']), 'username' => 'owner', 'password' => BTS_OWNER_PASSWORD], WS_HTTP);
    $menu = ws_navigation(bts_http(ws_path($site, ''), $owner, null, WS_HTTP)['body']);
    $hrefs = array_column($menu, 'href', 'label');
    bts_check(array_keys($hrefs) === ['Home', 'Stream', 'About', 'Owner', 'Dashboard'] && ($hrefs['Dashboard'] ?? '') === $folder . '/admin/', "{$label}: Signed in, the menu adds Dashboard at {$folder}/admin/ and leaves out My Profile, which Owner already links (" . implode(' ', $hrefs) . ')');
    $dashboard = bts_http($site['origin'] . (string)($hrefs['Dashboard'] ?? '/'), $owner, null, WS_HTTP);
    bts_check($dashboard['status'] === 200, "{$label}: The Dashboard menu link opens (HTTP {$dashboard['status']})");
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
    $sessions = static fn(): int => count(glob($site['sessions'] . '/sess_*') ?: []);
    $before = $sessions();
    $setting = [];
    foreach (['', 'stream/', 'stream/url-fixture/', 'pages/about-fixture/', 'search.php?q=fixture', 'profile/owner', 'following/', 'comments.php?slug=url-fixture', 'account.php', 'admin/login.php', 'admin/'] as $relative) {
        $visitor = [];
        $response = bts_http(ws_path($site, $relative), $visitor, null, WS_HTTP);
        $cookies = array_values(array_filter($response['headers'], static fn(string $line): bool => stripos($line, 'Set-Cookie:') === 0));
        if ($cookies !== [] || !in_array($response['status'], [200, 302, 404], true)) {
            $setting[] = '/' . $relative . ' (HTTP ' . $response['status'] . ($cookies === [] ? '' : ', ' . implode(' | ', $cookies)) . ')';
        }
    }
    clearstatcache();
    bts_check($setting === [], "{$label}: Anonymous page views send no Set-Cookie" . ($setting === [] ? '' : ': ' . implode('; ', $setting)));
    bts_check($sessions() === $before, "{$label}: Anonymous page views write no session file");

    $reader = [];
    $accountPage = bts_http($url . '/account.php', $reader, null, WS_HTTP);
    $signIn = bts_http($url . '/account.php', $reader, ['csrf_token' => bts_token($accountPage['body'], 'login'), 'action' => 'login', 'username' => 'reader', 'password' => BTS_OWNER_PASSWORD], WS_HTTP);
    $account = bts_http($url . '/account.php', $reader, null, WS_HTTP);
    bts_check($signIn['status'] === 302 && $reader !== [] && str_contains($account['body'], 'Your account'), "{$label}: Signing in on Account with the form's signed token starts a session");

    $owner = [];
    $proxied = ['X-Forwarded-Proto: https', 'Origin: https://127.0.0.1:' . $site['port']];
    $login = bts_http($url . '/admin/login.php', $owner, null, WS_HTTP + ['headers' => $proxied]);
    $signIn = bts_http($url . '/admin/login.php', $owner, ['csrf_token' => bts_token($login['body']), 'username' => 'owner', 'password' => BTS_OWNER_PASSWORD], WS_HTTP + ['headers' => $proxied]);
    $cookie = '';
    foreach ($signIn['headers'] as $line) {
        if (preg_match('/^Set-Cookie:\s*bms_session_[^=]+=[^;]+(.*)$/i', $line, $match) === 1) {
            $cookie = strtolower($match[1]);
        }
    }
    $listed = $site['layout'] !== '';
    $secure = preg_match('/;\s*secure(?:;|$)/', $cookie) === 1;
    bts_check($signIn['status'] === 302 && $cookie !== '' && $secure === $listed, "{$label}: X-Forwarded-Proto: https from " . ($listed ? 'a listed proxy is honored: the session cookie is Secure' : 'an address that is not listed is ignored: the session cookie is not Secure') . ' (' . trim($cookie, '; ') . ')');
}

/** Every check for one installed and running site. */
function ws_check_site(array $site): void
{
    $label = $site['server'] . ($site['layout'] === '' ? ' root' : ' ' . $site['layout']);
    $url = $site['url'];
    $jar = [];
    $all = [];
    $fetch = static function (string $name, string $relative) use ($site, &$jar, &$all): array {
        $response = bts_http(ws_path($site, $relative), $jar, null, WS_HTTP);
        $all[$name] = $response['body'];
        ws_record($site, $name, $response['body']);
        return $response;
    };

    // Documents and their absolute links.
    $home = $fetch('home.html', '');
    bts_check($home['status'] === 200 && ws_canonical($home['body']) === $url . '/', "{$label}: Home canonical is {$url}/");
    bts_check(ws_attribute($home['body'], 'link\s[^>]*type="application\/rss\+xml"', 'href') === $url . '/feed.xml', "{$label}: Home feed link is {$url}/feed.xml");
    $archive = $fetch('stream.html', 'stream/');
    bts_check($archive['status'] === 200 && ws_canonical($archive['body']) === $url . '/stream/', "{$label}: Stream archive canonical is {$url}/stream/");
    $post = $fetch('post.html', 'stream/url-fixture/');
    bts_check($post['status'] === 200 && ws_canonical($post['body']) === $url . '/stream/url-fixture/', "{$label}: Stream Post canonical is {$url}/stream/url-fixture/");
    bts_check(ws_attribute($post['body'], 'meta\s[^>]*property="article:author"', 'content') === $url . '/profile/owner', "{$label}: Stream Post author link is {$url}/profile/owner");
    $page = $fetch('page.html', 'pages/about-fixture/');
    bts_check($page['status'] === 200 && ws_canonical($page['body']) === $url . '/pages/about-fixture/', "{$label}: Page canonical is {$url}/pages/about-fixture/");
    $search = $fetch('search.html', 'search.php?q=fixture');
    bts_check($search['status'] === 200 && ws_canonical($search['body']) === $url . '/search.php?q=fixture', "{$label}: Search canonical is {$url}/search.php?q=fixture");
    $profile = $fetch('profile.html', 'profile/owner');
    bts_check($profile['status'] === 200 && ws_canonical($profile['body']) === $url . '/profile/owner', "{$label}: Profile canonical is {$url}/profile/owner");

    ws_check_sessions($site, $label);

    // Admin partials are included by Admin pages; a direct request is refused.
    $partials = array_map('basename', glob($site['app'] . '/admin/_*.php') ?: []);
    bts_check($partials !== [], "{$label}: The Admin partials are found");
    foreach ($partials as $partial) {
        $direct = bts_http(ws_path($site, 'admin/' . $partial), $jar, null, WS_HTTP);
        bts_check($direct['status'] === 403, "{$label}: A direct request for admin/{$partial} is refused with 403 ({$direct['status']})");
    }
    // The server rules cover admin/_*.php only. A file there without the
    // partials' own check is still refused on Apache and Nginx; the built-in
    // server has no rules. A file named _*.php elsewhere on the site is served.
    $underscoreFiles = ['admin/_rule-fixture.php' => $site['server'] === 'builtin' ? 200 : 403, '_owner-fixture.php' => 200, 'owner-folder/_owner-fixture.php' => 200];
    @mkdir($site['app'] . '/owner-folder', 0755);
    foreach ($underscoreFiles as $relative => $expected) {
        file_put_contents($site['app'] . '/' . $relative, "<?php\necho 'underscore fixture served';\n");
        $response = bts_http(ws_path($site, $relative), $jar, null, WS_HTTP);
        $served = $response['status'] === 200 && trim($response['body']) === 'underscore fixture served';
        bts_check($expected === 200 ? $served : $response['status'] === 403, "{$label}: A direct request for {$relative} " . ($expected === 200 ? 'is served' : 'is refused with 403') . " ({$response['status']})");
        unlink($site['app'] . '/' . $relative);
    }
    @rmdir($site['app'] . '/owner-folder');

    $feed = $fetch('feed.xml', 'feed.xml');
    $xml = @simplexml_load_string($feed['body']);
    $self = $xml ? (string)($xml->channel->children('http://www.w3.org/2005/Atom')->link->attributes()['href'] ?? '') : '';
    bts_check($xml !== false && (string)$xml->channel->link === $url . '/' && $self === $url . '/feed.xml' && (string)($xml->channel->item[0]->link ?? '') === $url . '/stream/url-fixture/', "{$label}: Feed channel, self, and item links name {$url}");
    $streamFeed = $fetch('stream-feed.xml', 'stream/feed.xml');
    $xml = @simplexml_load_string($streamFeed['body']);
    $self = $xml ? (string)($xml->channel->children('http://www.w3.org/2005/Atom')->link->attributes()['href'] ?? '') : '';
    bts_check($xml !== false && (string)$xml->channel->link === $url . '/stream/' && $self === $url . '/stream/feed.xml', "{$label}: Stream feed links name {$url}/stream/");

    $sitemap = $fetch('sitemap.xml', 'sitemap.xml');
    preg_match_all('#<loc>([^<]+)</loc>#', $sitemap['body'], $locations);
    $locations = array_map(static fn(string $value): string => html_entity_decode($value, ENT_QUOTES | ENT_XML1, 'UTF-8'), $locations[1]);
    sort($locations);
    $expected = [$url . '/', $url . '/pages/about-fixture/', $url . '/profile/owner', $url . '/profile/reader', $url . '/stream/', $url . '/stream/url-fixture/'];
    sort($expected);
    bts_check($sitemap['status'] === 200 && $locations === $expected, "{$label}: Sitemap lists Home, Stream, the post, the Page, and both public Profiles under {$url}");
    $robots = $fetch('robots.txt', 'robots.txt');
    bts_check($robots['status'] === 200 && str_contains($robots['body'], "Sitemap: {$url}/sitemap.xml\n"), "{$label}: robots.txt names {$url}/sitemap.xml");

    // The feeds, the sitemap, and robots.txt start no session, so they set no
    // cookie and caches may keep them. The web server must not add a second
    // expiry, as Apache's mod_expires does to a response that names none.
    $uncacheable = [];
    foreach (['feed.xml', 'stream/feed.xml', 'sitemap.xml', 'sitemap.xsl', 'robots.txt'] as $relative) {
        $fresh = [];
        $response = bts_http(ws_path($site, $relative), $fresh, null, WS_HTTP);
        $lines = static fn(string $name): array => array_values(array_map(static fn(string $line): string => trim(substr($line, strlen($name) + 1)), array_filter($response['headers'], static fn(string $line): bool => stripos($line, $name . ':') === 0)));
        $cookies = $lines('Set-Cookie');
        $control = $lines('Cache-Control');
        $expires = $lines('Expires');
        if ($response['status'] !== 200 || $cookies !== [] || $control !== ['public, max-age=300'] || count($expires) !== 1 || (int)strtotime($expires[0]) <= time()) {
            $uncacheable[] = $relative . ' (HTTP ' . $response['status'] . ($cookies === [] ? '' : ', sets a cookie') . ', Cache-Control: ' . implode(' | ', $control) . ', Expires: ' . implode(' | ', $expires) . ')';
        }
    }
    bts_check($uncacheable === [], "{$label}: The feeds, the sitemap, and robots.txt set no cookie and may be cached for five minutes" . ($uncacheable === [] ? '' : ': ' . implode('; ', $uncacheable)));

    ws_check_navigation($site, $label);

    // Emailed links: verification, password reset, and email change.
    $mailDir = $site['directory'] . '/mail';
    $visitor = [];
    $accountPage = bts_http($url . '/account.php', $visitor, null, WS_HTTP);
    $before = ws_mail_files($mailDir);
    bts_http($url . '/account.php', $visitor, ['csrf_token' => bts_token($accountPage['body'], 'register'), 'action' => 'register', 'company_url' => '', 'username' => 'newreader', 'display_name' => 'New Reader', 'email' => 'newreader@example.test', 'password' => 'New-Reader-Pass-49!', 'confirm_password' => 'New-Reader-Pass-49!'], WS_HTTP);
    $link = ws_mail_link(array_diff(ws_mail_files($mailDir), $before), 'verify');
    bts_check($link !== '' && str_starts_with($link, $url . '/account.php?action=verify&token='), "{$label}: Email verification link is {$url}/account.php?action=verify&token=…");
    $opened = $link !== '' ? bts_http($site['origin'] . ws_url_target($link), $visitor, null, WS_HTTP) : ['status' => 0, 'body' => ''];
    bts_check(in_array($opened['status'], [200, 302, 303], true) && stripos($opened['body'], 'not found') === false, "{$label}: The verification link opens (HTTP {$opened['status']})");

    $visitor = [];
    $accountPage = bts_http($url . '/account.php?action=forgot', $visitor, null, WS_HTTP);
    $before = ws_mail_files($mailDir);
    bts_http($url . '/account.php', $visitor, ['csrf_token' => bts_token($accountPage['body'], 'forgot_password'), 'action' => 'forgot_password', 'username_or_email' => 'reader'], WS_HTTP);
    $link = ws_mail_link(array_diff(ws_mail_files($mailDir), $before), 'reset');
    bts_check($link !== '' && str_starts_with($link, $url . '/account.php?action=reset&token='), "{$label}: Password reset link is {$url}/account.php?action=reset&token=…");
    $opened = $link !== '' ? bts_http($site['origin'] . ws_url_target($link), $visitor, null, WS_HTTP) : ['status' => 0, 'body' => ''];
    bts_check($opened['status'] === 200 && str_contains($opened['body'], 'name="password"'), "{$label}: The password reset link opens the reset form");

    $reader = [];
    $accountPage = bts_http($url . '/account.php', $reader, null, WS_HTTP);
    bts_http($url . '/account.php', $reader, ['csrf_token' => bts_token($accountPage['body']), 'action' => 'login', 'username' => 'reader', 'password' => BTS_OWNER_PASSWORD], WS_HTTP);
    $accountPage = bts_http($url . '/account.php', $reader, null, WS_HTTP);
    $before = ws_mail_files($mailDir);
    bts_http($url . '/account.php', $reader, ['csrf_token' => bts_token($accountPage['body']), 'action' => 'account_details', 'username' => 'reader', 'display_name' => 'Reader', 'email' => 'reader-new@example.test', 'current_password' => BTS_OWNER_PASSWORD], WS_HTTP);
    $link = ws_mail_link(array_diff(ws_mail_files($mailDir), $before), 'confirm_email');
    bts_check($link !== '' && str_starts_with($link, $url . '/account.php?action=confirm_email&token='), "{$label}: Email change link is {$url}/account.php?action=confirm_email&token=…");
    $opened = $link !== '' ? bts_http($site['origin'] . ws_url_target($link), $reader, null, WS_HTTP) : ['status' => 0, 'body' => ''];
    bts_check(in_array($opened['status'], [200, 302, 303], true), "{$label}: The email change link opens (HTTP {$opened['status']})");

    // The Remote API: discovered endpoints, created post links, and media.
    $none = [];
    $auth = ['Authorization: Bearer ' . $site['token']];
    $status = bts_http(ws_path($site, 'api/v1/status'), $none, null, WS_HTTP + ['headers' => $auth]);
    $payload = json_decode($status['body'], true);
    bts_check(($payload['endpoints'] ?? null) === ['status' => $url . '/api/v1/status', 'stream_posts' => $url . '/api/v1/stream/posts', 'media' => $url . '/api/v1/media', 'media_import' => $url . '/api/v1/media/import'], "{$label}: API status lists its endpoints under {$url}/api/v1/");
    $created = bts_http(ws_path($site, 'api/v1/stream/posts'), $none, null, WS_HTTP + ['body' => (string)json_encode(['content' => 'Posted through the Remote API.', 'slug' => 'api-fixture', 'status' => 'published', 'confirm_publish' => true]), 'headers' => array_merge($auth, ['Content-Type: application/json'])]);
    $createdJson = (string)$created['body'];
    bts_check($created['status'] === 201 && str_contains($createdJson, json_encode($url . '/stream/api-fixture/', JSON_UNESCAPED_SLASHES)) && str_contains($createdJson, json_encode($url . '/admin/edit.php?type=published&file=api-fixture.md', JSON_UNESCAPED_SLASHES)), "{$label}: A post created through the API returns its public and edit URLs under {$url}");

    $png = ws_png();
    // The clean route. The built-in server has no rewrite rules, so it is
    // reached there through the route the shipped rules map it to.
    $upload = bts_http(ws_path($site, 'api/v1/media'), $none, ['alt_text' => 'A harbor at dusk'], WS_HTTP + ['headers' => $auth, 'files' => ['file' => ['harbor-photo.png', 'image/png', $png]]]);
    $media = json_decode($upload['body'], true);
    $mediaUrl = (string)($media['media']['url'] ?? '');
    bts_check($upload['status'] === 201 && str_starts_with($mediaUrl, $url . '/media/') && str_starts_with((string)($media['media']['edit_url'] ?? ''), $url . '/admin/media-edit.php?id='), "{$label}: POST {$url}/api/v1/media with a valid token uploads (HTTP {$upload['status']}" . ($upload['location'] !== '' ? ' to ' . $upload['location'] : '') . ')');
    $image = $mediaUrl !== '' ? bts_http($site['origin'] . ws_url_target($mediaUrl), $none, null, WS_HTTP) : ['status' => 0, 'body' => ''];
    bts_check($image['status'] === 200 && $image['body'] !== '' && str_starts_with($image['body'], "\x89PNG"), "{$label}: The uploaded file is served from its returned URL");
    $direct = bts_http($url . '/api/v1/media.php', $none, ['alt_text' => 'A second harbor photo'], WS_HTTP + ['headers' => $auth, 'files' => ['file' => ['harbor-photo-two.png', 'image/png', $png]]]);
    bts_check($direct['status'] === 201, "{$label}: POST {$url}/api/v1/media.php still uploads (HTTP {$direct['status']})");
    $import = bts_http(ws_path($site, 'api/v1/media/import'), $none, null, WS_HTTP + ['body' => '{}', 'headers' => array_merge($auth, ['Content-Type: application/json'])]);
    $importJson = json_decode($import['body'], true);
    bts_check($import['status'] === 422 && is_array($importJson) && (string)($importJson['error']['code'] ?? $importJson['code'] ?? '') === 'media_import_url_required', "{$label}: POST {$url}/api/v1/media/import still reaches the API (HTTP {$import['status']})");
    $get = bts_http(ws_path($site, 'api/v1/media'), $none, null, WS_HTTP + ['headers' => $auth]);
    bts_check($get['status'] === 405, "{$label}: GET {$url}/api/v1/media answers 405 from the API, not a redirect (HTTP {$get['status']})");

    // An Import upload over Nginx's request limit comes back as Admin →
    // Import with an explanation, through the shipped example's error_page.
    if ($site['server'] === 'nginx') {
        $owner = [];
        $login = bts_http($url . '/admin/login.php', $owner, null, WS_HTTP);
        bts_http($url . '/admin/login.php', $owner, ['csrf_token' => bts_token($login['body']), 'username' => 'owner', 'password' => BTS_OWNER_PASSWORD], WS_HTTP);
        $importPage = bts_http($url . '/admin/import.php', $owner, null, WS_HTTP);
        $refused = bts_http($url . '/admin/import.php', $owner, ['csrf_token' => bts_token($importPage['body']), 'import_action' => 'preview', 'import_source' => 'upload'], WS_HTTP + ['files' => ['import_file' => ['too-large.zip', 'image/png', random_bytes(3 * 1048576)]]]);
        bts_check($refused['status'] === 413 && str_contains($refused['body'], 'The file was too large to upload') && str_contains($refused['body'], '_bonumark_stream/imports/'),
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
            $response = bts_http($site['origin'] . $link, $jar, null, WS_HTTP);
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
    bts_check(count($home['links']) === 3 && $badLinks === [] && array_unique($home['statuses']) === [200], "{$label}: Load More from Home opens three more pages, each under {$folder}/index.php (" . implode(' ', $home['links']) . ')');
    $listed = $home['cards'];
    sort($listed);
    bts_check($listed === $everyPost, "{$label}: Home and its Load More pages list every post once");
    $byAddress = [];
    $addressStatuses = [];
    for ($page = 1; $page <= 5; $page++) {
        $response = $fetch('paginated-stream-page-' . $page . '.html', 'stream/page/' . $page . '/');
        $addressStatuses[] = $response['status'];
        $byAddress[] = $cards($response['body']);
    }
    bts_check(array_unique($addressStatuses) === [200] && array_merge(...array_slice($byAddress, 0, 4)) === $home['cards'] && $byAddress[4] === $byAddress[3], "{$label}: {$url}/stream/page/N/ lists the same pages in the same order, and a page past the last shows the last");
    $search = $walk('search.php?q=paginated', 'paginated-search');
    $badLinks = array_filter($search['links'], static fn(string $link): bool => !str_starts_with($link, $folder . '/search.php?q=paginated&page='));
    $found = $search['cards'];
    sort($found);
    $paginated = array_values(array_filter($everyPost, static fn(string $path): bool => str_contains($path, '/paginated-')));
    bts_check(count($search['links']) === 2 && $badLinks === [] && array_unique($search['statuses']) === [200] && $found === $paginated && count($search['cards']) === 5, "{$label}: Search results page two at a time, and Load More opens {$folder}/search.php?q=paginated&page=N (" . implode(' ', $search['links']) . ')');
    $first = bts_http(ws_path($site, 'sitemap.xml?page=1'), $jar, null, WS_HTTP);
    $second = bts_http(ws_path($site, 'sitemap.xml?page=2'), $jar, null, WS_HTTP);
    bts_check($first['status'] === 200 && str_contains($first['body'], '<urlset') && $second['status'] === 404, "{$label}: sitemap.xml?page=N reaches Bonumark: page 1 of a one-file sitemap is the sitemap, page 2 answers 404 ({$first['status']}, {$second['status']})");

    if ($site['layout'] !== '') {
        $doubled = [];
        foreach ($all as $name => $content) {
            if (str_contains($content, $site['layout'] . $site['layout'] . '/')) {
                $doubled[] = $name;
            }
        }
        bts_check($doubled === [], "{$label}: No fetched document repeats the folder (" . ($doubled === [] ? 'none' : implode(', ', $doubled)) . ')');
    }
}

$servers = [];
try {
    $pdo = bts_pdo();
    $wanted = array_values(array_filter(array_map('trim', explode(',', (string)(getenv('BMS_WEB_SERVER_TEST_SERVERS') ?: 'builtin,apache,nginx')))));
    $required = array_values(array_filter(array_map('trim', explode(',', (string)getenv('BMS_WEB_SERVER_TEST_REQUIRE')))));
    $fpm = '';
    $socket = '';
    foreach (['builtin', 'apache', 'nginx'] as $server) {
        if (!in_array($server, $wanted, true)) {
            in_array($server, $required, true) ? bts_check(false, $server . ' is tested (BMS_WEB_SERVER_TEST_SERVERS leaves it out)') : bts_skip($server, 'BMS_WEB_SERVER_TEST_SERVERS leaves it out.');
        }
    }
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
            in_array($server, $required, true) ? bts_check(false, $server . ' is available (' . $reason . ')') : bts_skip($server, $reason);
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
                $site = ws_install($server, $layout);
                ws_serve($site, $fpm, $socket);
                ws_check_site($site);
            } catch (Throwable $e) {
                bts_check(false, $label . ' ran without error (' . get_class($e) . ': ' . $e->getMessage() . ')');
            }
        }
    }
} catch (Throwable $e) {
    bts_check(false, 'The web server test ran without error (' . get_class($e) . ': ' . $e->getMessage() . ')');
}

bts_finish('Web server test');
