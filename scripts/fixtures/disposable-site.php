<?php
/**
 * Shared harness for HTTP regression tests that need a disposable install.
 *
 * bts_site_start() copies an application tree into a new temporary
 * directory, writes a configuration with a random table prefix, installs the
 * schema and an owner account through the install's own code, and serves the
 * copy with PHP's built-in server on a free loopback port. bts_site_stop()
 * stops the server and removes the directory and every table with that
 * prefix. Nothing else is touched: no installed site, no system service.
 *
 * The application tree is the checkout the test runs from unless the test
 * passes another one, for example a checkout of an earlier commit, so a test
 * can show what that tree does. Never point it at an installed site.
 *
 * Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. CLI only.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

const BTS_OWNER_PASSWORD = 'Disposable-Owner-Pass-51!';

$GLOBALS['bts_checks'] = 0;
$GLOBALS['bts_failures'] = [];
$GLOBALS['bts_sites'] = [];

function bts_require_database(): void
{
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
}

function bts_check(bool $condition, string $label): bool
{
    $GLOBALS['bts_checks']++;
    fwrite(STDOUT, ($condition ? 'PASS ' : 'FAIL ') . $label . "\n");
    if (!$condition) {
        $GLOBALS['bts_failures'][] = $label;
    }
    return $condition;
}

/** Run one section; an unexpected exception is reported as one failure. */
function bts_section(string $label, callable $callback): void
{
    fwrite(STDOUT, "\n== {$label}\n");
    try {
        $callback();
    } catch (Throwable $e) {
        bts_check(false, $label . ' ran without error (' . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    }
}

/** Stop every site, print the summary, and exit with the test result. */
function bts_finish(string $name): never
{
    foreach (array_keys($GLOBALS['bts_sites']) as $id) {
        bts_site_stop((string)$id);
    }
    $failed = count($GLOBALS['bts_failures']);
    fwrite(STDOUT, "\n{$name}: " . ($GLOBALS['bts_checks'] - $failed) . " passed, {$failed} failed.\n");
    exit($failed === 0 && $GLOBALS['bts_checks'] > 0 ? 0 : 1);
}

function bts_remove_tree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        $file->isDir() && !$file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
    }
    @rmdir($path);
}

function bts_pdo(): PDO
{
    static $pdo = null;
    if (!$pdo instanceof PDO) {
        $pdo = new PDO('mysql:host=' . getenv('BMS_DB_HOST') . ';dbname=' . getenv('BMS_DB_NAME') . ';charset=utf8mb4', (string)getenv('BMS_DB_USER'), (string)getenv('BMS_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec("SET time_zone = '+00:00'");
    }
    return $pdo;
}

/** Copy an application tree, leaving out anything an installed checkout may hold. */
function bts_copy_tree(string $source, string $target): void
{
    $skip = ['.git', '_bonumark_stream/config.php', '_bonumark_stream/installed.lock', '_bonumark_stream/data', '_bonumark_stream/tmp',
        '_bonumark_stream/backups', '_bonumark_stream/import-staging', '_bonumark_stream/content', 'media', 'index.html', 'stream',
        'feed.xml', 'sitemap.xml', 'sitemap.xsl', 'robots.txt', 'node_modules'];
    $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS), static function (SplFileInfo $file) use ($source, $skip): bool {
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($source) + 1));
        return !$file->isLink() && !in_array($relative, $skip, true)
            && preg_match('/\.(?:log|sql|sqlite|zip|tar|tar\.gz|tgz)$/i', $relative) !== 1;
    }), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($iterator as $file) {
        $path = $target . substr($file->getPathname(), strlen($source));
        $file->isDir() ? @mkdir($path, 0700, true) : copy($file->getPathname(), $path);
    }
}

function bts_free_address(): string
{
    $listener = stream_socket_server('tcp://127.0.0.1:0', $error, $message);
    if ($listener === false) {
        throw new RuntimeException('Cannot reserve a loopback port: ' . $message);
    }
    $address = (string)stream_socket_get_name($listener, false);
    fclose($listener);
    return $address;
}

