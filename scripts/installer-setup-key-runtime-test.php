<?php
/**
 * First-run installer: HTTP regression test of the real installer.
 *
 * Disposable copies of the application are served over loopback HTTP with
 * private-folder deny rules, one at the site root and one in the /blog
 * subfolder, and the whole installer flow runs for each. Local listeners
 * record every connection the installer makes: a fake MySQL server on the
 * Unix socket PHP uses for the database host "localhost", a second socket
 * and a TCP port that only an injected DSN parameter could reach, and a fake
 * web server that a forged Host header points the private-folder probe at.
 *
 * Covers, through real HTTP requests:
 * - without the setup key, no step shows settings or proceeds, and no
 *   database connection or network request is made;
 * - wrong keys are limited per network, a correct key is refused while
 *   limited, and a new key starts the limit over;
 * - a session that entered an older key must enter the current one;
 * - the database host must be a host name, IPv4 address, or [IPv6] address
 *   with an optional :port, and the database name a plain name: anything
 *   else, such as ;port= or ;unix_socket=, gets a plain message and is never
 *   connected to;
 * - with the key, every database connection failure shows one generic
 *   message, the install completes, the key file is deleted, Admin works,
 *   and a re-run of the installer is refused;
 * - in a subfolder, every installer link, redirect, stylesheet, and session
 *   cookie stays inside the subfolder, and the owner is signed in after
 *   installing;
 * - at runtime bms_db() refuses a config.php host or database name with a
 *   semicolon with a clear error, and keeps plain hosts and host:port.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS, optional
 * BMS_DB_PORT (default 3306), and requires BMS_DB_DANGER_RESET=1. Only
 * random bms_installer_ci_* tables are created and removed.
 *
 * By default the test serves the copies with the PHP built-in server. To run
 * the same checks against Apache or Nginx with PHP-FPM, set:
 *   BMS_INSTALLER_TEST_BASE_URL  the site origin, such as http://127.0.0.1:8081
 *   BMS_INSTALLER_TEST_ROOT      the folder that holds install.php, a clean
 *                                uninstalled copy
 *   BMS_INSTALLER_TEST_PATH      the URL path of that folder, such as /blog;
 *                                empty for the site root
 *   BMS_INSTALLER_TEST_SOCKET    the pdo_mysql.default_socket the server's
 *                                PHP uses; the test listens there
 * The test never removes an external document root.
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
if (strtolower((string)getenv('BMS_DB_HOST')) === 'localhost') {
    // "localhost" means the Unix socket, which this test replaces with a listener.
    fwrite(STDERR, "BMS_DB_HOST must name a TCP host such as 127.0.0.1, not localhost.\n");
    exit(1);
}

$source = dirname(__DIR__);
$externalBase = rtrim((string)getenv('BMS_INSTALLER_TEST_BASE_URL'), '/');
$external = $externalBase !== '';
$temporary = sys_get_temp_dir() . '/bms-installer-key-' . bin2hex(random_bytes(6));
$socket = $external ? (string)getenv('BMS_INSTALLER_TEST_SOCKET') : $temporary . '/mysql.sock';
$prefix = 'bms_installer_ci_' . bin2hex(random_bytes(4)) . '_';
$dbHost = (string)getenv('BMS_DB_HOST');
$dbPort = (string)(getenv('BMS_DB_PORT') ?: '3306');
$processes = [];
$checks = 0;
$failures = [];

function bms_installer_expect(bool $condition, string $label): void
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
 * @param list<string> $headers
 * @return array{status:int,body:string,location:string,set_cookie:list<string>}
 */