/**
 * Start a disposable install and return its id.
 *
 * Options: source (application tree), timezone (site timezone), config
 * (extra configuration values), install (false to leave the database empty
 * for installer tests), php_ini (extra -d settings for the server),
 * request_hook (a PHP file the router includes at the start of every
 * request). PHP's built-in server applies auto_prepend_file only to the
 * files a router passes through, and the router's own shutdown functions
 * run before such a file, so a hook that inspects a page uses request_hook
 * for clean routes and php_ini auto_prepend_file for files such as
 * admin/*.php. id (s and 8 hex digits) and address (127.0.0.1:port) fix the
 * table prefix, folder and port, so two trees can be served at the same
 * address one after the other.
 */
function bts_site_start(array $options = []): string
{
    bts_require_database();
    $id = (string)($options['id'] ?? ('s' . bin2hex(random_bytes(4))));
    if (preg_match('/^s[0-9a-f]{8}$/D', $id) !== 1 || isset($GLOBALS['bts_sites'][$id])) {
        throw new InvalidArgumentException('A site id is s and 8 hex digits, not already in use.');
    }
    $source = rtrim((string)($options['source'] ?? dirname(__DIR__, 2)), '/');
    // The folder the site is installed in, such as /blog; '' for the root.
    $path = (string)($options['path'] ?? '');
    if ($path !== '' && preg_match('#^/[a-z0-9-]+$#D', $path) !== 1) {
        throw new InvalidArgumentException('A site folder is one name after a slash, such as /blog.');
    }
    $docroot = sys_get_temp_dir() . '/bms-test-site-' . $id;
    $root = $docroot . $path;
    $prefix = 'bms_t' . substr($id, 1) . '_';
    mkdir($root, 0700, true);
    bts_copy_tree($source, $root);
    foreach (['sessions', 'media', '_bonumark_stream/tmp', '_bonumark_stream/data', '_bonumark_stream/backups', '_bonumark_stream/content/published'] as $directory) {
        if (!is_dir($root . '/' . $directory)) {
            mkdir($root . '/' . $directory, 0700, true);
        }
    }
    $address = (string)($options['address'] ?? bts_free_address());
    $base = 'http://' . $address . $path;
    $site = ['id' => $id, 'source' => $source, 'root' => $root, 'docroot' => $docroot, 'path' => $path, 'prefix' => $prefix, 'address' => $address, 'origin' => 'http://' . $address, 'base' => $base, 'process' => null];
    $GLOBALS['bts_sites'][$id] = $site;

    if (($options['install'] ?? true) !== false) {
        $config = array_merge([
            'site_name' => 'Disposable Test Site', 'site_tagline' => 'Disposable', 'site_admin_email' => 'owner@example.test',
            'timezone' => (string)($options['timezone'] ?? 'UTC'), 'base_url' => $base, 'base_path' => $path, 'security_salt' => bin2hex(random_bytes(24)),
            'scheduled_tasks_public_traffic_enabled' => '0', 'scheduled_tasks_heartbeat_enabled' => '0',
            'activitypub_enabled' => '0', 'pwa_enabled' => '0', 'mail_transport' => 'disabled', 'remote_media_import_enabled' => '0',
        ], (array)($options['config'] ?? []));
        $config['database'] = ['host' => (string)getenv('BMS_DB_HOST'), 'name' => (string)getenv('BMS_DB_NAME'),
            'user' => (string)getenv('BMS_DB_USER'), 'password' => (string)getenv('BMS_DB_PASS'), 'charset' => 'utf8mb4', 'prefix' => $prefix];
        file_put_contents($root . '/_bonumark_stream/config.php', "<?php\nreturn " . var_export($config, true) . ";\n");
        touch($root . '/_bonumark_stream/installed.lock');
        bts_run($id, <<<'PHP'
            bms_database_require_supported($pdo);
            bms_install_schema($pdo, $prefix);
            $insert = $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
            foreach (bms_config() as $key => $value) {
                if (is_string($value) && $key !== 'mail_sendmail_path') {
                    $insert->execute([$key, $value]);
                }
            }
            $pdo->prepare('INSERT INTO `' . $prefix . "users` (username, display_name, email, email_verified_at, password_hash, role, status, created_at, updated_at) VALUES ('owner', 'Owner', 'owner@example.test', UTC_TIMESTAMP(), ?, 'admin', 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
                ->execute([password_hash((string)$arguments['password'], PASSWORD_DEFAULT)]);
            bts_out(['owner_id' => (int)$pdo->lastInsertId()]);
            PHP, ['password' => BTS_OWNER_PASSWORD]);
    }

    $ini = ['session.save_path=' . $root . '/sessions', 'upload_max_filesize=64M', 'post_max_size=64M'];
    foreach ((array)($options['php_ini'] ?? []) as $setting) {
        $ini[] = (string)$setting;
    }
    $command = [PHP_BINARY];
    foreach ($ini as $setting) {
        $command[] = '-d';
        $command[] = $setting;
    }
    $router = $docroot . '-router.php';
    file_put_contents($router, bts_router_source($root, (string)($options['request_hook'] ?? ''), $path));
    $GLOBALS['bts_sites'][$id]['router'] = $router;
    array_push($command, '-S', $address, '-t', $docroot, $router);
    $GLOBALS['bts_sites'][$id]['command'] = $command;
    bts_server_launch($id);
    return $id;
}

/** Start the site's loopback server with its command, and wait until it answers. */
function bts_server_launch(string $id): void
{
    $site = bts_site($id);
    $environment = array_merge(getenv(), ['PHP_CLI_SERVER_WORKERS' => '4']);
    $process = proc_open($site['command'], [0 => ['pipe', 'r'], 1 => ['file', $site['root'] . '/http.log', 'a'], 2 => ['file', $site['root'] . '/http.log', 'a']], $pipes, $site['root'], $environment);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start the loopback PHP server.');
    }
    fclose($pipes[0]);
    $GLOBALS['bts_sites'][$id]['process'] = $process;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $socket = @stream_socket_client('tcp://' . $site['address'], $error, $message, 0.1);
        if ($socket !== false) {
            fclose($socket);
            return;
        }
        usleep(100000);
    }
    throw new RuntimeException('The loopback PHP server did not start.');
}

/**
 * Stop the site's loopback server and start it again with all its workers,
 * as a host restarts PHP. PHP's built-in server also answers requests from
 * its first process, and its workers end with that process, so a test that
 * stops the process of a request restarts the server afterwards.
 */
function bts_site_restart(string $id): void
{
    $site = bts_site($id);
    if (is_resource($site['process'])) {
        proc_terminate($site['process']);
        proc_close($site['process']);
    }
    // The workers end with the first process; wait until none answers.
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $socket = @stream_socket_client('tcp://' . $site['address'], $error, $message, 0.1);
        if ($socket === false) {
            break;
        }
        fclose($socket);
        usleep(50000);
    }
    bts_server_launch($id);
}

/**
 * A router for PHP's built-in server that applies the shipped Apache rules:
 * the private folders and dot files are refused, and clean routes such as
 * /stream/<slug>/ and /feed.xml reach index.php. Other files are served as
 * they are. For a site in a folder ($path, such as /blog), the rules apply
 * below that folder and other addresses are not found.
 */
function bts_router_source(string $root, string $requestHook = '', string $path = ''): string
{
    $rules = [];
    foreach (file($root . '/.htaccess') ?: [] as $line) {
        if (preg_match('/^\s*RewriteRule\s+(\S+)\s+(index\.php\?\S+)\s+\[/', $line, $match) === 1) {
            $rules[] = [$match[1], $match[2]];
        }
    }
    return "<?php\n// Disposable test router: the shipped Apache rules on PHP's built-in server.\n"
        . ($requestHook !== '' ? 'require ' . var_export($requestHook, true) . ";\n" : '')
        . '$rules = ' . var_export($rules, true) . ";\n"
        . '$folder = ' . var_export($path, true) . ";\n" . <<<'PHP'
        $root = rtrim((string)$_SERVER['DOCUMENT_ROOT'], '/') . $folder;
        $requested = rawurldecode((string)parse_url((string)$_SERVER['REQUEST_URI'], PHP_URL_PATH));
        if ($folder !== '') {
            if ($requested !== $folder && !str_starts_with($requested, $folder . '/')) {
                http_response_code(404);
                echo 'Not Found';
                return true;
            }
            $requested = substr($requested, strlen($folder));
        }
        $relative = ltrim($requested, '/');
        // The private folders and dot files the shipped .htaccess files deny.
        if (preg_match('#^(?:_bonumark_stream|scripts)(?:/|$)|(?:^|/)\.(?!well-known(?:/|$))#', $relative) === 1) {
            http_response_code(403);
            echo 'Forbidden';
            return true;
        }
        if ($relative !== '' && (is_file($root . '/' . $relative) || is_file($root . '/' . rtrim($relative, '/') . '/index.php'))) {
            return false;
        }
        foreach ($rules as [$pattern, $target]) {
            if (preg_match('#' . str_replace('#', '\#', $pattern) . '#', $relative, $match) !== 1) {
                continue;
            }
            $target = preg_replace_callback('/\$(\d)/', static fn(array $group): string => (string)($match[(int)$group[1]] ?? ''), $target);
            parse_str((string)parse_url($target, PHP_URL_QUERY), $rewritten);
            $_GET = array_merge($rewritten, $_GET);
            $_REQUEST = array_merge($_GET, $_POST);
            $_SERVER['SCRIPT_NAME'] = $folder . '/index.php';
            $_SERVER['PHP_SELF'] = $folder . '/index.php';
            $_SERVER['SCRIPT_FILENAME'] = $root . '/index.php';
            chdir($root);
            require $root . '/index.php';
            return true;
        }
        return false;
        PHP;
}