function bms_installer_request(string $base, string $path, array &$cookies, ?array $form = null, array $headers = []): array
{
    $headers = array_merge(['User-Agent: Bonumark Installer Regression', 'Connection: close'], $headers);
    if ($cookies !== []) {
        $headers[] = 'Cookie: ' . implode('; ', array_map(static fn(string $key, string $value): string => $key . '=' . $value, array_keys($cookies), $cookies));
    }
    $options = ['method' => $form === null ? 'GET' : 'POST', 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 60];
    if ($form !== null) {
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        $options['content'] = http_build_query($form);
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
    $setCookie = [];
    foreach ($responseHeaders as $header) {
        if (preg_match('/^Set-Cookie:\s*(([^=;]+)=([^;]*).*)$/i', $header, $match)) {
            $cookies[$match[2]] = $match[3];
            $setCookie[] = trim($match[1]);
        }
        if (stripos($header, 'Location:') === 0) {
            $location = trim(substr($header, 9));
        }
    }
    return ['status' => (int)($status[1] ?? 0), 'body' => $body, 'location' => $location, 'set_cookie' => $setCookie];
}

function bms_installer_token(string $html): string
{
    if (!preg_match('/name="install_token"\s+value="([^"]+)"/', $html, $match)) {
        throw new RuntimeException('Missing installer token in rendered form.');
    }
    return html_entity_decode($match[1], ENT_QUOTES, 'UTF-8');
}

function bms_installer_flash(string $html): string
{
    return preg_match('/class="flash error"[^>]*>(.*?)<\/div>/s', $html, $match) === 1
        ? trim(html_entity_decode(strip_tags($match[1]), ENT_QUOTES, 'UTF-8'))
        : '';
}

function bms_installer_key_on_disk(string $appDir): string
{
    $contents = is_file($appDir . '/_bonumark_stream/setup-key.php') ? (string)file_get_contents($appDir . '/_bonumark_stream/setup-key.php') : '';
    return preg_match('/Setup key: ([A-Z0-9-]+)/', $contents, $match) === 1 ? $match[1] : '';
}

function bms_installer_lines(string $path): int
{
    clearstatcache(true, $path);
    return is_file($path) ? count(array_filter(explode("\n", (string)file_get_contents($path)))) : 0;
}

function bms_installer_remove_tree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        $file->isDir() && !$file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
    }
    @rmdir($path);
}

/** Wait until a local listener accepts connections. */
function bms_installer_wait_for(string $address): void
{
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $client = @stream_socket_client($address, $errorCode, $errorMessage, 0.1);
        if ($client !== false) {
            fclose($client);
            return;
        }
        usleep(50000);
    }
    throw new RuntimeException('Listener did not start: ' . $address);
}

/** Copy the application, never an installed checkout's state or the private test folders. */
function bms_installer_copy_application(string $source, string $target): void
{
    mkdir($target, 0700, true);
    $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS), static function (SplFileInfo $file) use ($source): bool {
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($source) + 1));
        return !$file->isLink()
            && !in_array($relative, [
                '.git', '_bonumark_stream/config.php', '_bonumark_stream/installed.lock', '_bonumark_stream/setup-key.php',
                '_bonumark_stream/data', '_bonumark_stream/tmp', '_bonumark_stream/backups',
                'media', 'index.html', 'stream', 'feed.xml', 'sitemap.xml', 'sitemap.xsl', 'robots.txt',
            ], true)
            && preg_match('/\.(?:log|sql|sqlite|zip|tar|tar\.gz|tgz)$/i', $relative) !== 1;
    }), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($iterator as $file) {
        $path = $target . substr($file->getPathname(), strlen($source));
        $file->isDir() ? mkdir($path, 0700, true) : copy($file->getPathname(), $path);
    }
    foreach (['media', '_bonumark_stream/data', '_bonumark_stream/backups'] as $directory) {
        if (!is_dir($target . '/' . $directory)) {
            mkdir($target . '/' . $directory, 0700, true);
        }
    }
}

/** Run PHP code with an installed copy's database.php loaded; returns what it prints. */
function bms_installer_cli(string $appDir, string $code): string
{
    $script = 'require ' . var_export($appDir . '/_bonumark_stream/app/database.php', true) . '; ' . $code;
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-r', $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not run the runtime database check.');
    }
    fclose($pipes[0]);
    $output = (string)stream_get_contents($pipes[1]) . (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    return trim($output);
}

try {
    mkdir($temporary, 0700);
    $layouts = [];
    if ($external) {
        $appDir = rtrim((string)getenv('BMS_INSTALLER_TEST_ROOT'), '/');
        $urlPath = rtrim((string)getenv('BMS_INSTALLER_TEST_PATH'), '/');
        if ($appDir === '' || !is_file($appDir . '/install.php') || $socket === '' || ($urlPath !== '' && $urlPath[0] !== '/')) {
            throw new RuntimeException('External mode needs BMS_INSTALLER_TEST_ROOT with a clean copy, BMS_INSTALLER_TEST_SOCKET, and a BMS_INSTALLER_TEST_PATH that starts with /.');
        }
        if (is_file($appDir . '/_bonumark_stream/config.php') || is_file($appDir . '/_bonumark_stream/installed.lock')) {
            throw new RuntimeException('External document root is already installed.');
        }
        $layouts[] = ['label' => $urlPath === '' ? 'root' : $urlPath, 'path' => $urlPath, 'dir' => $appDir];
    } else {
        $docroot = $temporary . '/www';
        bms_installer_copy_application($source, $docroot);
        bms_installer_copy_application($source, $docroot . '/blog');
        mkdir($temporary . '/sessions', 0700);
        // The built-in server ignores .htaccess. Deny the private folders of
        // both copies the way the shipped Apache and Nginx rules do.
        file_put_contents($temporary . '/router.php', "<?php\n\$path = (string)parse_url((string)(\$_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);\nif (preg_match('#^(?:/blog)?/(?:_bonumark_stream|scripts)(?:/|\$)#', \$path) === 1) {\n    http_response_code(403);\n    echo 'Forbidden';\n    return true;\n}\nreturn false;\n");
        $layouts[] = ['label' => 'root', 'path' => '', 'dir' => $docroot];
        $layouts[] = ['label' => '/blog', 'path' => '/blog', 'dir' => $docroot . '/blog'];
    }

    // A listener that records each connection, then closes it at once.
    $listenerScript = $temporary . '/listener.php';
    file_put_contents($listenerScript, "<?php\n[\$self, \$address, \$log] = \$argv;\n\$server = stream_socket_server(\$address, \$errorCode, \$errorMessage);\nif (\$server === false) {\n    fwrite(STDERR, \$errorMessage);\n    exit(1);\n}\nif (str_starts_with(\$address, 'unix://')) {\n    chmod(substr(\$address, 7), 0777);\n}\nfwrite(STDOUT, (string)stream_socket_get_name(\$server, false) . \"\\n\");\nwhile (true) {\n    \$connection = @stream_socket_accept(\$server, 3600);\n    if (\$connection === false) {\n        continue;\n    }\n    file_put_contents(\$log, gmdate('c') . \"\\n\", FILE_APPEND | LOCK_EX);\n    fclose(\$connection);\n}\n");
    $start = static function (string $address, string $log) use ($listenerScript, $temporary, &$processes): string {
        $process = proc_open([PHP_BINARY, '-n', $listenerScript, $address, $log], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $temporary . '/listener-errors.log', 'a']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start a local listener.');
        }
        fclose($pipes[0]);
        $name = trim((string)fgets($pipes[1]));
        fclose($pipes[1]);
        $processes[] = $process;
        return $name;
    };
    // The injection socket must be reachable by the server's PHP user.
    $injectionSocket = ($external ? dirname($socket) : $temporary) . '/injected-' . bin2hex(random_bytes(3)) . '.sock';
    @unlink($socket);
    $logs = ['database' => $temporary . '/database-connections.log', 'probe' => $temporary . '/probe-connections.log', 'socket' => $temporary . '/injected-socket.log', 'port' => $temporary . '/injected-port.log'];
    // Each listener prints its address only once it is listening.
    $start('unix://' . $socket, $logs['database']);
    $start('unix://' . $injectionSocket, $logs['socket']);
    $probeAddress = $start('tcp://127.0.0.1:0', $logs['probe']);
    $portAddress = $start('tcp://127.0.0.1:0', $logs['port']);
    $injectionPort = (int)substr($portAddress, strrpos($portAddress, ':') + 1);
    clearstatcache();
    if (!file_exists($socket) || !file_exists($injectionSocket)
        || preg_match('/^127\.0\.0\.1:\d+$/', $probeAddress) !== 1 || preg_match('/^127\.0\.0\.1:\d+$/', $portAddress) !== 1) {
        throw new RuntimeException('The local listeners did not start.');
    }
    $connections = static fn(string $listener): int => bms_installer_lines($logs[$listener]);

    if ($external) {
        $base = $externalBase;
    } else {
        $listener = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        if ($listener === false) {
            throw new RuntimeException('Cannot reserve a loopback port: ' . $errorMessage);
        }
        $address = (string)stream_socket_get_name($listener, false);
        fclose($listener);
        $base = 'http://' . $address;
        // Two workers let the installer's private-folder probe reach this
        // same server while the request that runs it is still open. OPcache
        // is off because the test rewrites config.php between requests.
        // Errors are logged and not displayed, as on a production server, so
        // a fatal error answers with HTTP 500 whatever php.ini says.
        $environment = array_merge(getenv(), ['PHP_CLI_SERVER_WORKERS' => '2']);
        $server = proc_open([PHP_BINARY, '-d', 'opcache.enable=0', '-d', 'pdo_mysql.default_socket=' . $socket, '-d', 'session.save_path=' . $temporary . '/sessions', '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . $temporary . '/php-errors.log', '-S', $address, '-t', $docroot, $temporary . '/router.php'], [0 => ['pipe', 'r'], 1 => ['file', $temporary . '/http.log', 'a'], 2 => ['file', $temporary . '/http.log', 'a']], $pipes, $docroot, $environment);
        if (!is_resource($server)) {
            throw new RuntimeException('Could not start the isolated PHP HTTP server.');
        }
        fclose($pipes[0]);
        $processes[] = $server;
        bms_installer_wait_for('tcp://' . $address);
    }
    fwrite(STDOUT, 'Runtime: ' . ($external ? 'external server ' . $base : 'PHP ' . PHP_VERSION . ' built-in server') . "\n");

    foreach ($layouts as $index => $layout) {
        $p = $layout['path'];
        $appDir = $layout['dir'];
        $tag = '[' . $layout['label'] . '] ';
        $tablePrefix = $prefix . ($index + 1) . '_';
        // The root copy installs with a plain host, the subfolder copy with host:port.
        $installHost = $p === '' ? $dbHost : $dbHost . ':' . $dbPort;
        $dbForm = static fn(string $token, string $host, string $password, ?string $name = null): array => [
            'install_token' => $token, 'db_name' => $name ?? (string)getenv('BMS_DB_NAME'), 'db_user' => (string)getenv('BMS_DB_USER'),
            'db_password' => $password, 'db_host' => $host, 'table_prefix' => $tablePrefix,
        ];
        $adminForm = static fn(string $token): array => [
            'install_token' => $token, 'site_name' => 'Setup Key Fixture', 'site_tagline' => 'Disposable', 'timezone' => 'UTC',
            'username' => 'owner', 'display_name' => 'Owner', 'email' => 'owner@example.test',
            'password' => 'Correct-Horse-Battery-45!', 'confirm_password' => 'Correct-Horse-Battery-45!',
        ];
        $before = ['database' => $connections('database'), 'probe' => $connections('probe'), 'socket' => $connections('socket'), 'port' => $connections('port')];
        $since = static fn(string $listener): int => $connections($listener) - $before[$listener];

        // 0. Before installation, the site's own pages send visitors to this copy's installer.
        $passerby = [];
        $home = bms_installer_request($base, $p . '/', $passerby);
        $adminHome = bms_installer_request($base, $p . '/admin/', $passerby);
        bms_installer_expect($home['status'] === 302 && $home['location'] === $p . '/install.php', $tag . 'Before installation the home page redirects to ' . $p . '/install.php');
        bms_installer_expect($adminHome['status'] === 302 && $adminHome['location'] === $p . '/install.php', $tag . 'Before installation Admin redirects to ' . $p . '/install.php');

        // 1. Without the setup key nothing proceeds.
        $visitor = [];
        $first = bms_installer_request($base, $p . '/install.php', $visitor);
        $keyOnDisk = bms_installer_key_on_disk($appDir);
        bms_installer_expect($first['status'] === 200 && str_contains($first['body'], 'Enter your setup key') && str_contains($first['body'], '_bonumark_stream/setup-key.php'), $tag . 'The first installer screen asks for the setup key and says where it is');
        bms_installer_expect(preg_match('/^[A-Z2-9]{4}(?:-[A-Z2-9]{4}){5}$/', $keyOnDisk) === 1, $tag . 'The first visit writes a setup key into the private folder');
        bms_installer_expect($keyOnDisk !== '' && !str_contains($first['body'], $keyOnDisk) && !str_contains($first['body'], str_replace('-', '', $keyOnDisk)), $tag . 'The setup key is never shown in the page');
        bms_installer_expect(!str_contains($first['body'], 'Server check') && !str_contains($first['body'], 'name="db_host"') && !str_contains($first['body'], 'PHP version'), $tag . 'Without the key the installer shows no server details or settings');
        preg_match_all('/<link rel="stylesheet" href="([^"]+)"/', $first['body'], $stylesheets);
        bms_installer_expect(count($stylesheets[1]) === 3 && array_filter($stylesheets[1], static fn(string $href): bool => !str_starts_with(html_entity_decode($href, ENT_QUOTES, 'UTF-8'), $p . '/assets/')) === [], $tag . 'The installer loads its stylesheets from ' . $p . '/assets/');
        bms_installer_expect(str_contains($first['body'], 'action="' . htmlspecialchars($p . '/install.php?step=key', ENT_QUOTES, 'UTF-8') . '"'), $tag . 'The setup key form posts to ' . $p . '/install.php');
        $sessionCookie = array_values(array_filter($first['set_cookie'], static fn(string $cookie): bool => str_starts_with($cookie, 'bms_session_')));
        bms_installer_expect($sessionCookie !== [] && preg_match('#;\s*path=' . preg_quote($p . '/', '#') . '(?:;|$)#i', $sessionCookie[0]) === 1, $tag . 'The installer session cookie is limited to ' . $p . '/');
        $direct = bms_installer_request($base, $p . '/_bonumark_stream/setup-key.php', $visitor);
        bms_installer_expect($direct['status'] !== 200 && !str_contains($direct['body'], $keyOnDisk), $tag . 'The key file cannot be read over HTTP');

        bms_installer_request($base, $p . '/install.php', $visitor, null, ['Host: ' . $probeAddress]);
        bms_installer_request($base, $p . '/install.php?step=database', $visitor, null, ['Host: ' . $probeAddress]);
        bms_installer_expect($since('probe') === 0, $tag . 'Without the key a forged Host header makes the installer send no request');

        // A form token comes from whichever installer page this session can see.
        $token = str_contains($first['body'], 'name="install_token"')
            ? bms_installer_token($first['body'])
            : bms_installer_token(bms_installer_request($base, $p . '/install.php?step=database', $visitor)['body']);
        $databaseStep = bms_installer_request($base, $p . '/install.php?step=database', $visitor, $dbForm($token, 'localhost', 'not-checked'));
        bms_installer_expect($databaseStep['status'] === 403 && str_contains($databaseStep['body'], 'Enter the setup key before continuing'), $tag . 'Without the key the database step is refused');
        $setupStep = bms_installer_request($base, $p . '/install.php?step=setup', $visitor, $adminForm($token));
        bms_installer_expect($setupStep['status'] === 403 && !is_file($appDir . '/_bonumark_stream/config.php') && !is_file($appDir . '/_bonumark_stream/installed.lock'), $tag . 'Without the key the setup step is refused and nothing is written');
        $stranger = [];
        $noToken = bms_installer_request($base, $p . '/install.php?step=database', $stranger, $dbForm('', 'localhost', 'not-checked'));
        bms_installer_expect($noToken['status'] === 403, $tag . 'A database step without a session or token is refused');
        bms_installer_expect($since('database') === 0, $tag . 'Without the key no database connection is attempted');

        // 2. Wrong keys are limited per network.
        $wrong = [];
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $wrong[] = bms_installer_request($base, $p . '/install.php?step=key', $visitor, ['install_token' => $token, 'setup_key' => 'WRNG-KEYS-' . $attempt . 'AAA-BBBB-CCCC-DDDD']);
        }
        bms_installer_expect(array_map(static fn(array $response): int => $response['status'], $wrong) === [403, 403, 403, 403, 403] && str_contains($wrong[0]['body'], 'That setup key is not correct'), $tag . 'Wrong setup keys are refused');
        $limited = bms_installer_request($base, $p . '/install.php?step=key', $visitor, ['install_token' => $token, 'setup_key' => $keyOnDisk]);
        bms_installer_expect($limited['status'] === 429 && str_contains($limited['body'], 'Too many wrong setup keys'), $tag . 'After five wrong keys even the correct key is refused for a while');
        $attemptsPath = $appDir . '/_bonumark_stream/tmp/setup-key-attempts.json';
        $attempts = is_file($attemptsPath) ? (string)file_get_contents($attemptsPath) : '';
        bms_installer_expect($attempts !== '' && !str_contains($attempts, '127.0.0.1') && !str_contains($attempts, str_replace('-', '', $keyOnDisk)), $tag . 'The attempt record holds no address and no key');

        // Deleting the key file gives a new key and starts the limit over.
        @unlink($appDir . '/_bonumark_stream/setup-key.php');
        $again = bms_installer_request($base, $p . '/install.php', $visitor);
        $secondKey = bms_installer_key_on_disk($appDir);
        bms_installer_expect($secondKey !== '' && $secondKey !== $keyOnDisk && str_contains($again['body'], 'Enter your setup key'), $tag . 'Deleting the key file makes the installer write a new key');
        // When an attempt cannot be recorded, the key is not even compared.
        @unlink($attemptsPath);
        mkdir($attemptsPath);
        $unrecorded = bms_installer_request($base, $p . '/install.php?step=key', $visitor, ['install_token' => bms_installer_token($again['body']), 'setup_key' => $secondKey]);
        rmdir($attemptsPath);
        bms_installer_expect($unrecorded['status'] === 503 && str_contains($unrecorded['body'], 'could not record setup key attempts'), $tag . 'A correct key is refused while attempts cannot be recorded');
        $accepted = bms_installer_request($base, $p . '/install.php?step=key', $visitor, ['install_token' => bms_installer_token($again['body']), 'setup_key' => strtolower(str_replace('-', ' ', $secondKey))]);
        bms_installer_expect($accepted['status'] === 302 && $accepted['location'] === $p . '/install.php', $tag . 'The new key is accepted, in lowercase and with spaces, and leads to ' . $p . '/install.php');
        bms_installer_expect($since('database') === 0, $tag . 'Entering keys attempts no database connection');

        // 3. A session that entered an older key must enter the current one.
        $welcome = bms_installer_request($base, $p . '/install.php', $visitor);
        bms_installer_expect($welcome['status'] === 200 && str_contains($welcome['body'], 'Server check') && str_contains($welcome['body'], 'href="' . htmlspecialchars($p . '/install.php?step=database', ENT_QUOTES, 'UTF-8') . '"'), $tag . 'With the key the server check is shown, and Start setup links to ' . $p . '/install.php');
        @unlink($appDir . '/_bonumark_stream/setup-key.php');
        $rotated = bms_installer_request($base, $p . '/install.php?step=database', $visitor);
        $thirdKey = bms_installer_key_on_disk($appDir);
        bms_installer_expect(str_contains($rotated['body'], 'Enter your setup key') && !str_contains($rotated['body'], 'name="db_host"'), $tag . 'A new key file ends sessions that entered the old key');
        $accepted = bms_installer_request($base, $p . '/install.php?step=key', $visitor, ['install_token' => bms_installer_token($rotated['body']), 'setup_key' => $thirdKey]);
        bms_installer_expect($accepted['status'] === 302, $tag . 'The current key is accepted');

        // 4. Only plain database hosts and names are accepted, and refused
        // details are never connected to.
        $databasePage = bms_installer_request($base, $p . '/install.php?step=database', $visitor);
        $token = bms_installer_token($databasePage['body']);
        bms_installer_expect(str_contains($databasePage['body'], 'name="db_host"'), $tag . 'With the key the database step shows its form');
        $refused = [
            'host with ;port=' => [$dbForm($token, '127.0.0.1;port=' . $injectionPort, 'not-checked'), 'Enter the database host'],
            'host with ;unix_socket=' => [$dbForm($token, 'localhost;unix_socket=' . $injectionSocket, 'not-checked'), 'Enter the database host'],
            'database name with ;port=' => [$dbForm($token, '127.0.0.1', 'not-checked', getenv('BMS_DB_NAME') . ';port=' . $injectionPort), 'The database name can contain only'],
            'database name with ;unix_socket=' => [$dbForm($token, 'localhost', 'not-checked', getenv('BMS_DB_NAME') . ';unix_socket=' . $injectionSocket), 'The database name can contain only'],
            'bare IPv6 host without brackets' => [$dbForm($token, '::1', 'not-checked'), 'Enter the database host'],
            'port above 65535' => [$dbForm($token, 'db.example.test:70000', 'not-checked'), 'from 1 to 65535'],
        ];
        foreach ($refused as $label => [$form, $message]) {
            $response = bms_installer_request($base, $p . '/install.php?step=database', $visitor, $form);
            bms_installer_expect($response['status'] === 200 && str_contains(bms_installer_flash($response['body']), $message), $tag . 'A ' . $label . ' is refused with a plain message');
        }
        bms_installer_expect($since('port') === 0 && $since('socket') === 0 && $since('database') === 0, $tag . 'Refused database details are never connected to');

        // With the key, database connection failures all look the same.
        $messages = [];
        foreach (['A closed socket' => ['localhost', 'not-checked'], 'An unknown host' => ['bms-installer-test.invalid', 'not-checked'], 'A wrong password' => [$dbHost, 'wrong-' . bin2hex(random_bytes(4))]] as $label => [$host, $password]) {
            $response = bms_installer_request($base, $p . '/install.php?step=database', $visitor, $dbForm($token, $host, $password));
            $messages[$label] = bms_installer_flash($response['body']);
            bms_installer_expect($response['status'] === 200 && str_contains($messages[$label], 'could not connect to the database'), $tag . $label . ' shows the generic connection message');
        }
        bms_installer_expect($since('database') === 1, $tag . 'With the key the database step connects to the host it is given');
        bms_installer_expect(count(array_unique($messages)) === 1, $tag . 'Every connection failure shows exactly the same message');
        $leaks = array_filter(['SQLSTATE', 'refused', 'denied', 'getaddrinfo', 'gone away', 'Lost connection', 'No such file', 'bms-installer-test.invalid', $dbHost], static fn(string $needle): bool => stripos((string)reset($messages), $needle) !== false);
        bms_installer_expect($leaks === [], $tag . 'The connection message names no cause, host, or server error');

        $connected = bms_installer_request($base, $p . '/install.php?step=database', $visitor, $dbForm($token, $installHost, (string)getenv('BMS_DB_PASS')));
        bms_installer_expect($connected['status'] === 302 && $connected['location'] === $p . '/install.php?step=setup', $tag . 'Correct database details (' . ($installHost === $dbHost ? 'plain host' : 'host:port') . ') continue to ' . $p . '/install.php?step=setup');
        $setupPage = bms_installer_request($base, $p . '/install.php?step=setup', $visitor);
        bms_installer_expect($setupPage['status'] === 200 && str_contains($setupPage['body'], 'Verified:'), $tag . 'Site setup verifies the private folder is blocked');
        $installed = bms_installer_request($base, $p . '/install.php?step=setup', $visitor, $adminForm(bms_installer_token($setupPage['body'])));
        bms_installer_expect($installed['status'] === 302 && rtrim($installed['location'], '/') === $p . '/admin', $tag . 'Installation completes with the key and leads to ' . $p . '/admin');
        clearstatcache();
        bms_installer_expect(is_file($appDir . '/_bonumark_stream/config.php') && is_file($appDir . '/_bonumark_stream/installed.lock'), $tag . 'Installation writes config.php and installed.lock');
        bms_installer_expect(!is_file($appDir . '/_bonumark_stream/setup-key.php') && !is_file($attemptsPath), $tag . 'Installation deletes the setup key and its attempt record');
        bms_installer_expect(bms_installer_request($base, $p . '/admin/', $visitor)['status'] === 200, $tag . 'The new owner is signed in to Admin');

        // 5. A re-run on the installed site is still refused.
        $rerunBefore = $connections('database');
        $rerun = bms_installer_request($base, $p . '/install.php', $stranger);
        $rerunPost = bms_installer_request($base, $p . '/install.php?step=database', $stranger, $dbForm('', 'localhost', 'not-checked'));
        $rerunKey = bms_installer_request($base, $p . '/install.php?step=key', $stranger, ['setup_key' => $thirdKey]);
        bms_installer_expect($rerun['status'] === 302 && $rerun['location'] === $p . '/admin/login.php' && $rerunPost['status'] === 302 && $rerunKey['status'] === 302, $tag . 'The installer refuses to run again on the installed site');
        bms_installer_expect($connections('database') === $rerunBefore && !is_file($appDir . '/_bonumark_stream/setup-key.php'), $tag . 'The refused re-run connects to nothing and writes no new key');
        $login = [];
        $loginPage = bms_installer_request($base, $p . '/admin/login.php', $login);
        preg_match('/name="csrf_token"\s+value="([^"]+)"/', $loginPage['body'], $csrf);
        $signIn = bms_installer_request($base, $p . '/admin/login.php', $login, ['csrf_token' => html_entity_decode((string)($csrf[1] ?? ''), ENT_QUOTES, 'UTF-8'), 'username' => 'owner', 'password' => 'Correct-Horse-Battery-45!']);
        bms_installer_expect($signIn['status'] === 302 && bms_installer_request($base, $p . '/admin/', $login)['status'] === 200, $tag . 'The installed owner can sign in');

        // 6. At runtime bms_db() reads config.php: a semicolon in the host or
        // database name is refused with a clear error, plain hosts and
        // host:port keep working. The refused values point at this test's
        // loopback listeners, so any connection they caused would be counted.
        $configPath = $appDir . '/_bonumark_stream/config.php';
        $originalConfig = (string)file_get_contents($configPath);
        $installedConfig = (static fn(string $file): array => require $file)($configPath);
        bms_installer_expect((string)($installedConfig['database']['host'] ?? '') === $installHost, $tag . 'config.php keeps the database host as entered');
        $useDatabase = static function (array $database) use ($configPath, $installedConfig): void {
            $config = $installedConfig;
            $config['database'] = array_merge($config['database'], $database);
            file_put_contents($configPath, "<?php\nreturn " . var_export($config, true) . ";\n");
        };
        $runtime = static fn(): string => bms_installer_cli($appDir, 'try { bms_db()->query("SELECT 1"); echo "CONNECTED"; } catch (Throwable $e) { echo "ERROR: " . $e->getMessage(); }');
        $portBefore = $connections('port');
        $useDatabase(['host' => '127.0.0.1;port=' . $injectionPort]);
        bms_installer_expect(str_starts_with($runtime(), 'ERROR: The database host in _bonumark_stream/config.php contains a semicolon') && $connections('port') === $portBefore, $tag . 'At runtime a config.php host with ;port= is refused with a clear error and never connected to');
        $useDatabase(['host' => 'localhost;unix_socket=' . $injectionSocket]);
        bms_installer_expect(str_starts_with($runtime(), 'ERROR: The database host in _bonumark_stream/config.php contains a semicolon') && $since('socket') === 0, $tag . 'At runtime a config.php host with ;unix_socket= is refused');
        $useDatabase(['host' => '127.0.0.1', 'name' => getenv('BMS_DB_NAME') . ';port=' . $injectionPort]);
        bms_installer_expect(str_starts_with($runtime(), 'ERROR: The database name in _bonumark_stream/config.php contains a semicolon') && $connections('port') === $portBefore, $tag . 'At runtime a config.php database name with ;port= is refused');
        $useDatabase(['host' => $dbHost]);
        bms_installer_expect($runtime() === 'CONNECTED', $tag . 'At runtime a plain config.php host keeps working');
        $useDatabase(['host' => $dbHost . ':' . $dbPort]);
        bms_installer_expect($runtime() === 'CONNECTED', $tag . 'At runtime a config.php host:port keeps working');
        if (!$external) {
            // The built-in server reads config.php on every request.
            $useDatabase(['host' => '127.0.0.1;port=' . $injectionPort]);
            $errorLog = $temporary . '/php-errors.log';
            clearstatcache();
            $loggedBefore = is_file($errorLog) ? (int)filesize($errorLog) : 0;
            $failed = bms_installer_request($base, $p . '/admin/login.php', $login);
            clearstatcache();
            $logged = is_file($errorLog) ? (string)file_get_contents($errorLog, false, null, $loggedBefore) : '';
            bms_installer_expect($failed['status'] >= 500 && $connections('port') === $portBefore, $tag . 'A request with a refused config.php host fails without connecting');
            bms_installer_expect(str_contains($logged, 'The database host in _bonumark_stream/config.php contains a semicolon'), $tag . 'The PHP error log names the refused config.php host');
        }
        file_put_contents($configPath, $originalConfig);
        bms_installer_expect(bms_installer_request($base, $p . '/admin/', $visitor)['status'] === 200, $tag . 'Admin works again with the installed config.php');
    }

    fwrite(STDOUT, "\nInstaller runtime test: " . ($checks - count($failures)) . ' passed, ' . count($failures) . " failed.\n");
} catch (Throwable $e) {
    bms_installer_expect(false, 'The installer test ran without error (' . get_class($e) . ': ' . $e->getMessage() . ')');
} finally {
    foreach (array_reverse($processes) as $process) {
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
    }
    if ($failures !== []) {
        foreach (['http.log', 'php-errors.log', 'listener-errors.log'] as $log) {
            if (is_file($temporary . '/' . $log)) {
                fwrite(STDERR, $log . ":\n" . substr((string)file_get_contents($temporary . '/' . $log), -3000) . "\n");
            }
        }
    }
    try {
        $pdo = new PDO('mysql:host=' . getenv('BMS_DB_HOST') . ';dbname=' . getenv('BMS_DB_NAME') . ';charset=utf8mb4', (string)getenv('BMS_DB_USER'), (string)getenv('BMS_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        foreach ($pdo->query("SHOW TABLES LIKE '" . str_replace('_', '\\_', $prefix) . "%'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', (string)$table) . '`');
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'Could not remove test tables: ' . $e->getMessage() . "\n");
    }
    @unlink($socket);
    if (isset($injectionSocket)) {
        @unlink($injectionSocket);
    }
    bms_installer_remove_tree($temporary);
}

if ($failures !== []) {
    foreach ($failures as $failure) {
        fwrite(STDERR, 'FAILED ' . $failure . "\n");
    }
    exit(1);
}