function bts_site(string $id): array
{
    if (!isset($GLOBALS['bts_sites'][$id])) {
        throw new RuntimeException('Unknown test site ' . $id . '.');
    }
    return $GLOBALS['bts_sites'][$id];
}

function bts_site_stop(string $id): void
{
    $site = $GLOBALS['bts_sites'][$id] ?? null;
    if ($site === null) {
        return;
    }
    unset($GLOBALS['bts_sites'][$id]);
    if (is_resource($site['process'])) {
        proc_terminate($site['process']);
        proc_close($site['process']);
    }
    try {
        $pdo = bts_pdo();
        $tables = $pdo->query('SHOW TABLES LIKE ' . $pdo->quote(str_replace('_', '\\_', $site['prefix']) . '%'));
        foreach ($tables ? $tables->fetchAll(PDO::FETCH_COLUMN) : [] as $table) {
            if (is_string($table) && str_starts_with($table, $site['prefix'])) {
                $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', $table) . '`');
            }
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'Could not remove the test tables: ' . $e->getMessage() . "\n");
    }
    if (isset($site['router'])) {
        @unlink($site['router']);
    }
    if (getenv('BMS_TEST_SITE_KEEP') === '1') {
        fwrite(STDOUT, 'Kept ' . $site['root'] . "\n");
        return;
    }
    bts_remove_tree($site['docroot'] ?? $site['root']);
}

/**
 * Run PHP code inside the install's own application code, as a CLI command.
 * The code sees $pdo, $prefix and $arguments, and reports with bts_out().
 */
function bts_run(string $id, string $code, array $arguments = []): mixed
{
    $site = bts_site($id);
    $file = $site['root'] . '/bts-fixture-' . bin2hex(random_bytes(4)) . '.php';
    $preamble = "<?php\ndeclare(strict_types=1);\nif (PHP_SAPI !== 'cli') { exit; }\n"
        . "require __DIR__ . '/_bonumark_stream/app/database.php';\n"
        // Earlier builds, such as v0.5.0, have no site timezone.
        . "if (function_exists('bms_apply_site_timezone')) { bms_apply_site_timezone(); }\n"
        . "\$arguments = json_decode((string)(\$argv[1] ?? '[]'), true) ?: [];\n"
        . "\$pdo = bms_db();\n\$prefix = bms_table_prefix();\n"
        . "function bts_out(mixed \$value): void { echo json_encode(\$value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); }\n";
    file_put_contents($file, $preamble . $code . "\n");
    try {
        $process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', $file, json_encode($arguments)], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $site['root']);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start a fixture command.');
        }
        fclose($pipes[0]);
        $output = (string)stream_get_contents($pipes[1]);
        $errors = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
    } finally {
        @unlink($file);
    }
    if ($status !== 0) {
        throw new RuntimeException('Fixture command failed: ' . trim($errors . ' ' . $output));
    }
    return $output === '' ? null : json_decode($output, true);
}

/**
 * One HTTP request to a site. $form posts urlencoded fields; $options['files']
 * (name => [filename, content type, bytes]) posts multipart instead, and
 * $options['user_agent'] replaces the default User-Agent.
 *
 * @return array{status:int,headers:list<string>,body:string,location:string}
 */
function bts_request(string $id, string $path, array &$cookies, ?array $form = null, array $options = []): array
{
    $site = bts_site($id);
    $headers = ['User-Agent: ' . (string)($options['user_agent'] ?? 'Bonumark Disposable Site Regression'), 'Connection: close'];
    foreach ((array)($options['headers'] ?? []) as $header) {
        $headers[] = (string)$header;
    }
    if ($cookies !== []) {
        $headers[] = 'Cookie: ' . implode('; ', array_map(static fn(string $key, string $value): string => $key . '=' . $value, array_keys($cookies), $cookies));
    }
    $http = ['method' => (string)($options['method'] ?? ($form === null && empty($options['files']) ? 'GET' : 'POST')), 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => (int)($options['timeout'] ?? 60)];
    if (!empty($options['files'])) {
        $boundary = 'bts-' . bin2hex(random_bytes(12));
        $body = '';
        foreach ((array)$form as $key => $value) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$key}\"\r\n\r\n{$value}\r\n";
        }
        foreach ($options['files'] as $key => [$filename, $type, $bytes]) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$key}\"; filename=\"{$filename}\"\r\nContent-Type: {$type}\r\n\r\n{$bytes}\r\n";
        }
        $body .= "--{$boundary}--\r\n";
        $headers[] = 'Content-Type: multipart/form-data; boundary=' . $boundary;
        $http['content'] = $body;
    } elseif ($form !== null) {
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        $http['content'] = http_build_query($form);
    } elseif (isset($options['body'])) {
        // A raw body, such as JSON; the caller sends its Content-Type.
        $http['content'] = (string)$options['body'];
    }
    $http['header'] = implode("\r\n", $headers);
    $stream = @fopen($site['base'] . $path, 'r', false, stream_context_create(['http' => $http]));
    if ($stream === false) {
        throw new RuntimeException('HTTP request failed: ' . $path);
    }
    $body = (string)stream_get_contents($stream);
    $meta = stream_get_meta_data($stream);
    fclose($stream);
    $lines = array_values(array_map('strval', (array)($meta['wrapper_data'] ?? [])));
    // With redirects off, wrapper_data holds exactly one response.
    preg_match('/^HTTP\/\S+\s+(\d{3})/', $lines[0] ?? '', $status);
    $location = '';
    foreach ($lines as $line) {
        if (preg_match('/^Set-Cookie:\s*([^=;]+)=([^;]*)/i', $line, $match)) {
            if ($match[2] === '' || $match[2] === 'deleted') {
                unset($cookies[$match[1]]);
            } else {
                $cookies[$match[1]] = $match[2];
            }
        }
        if (stripos($line, 'Location:') === 0) {
            $location = trim(substr($line, 9));
        }
    }
    return ['status' => (int)($status[1] ?? 0), 'headers' => $lines, 'body' => $body, 'location' => $location];
}

/** The value of one response header, or '' when it was not sent. */
function bts_header(array $response, string $name): string
{
    foreach ($response['headers'] as $line) {
        if (stripos($line, $name . ':') === 0) {
            return trim(substr($line, strlen($name) + 1));
        }
    }
    return '';
}

/** The first form's token, or with $action, the token of the form whose hidden action is $action. */
function bts_token(string $html, string $action = ''): string
{
    $pattern = $action === '' ? '/name="csrf_token"\s+value="([^"]+)"/' : '/name="csrf_token"\s+value="([^"]+)">\s*<input type="hidden" name="action" value="' . preg_quote($action, '/') . '"/';
    if (!preg_match($pattern, $html, $match)) {
        throw new RuntimeException('Missing CSRF token in rendered form.');
    }
    return html_entity_decode($match[1], ENT_QUOTES, 'UTF-8');
}

/** Sign in through the Admin login form and return the session cookies. */
function bts_login(string $id, string $username = 'owner', string $password = BTS_OWNER_PASSWORD): array
{
    $cookies = [];
    $form = bts_request($id, '/admin/login.php', $cookies);
    $result = bts_request($id, '/admin/login.php', $cookies, ['csrf_token' => bts_token($form['body']), 'username' => $username, 'password' => $password]);
    if ($result['status'] !== 302) {
        throw new RuntimeException('Could not sign in as ' . $username . ' (HTTP ' . $result['status'] . ').');
    }
    return $cookies;
}

/** Every named field of the first form that contains $marker, as a browser submits it. */
function bts_form_fields(string $html, string $marker): array
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    $xpath = new DOMXPath($document);
    foreach ($document->getElementsByTagName('form') as $form) {
        if (!str_contains($document->saveHTML($form), $marker)) {
            continue;
        }
        $fields = [];
        foreach ($xpath->query('.//input[@name] | .//textarea[@name] | .//select[@name]', $form) as $element) {
            $name = $element->getAttribute('name');
            $tag = strtolower($element->nodeName);
            if ($tag === 'input') {
                $type = strtolower($element->getAttribute('type'));
                if ((in_array($type, ['checkbox', 'radio'], true) && !$element->hasAttribute('checked')) || in_array($type, ['submit', 'button', 'file', 'image', 'reset'], true)) {
                    continue;
                }
                $fields[$name] = $element->getAttribute('value');
            } elseif ($tag === 'textarea') {
                $fields[$name] = $element->textContent;
            } else {
                $selected = '';
                foreach ($element->getElementsByTagName('option') as $index => $option) {
                    if ($index === 0 || $option->hasAttribute('selected')) {
                        $selected = $option->hasAttribute('value') ? $option->getAttribute('value') : $option->textContent;
                    }
                    if ($option->hasAttribute('selected')) {
                        break;
                    }
                }
                $fields[$name] = $selected;
            }
        }
        return $fields;
    }
    throw new RuntimeException('No form contains ' . $marker . '.');
}

/** One row of a site's table, or [] when none matches. */
function bts_row(string $id, string $table, string $where, array $parameters = []): array
{
    $statement = bts_pdo()->prepare('SELECT * FROM `' . bts_site($id)['prefix'] . $table . '` WHERE ' . $where . ' ORDER BY id ASC LIMIT 1');
    $statement->execute($parameters);
    $row = $statement->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : [];
}

/**
 * A file for php_ini auto_prepend_file that saves an edit of a post in the
 * middle of a request, as the owner's save from another tab could land:
 * while the file $marker exists, the first statement of a POST request that
 * writes a post's body (UPDATE … posts SET content_body = …) first saves
 * the edit $marker holds, JSON {"id": post id, "body": text}, on a
 * connection of its own, and removes $marker. A restore has made all its
 * checks by then; only its write is left. Returns the file's path.
 */
function bts_edit_before_write_hook(string $marker): string
{
    $hook = sys_get_temp_dir() . '/bms-edit-before-write-' . bin2hex(random_bytes(4)) . '.php';
    $code = <<<'PHP'
        <?php
        // Written by bts_edit_before_write_hook() in scripts/fixtures/disposable-site.php.
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && is_file(BTS_MARKER)) {
            require_once dirname((string)$_SERVER['SCRIPT_FILENAME'], 2) . '/_bonumark_stream/app/auth.php';
            final class BtsEditBeforeWrite extends PDOStatement
            {
                protected function __construct()
                {
                }

                public function execute(?array $params = null): bool
                {
                    if (preg_match('/^UPDATE \S+posts SET content_body = /', $this->queryString) === 1 && is_file(BTS_MARKER)) {
                        $edit = json_decode((string)file_get_contents(BTS_MARKER), true);
                        unlink(BTS_MARKER);
                        $db = bms_db_config();
                        $other = new PDO(bms_db_dsn($db), (string)($db['user'] ?? ''), (string)($db['password'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                        $other->prepare('UPDATE ' . bms_table('posts') . ' SET content_body = ?, content_hash = ?, updated_at = NOW() WHERE id = ?')
                            ->execute([(string)$edit['body'], hash('sha256', (string)$edit['body']), (int)$edit['id']]);
                    }
                    return parent::execute($params);
                }
            }
            bms_db()->setAttribute(PDO::ATTR_STATEMENT_CLASS, [BtsEditBeforeWrite::class, []]);
        }
        PHP;
    file_put_contents($hook, str_replace('BTS_MARKER', var_export($marker, true), $code));
    return $hook;
}
