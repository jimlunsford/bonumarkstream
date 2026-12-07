<?php
/**
 * First-run installer: HTTP regression test of the real installer.
 *
 * Disposable copies of the application (scripts/fixtures/disposable-site.php)
 * are served over loopback HTTP with private-folder deny rules, one at the
 * site root and one in the /blog subfolder, and the whole installer flow
 * runs for each. Local listeners record every connection the installer
 * makes: a fake MySQL server on the Unix socket PHP uses for the database
 * host "localhost", a second socket and a TCP port that only an injected DSN
 * parameter could reach, and a fake web server that a forged Host header
 * points the private-folder probe at.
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
 * random bms_t* tables are created and removed.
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

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();
if (strtolower((string)getenv('BMS_DB_HOST')) === 'localhost') {
    // "localhost" means the Unix socket, which this test replaces with a listener.
    fwrite(STDERR, "BMS_DB_HOST must name a TCP host such as 127.0.0.1, not localhost.\n");
    exit(1);
}

$externalBase = rtrim((string)getenv('BMS_INSTALLER_TEST_BASE_URL'), '/');
$external = $externalBase !== '';
$temporary = bts_temp_dir('installer-key');
$socket = $external ? (string)getenv('BMS_INSTALLER_TEST_SOCKET') : $temporary . '/mysql.sock';
$prefix = 'bms_t' . bin2hex(random_bytes(4)) . '_';
bts_track('tables', $prefix);
$dbHost = (string)getenv('BMS_DB_HOST');
$dbPort = (string)(getenv('BMS_DB_PORT') ?: '3306');
$processes = [];
$sites = [];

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
        $layouts[] = ['label' => $urlPath === '' ? 'root' : $urlPath, 'path' => $urlPath, 'dir' => $appDir, 'base' => $externalBase];
    }

    // A listener that records each connection, then closes it at once.
    $listenerScript = $temporary . '/listener.php';
    file_put_contents($listenerScript, "<?php\n[\$self, \$address, \$log] = \$argv;\n\$server = stream_socket_server(\$address, \$errorCode, \$errorMessage);\nif (\$server === false) {\n    fwrite(STDERR, \$errorMessage);\n    exit(1);\n}\nif (str_starts_with(\$address, 'unix://')) {\n    chmod(substr(\$address, 7), 0777);\n}\nfwrite(STDOUT, (string)stream_socket_get_name(\$server, false) . \"\\n\");\nwhile (true) {\n    \$connection = @stream_socket_accept(\$server, 3600);\n    if (\$connection === false) {\n        continue;\n    }\n    file_put_contents(\$log, gmdate('c') . \"\\n\", FILE_APPEND | LOCK_EX);\n    fclose(\$connection);\n}\n");
    $start = static function (string $address, string $log) use ($listenerScript, $temporary, &$processes): string {
        $process = proc_open([PHP_BINARY, '-n', $listenerScript, $address, $log], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $temporary . '/listener-errors.log', 'a']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start a local listener.');
        }
        // Stopped when the test ends.
        bts_track('process', (string)proc_get_status($process)['pid'], $listenerScript);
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

    if (!$external) {
        // Two uninstalled copies, one at the site root and one in /blog. The
        // harness serves each with several workers, so the installer's
        // private-folder probe reaches the same server while the request that
        // runs it is still open. OPcache is off because the test rewrites
        // config.php between requests. Errors are logged and not displayed,
        // as on a production server, so a fatal error answers with HTTP 500
        // whatever php.ini says.
        foreach (['root' => '', '/blog' => '/blog'] as $label => $path) {
            $site = bts_site_start(['install' => false, 'path' => $path, 'php_ini' => ['opcache.enable=0', 'pdo_mysql.default_socket=' . $socket, 'display_errors=0', 'log_errors=1', 'error_log=' . $temporary . '/php-errors.log']]);
            $sites[] = $site;
            // A copy starts without a setup key, as a new upload does.
            @unlink(bts_site($site)['root'] . '/_bonumark_stream/setup-key.php');
            $layouts[] = ['label' => $label, 'path' => $path, 'dir' => bts_site($site)['root'], 'base' => bts_site($site)['origin']];
        }
    }
    fwrite(STDOUT, 'Runtime: ' . ($external ? 'external server ' . $externalBase : 'PHP ' . PHP_VERSION . ' built-in server') . "\n");

    foreach ($layouts as $index => $layout) {
        $base = $layout['base'];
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
        $home = bts_http($base . $p . '/', $passerby);
        $adminHome = bts_http($base . $p . '/admin/', $passerby);
        bts_check($home['status'] === 302 && $home['location'] === $p . '/install.php', $tag . 'Before installation the home page redirects to ' . $p . '/install.php');
        bts_check($adminHome['status'] === 302 && $adminHome['location'] === $p . '/install.php', $tag . 'Before installation Admin redirects to ' . $p . '/install.php');

        // 1. Without the setup key nothing proceeds.
        $visitor = [];
        $first = bts_http($base . $p . '/install.php', $visitor);
        $keyOnDisk = bms_installer_key_on_disk($appDir);
        bts_check($first['status'] === 200 && str_contains($first['body'], 'Enter your setup key') && str_contains($first['body'], '_bonumark_stream/setup-key.php'), $tag . 'The first installer screen asks for the setup key and says where it is');
        bts_check(preg_match('/^[A-Z2-9]{4}(?:-[A-Z2-9]{4}){5}$/', $keyOnDisk) === 1, $tag . 'The first visit writes a setup key into the private folder');
        bts_check($keyOnDisk !== '' && !str_contains($first['body'], $keyOnDisk) && !str_contains($first['body'], str_replace('-', '', $keyOnDisk)), $tag . 'The setup key is never shown in the page');
        bts_check(!str_contains($first['body'], 'Server check') && !str_contains($first['body'], 'name="db_host"') && !str_contains($first['body'], 'PHP version'), $tag . 'Without the key the installer shows no server details or settings');
        preg_match_all('/<link rel="stylesheet" href="([^"]+)"/', $first['body'], $stylesheets);
        bts_check(count($stylesheets[1]) === 3 && array_filter($stylesheets[1], static fn(string $href): bool => !str_starts_with(html_entity_decode($href, ENT_QUOTES, 'UTF-8'), $p . '/assets/')) === [], $tag . 'The installer loads its stylesheets from ' . $p . '/assets/');
        bts_check(str_contains($first['body'], 'action="' . htmlspecialchars($p . '/install.php?step=key', ENT_QUOTES, 'UTF-8') . '"'), $tag . 'The setup key form posts to ' . $p . '/install.php');
        $setCookies = array_map(static fn(string $line): string => trim((string)preg_replace('/^Set-Cookie:/i', '', $line)), bts_set_cookies($first));
        $sessionCookie = array_values(array_filter($setCookies, static fn(string $cookie): bool => str_starts_with($cookie, 'bms_session_')));
        bts_check($sessionCookie !== [] && preg_match('#;\s*path=' . preg_quote($p . '/', '#') . '(?:;|$)#i', $sessionCookie[0]) === 1, $tag . 'The installer session cookie is limited to ' . $p . '/');
        $direct = bts_http($base . $p . '/_bonumark_stream/setup-key.php', $visitor);
        bts_check($direct['status'] !== 200 && !str_contains($direct['body'], $keyOnDisk), $tag . 'The key file cannot be read over HTTP');

        bts_http($base . $p . '/install.php', $visitor, null, ['headers' => ['Host: ' . $probeAddress]]);
        bts_http($base . $p . '/install.php?step=database', $visitor, null, ['headers' => ['Host: ' . $probeAddress]]);
        bts_check($since('probe') === 0, $tag . 'Without the key a forged Host header makes the installer send no request');

        // A form token comes from whichever installer page this session can see.
        $token = str_contains($first['body'], 'name="install_token"')
            ? bts_token($first['body'], '', 'install_token')
            : bts_token(bts_http($base . $p . '/install.php?step=database', $visitor)['body'], '', 'install_token');
        $databaseStep = bts_http($base . $p . '/install.php?step=database', $visitor, $dbForm($token, 'localhost', 'not-checked'));
        bts_check($databaseStep['status'] === 403 && str_contains($databaseStep['body'], 'Enter the setup key before continuing'), $tag . 'Without the key the database step is refused');
        $setupStep = bts_http($base . $p . '/install.php?step=setup', $visitor, $adminForm($token));
        bts_check($setupStep['status'] === 403 && !is_file($appDir . '/_bonumark_stream/config.php') && !is_file($appDir . '/_bonumark_stream/installed.lock'), $tag . 'Without the key the setup step is refused and nothing is written');
        $stranger = [];
        $noToken = bts_http($base . $p . '/install.php?step=database', $stranger, $dbForm('', 'localhost', 'not-checked'));
        bts_check($noToken['status'] === 403, $tag . 'A database step without a session or token is refused');
        bts_check($since('database') === 0, $tag . 'Without the key no database connection is attempted');

        // 2. Wrong keys are limited per network.
        $wrong = [];
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $wrong[] = bts_http($base . $p . '/install.php?step=key', $visitor, ['install_token' => $token, 'setup_key' => 'WRNG-KEYS-' . $attempt . 'AAA-BBBB-CCCC-DDDD']);
        }
        bts_check(array_map(static fn(array $response): int => $response['status'], $wrong) === [403, 403, 403, 403, 403] && str_contains($wrong[0]['body'], 'That setup key is not correct'), $tag . 'Wrong setup keys are refused');
        $limited = bts_http($base . $p . '/install.php?step=key', $visitor, ['install_token' => $token, 'setup_key' => $keyOnDisk]);
        bts_check($limited['status'] === 429 && str_contains($limited['body'], 'Too many wrong setup keys'), $tag . 'After five wrong keys even the correct key is refused for a while');
        $attemptsPath = $appDir . '/_bonumark_stream/tmp/setup-key-attempts.json';
        $attempts = is_file($attemptsPath) ? (string)file_get_contents($attemptsPath) : '';
        bts_check($attempts !== '' && !str_contains($attempts, '127.0.0.1') && !str_contains($attempts, str_replace('-', '', $keyOnDisk)), $tag . 'The attempt record holds no address and no key');

        // Deleting the key file gives a new key and starts the limit over.
        @unlink($appDir . '/_bonumark_stream/setup-key.php');
        $again = bts_http($base . $p . '/install.php', $visitor);
        $secondKey = bms_installer_key_on_disk($appDir);
        bts_check($secondKey !== '' && $secondKey !== $keyOnDisk && str_contains($again['body'], 'Enter your setup key'), $tag . 'Deleting the key file makes the installer write a new key');
        // When an attempt cannot be recorded, the key is not even compared.
        @unlink($attemptsPath);
        mkdir($attemptsPath);
        $unrecorded = bts_http($base . $p . '/install.php?step=key', $visitor, ['install_token' => bts_token($again['body'], '', 'install_token'), 'setup_key' => $secondKey]);
        rmdir($attemptsPath);
        bts_check($unrecorded['status'] === 503 && str_contains($unrecorded['body'], 'could not record setup key attempts'), $tag . 'A correct key is refused while attempts cannot be recorded');
        $accepted = bts_http($base . $p . '/install.php?step=key', $visitor, ['install_token' => bts_token($again['body'], '', 'install_token'), 'setup_key' => strtolower(str_replace('-', ' ', $secondKey))]);
        bts_check($accepted['status'] === 302 && $accepted['location'] === $p . '/install.php', $tag . 'The new key is accepted, in lowercase and with spaces, and leads to ' . $p . '/install.php');
        bts_check($since('database') === 0, $tag . 'Entering keys attempts no database connection');

        // 3. A session that entered an older key must enter the current one.
        $welcome = bts_http($base . $p . '/install.php', $visitor);
        bts_check($welcome['status'] === 200 && str_contains($welcome['body'], 'Server check') && str_contains($welcome['body'], 'href="' . htmlspecialchars($p . '/install.php?step=database', ENT_QUOTES, 'UTF-8') . '"'), $tag . 'With the key the server check is shown, and Start setup links to ' . $p . '/install.php');
        @unlink($appDir . '/_bonumark_stream/setup-key.php');
        $rotated = bts_http($base . $p . '/install.php?step=database', $visitor);
        $thirdKey = bms_installer_key_on_disk($appDir);
        bts_check(str_contains($rotated['body'], 'Enter your setup key') && !str_contains($rotated['body'], 'name="db_host"'), $tag . 'A new key file ends sessions that entered the old key');
        $accepted = bts_http($base . $p . '/install.php?step=key', $visitor, ['install_token' => bts_token($rotated['body'], '', 'install_token'), 'setup_key' => $thirdKey]);
        bts_check($accepted['status'] === 302, $tag . 'The current key is accepted');

        // 4. Only plain database hosts and names are accepted, and refused
        // details are never connected to.
        $databasePage = bts_http($base . $p . '/install.php?step=database', $visitor);
        $token = bts_token($databasePage['body'], '', 'install_token');
        bts_check(str_contains($databasePage['body'], 'name="db_host"'), $tag . 'With the key the database step shows its form');
        $refused = [
            'host with ;port=' => [$dbForm($token, '127.0.0.1;port=' . $injectionPort, 'not-checked'), 'Enter the database host'],
            'host with ;unix_socket=' => [$dbForm($token, 'localhost;unix_socket=' . $injectionSocket, 'not-checked'), 'Enter the database host'],
            'database name with ;port=' => [$dbForm($token, '127.0.0.1', 'not-checked', getenv('BMS_DB_NAME') . ';port=' . $injectionPort), 'The database name can contain only'],
            'database name with ;unix_socket=' => [$dbForm($token, 'localhost', 'not-checked', getenv('BMS_DB_NAME') . ';unix_socket=' . $injectionSocket), 'The database name can contain only'],
            'bare IPv6 host without brackets' => [$dbForm($token, '::1', 'not-checked'), 'Enter the database host'],
            'port above 65535' => [$dbForm($token, 'db.example.test:70000', 'not-checked'), 'from 1 to 65535'],
        ];
        foreach ($refused as $label => [$form, $message]) {
            $response = bts_http($base . $p . '/install.php?step=database', $visitor, $form);
            bts_check($response['status'] === 200 && str_contains(bms_installer_flash($response['body']), $message), $tag . 'A ' . $label . ' is refused with a plain message');
        }
        bts_check($since('port') === 0 && $since('socket') === 0 && $since('database') === 0, $tag . 'Refused database details are never connected to');

        // With the key, database connection failures all look the same.
        $messages = [];
        foreach (['A closed socket' => ['localhost', 'not-checked'], 'An unknown host' => ['bms-installer-test.invalid', 'not-checked'], 'A wrong password' => [$dbHost, 'wrong-' . bin2hex(random_bytes(4))]] as $label => [$host, $password]) {
            $response = bts_http($base . $p . '/install.php?step=database', $visitor, $dbForm($token, $host, $password));
            $messages[$label] = bms_installer_flash($response['body']);
            bts_check($response['status'] === 200 && str_contains($messages[$label], 'could not connect to the database'), $tag . $label . ' shows the generic connection message');
        }
        bts_check($since('database') === 1, $tag . 'With the key the database step connects to the host it is given');
        bts_check(count(array_unique($messages)) === 1, $tag . 'Every connection failure shows exactly the same message');
        $leaks = array_filter(['SQLSTATE', 'refused', 'denied', 'getaddrinfo', 'gone away', 'Lost connection', 'No such file', 'bms-installer-test.invalid', $dbHost], static fn(string $needle): bool => stripos((string)reset($messages), $needle) !== false);
        bts_check($leaks === [], $tag . 'The connection message names no cause, host, or server error');

        $connected = bts_http($base . $p . '/install.php?step=database', $visitor, $dbForm($token, $installHost, (string)getenv('BMS_DB_PASS')));
        bts_check($connected['status'] === 302 && $connected['location'] === $p . '/install.php?step=setup', $tag . 'Correct database details (' . ($installHost === $dbHost ? 'plain host' : 'host:port') . ') continue to ' . $p . '/install.php?step=setup');
        $setupPage = bts_http($base . $p . '/install.php?step=setup', $visitor);
        bts_check($setupPage['status'] === 200 && str_contains($setupPage['body'], 'Verified:'), $tag . 'Site setup verifies the private folder is blocked');
        $installed = bts_http($base . $p . '/install.php?step=setup', $visitor, $adminForm(bts_token($setupPage['body'], '', 'install_token')));
        bts_check($installed['status'] === 302 && rtrim($installed['location'], '/') === $p . '/admin', $tag . 'Installation completes with the key and leads to ' . $p . '/admin');
        clearstatcache();
        bts_check(is_file($appDir . '/_bonumark_stream/config.php') && is_file($appDir . '/_bonumark_stream/installed.lock'), $tag . 'Installation writes config.php and installed.lock');
        bts_check(!is_file($appDir . '/_bonumark_stream/setup-key.php') && !is_file($attemptsPath), $tag . 'Installation deletes the setup key and its attempt record');
        bts_check(bts_http($base . $p . '/admin/', $visitor)['status'] === 200, $tag . 'The new owner is signed in to Admin');

        // 5. A re-run on the installed site is still refused.
        $rerunBefore = $connections('database');
        $rerun = bts_http($base . $p . '/install.php', $stranger);
        $rerunPost = bts_http($base . $p . '/install.php?step=database', $stranger, $dbForm('', 'localhost', 'not-checked'));
        $rerunKey = bts_http($base . $p . '/install.php?step=key', $stranger, ['setup_key' => $thirdKey]);
        bts_check($rerun['status'] === 302 && $rerun['location'] === $p . '/admin/login.php' && $rerunPost['status'] === 302 && $rerunKey['status'] === 302, $tag . 'The installer refuses to run again on the installed site');
        bts_check($connections('database') === $rerunBefore && !is_file($appDir . '/_bonumark_stream/setup-key.php'), $tag . 'The refused re-run connects to nothing and writes no new key');
        $login = [];
        $loginPage = bts_http($base . $p . '/admin/login.php', $login);
        preg_match('/name="csrf_token"\s+value="([^"]+)"/', $loginPage['body'], $csrf);
        $signIn = bts_http($base . $p . '/admin/login.php', $login, ['csrf_token' => html_entity_decode((string)($csrf[1] ?? ''), ENT_QUOTES, 'UTF-8'), 'username' => 'owner', 'password' => 'Correct-Horse-Battery-45!']);
        bts_check($signIn['status'] === 302 && bts_http($base . $p . '/admin/', $login)['status'] === 200, $tag . 'The installed owner can sign in');

        // 6. At runtime bms_db() reads config.php: a semicolon in the host or
        // database name is refused with a clear error, plain hosts and
        // host:port keep working. The refused values point at this test's
        // loopback listeners, so any connection they caused would be counted.
        $configPath = $appDir . '/_bonumark_stream/config.php';
        $originalConfig = (string)file_get_contents($configPath);
        $installedConfig = (static fn(string $file): array => require $file)($configPath);
        bts_check((string)($installedConfig['database']['host'] ?? '') === $installHost, $tag . 'config.php keeps the database host as entered');
        $useDatabase = static function (array $database) use ($configPath, $installedConfig): void {
            $config = $installedConfig;
            $config['database'] = array_merge($config['database'], $database);
            file_put_contents($configPath, "<?php\nreturn " . var_export($config, true) . ";\n");
        };
        $runtime = static fn(): string => bms_installer_cli($appDir, 'try { bms_db()->query("SELECT 1"); echo "CONNECTED"; } catch (Throwable $e) { echo "ERROR: " . $e->getMessage(); }');
        $portBefore = $connections('port');
        $useDatabase(['host' => '127.0.0.1;port=' . $injectionPort]);
        bts_check(str_starts_with($runtime(), 'ERROR: The database host in _bonumark_stream/config.php contains a semicolon') && $connections('port') === $portBefore, $tag . 'At runtime a config.php host with ;port= is refused with a clear error and never connected to');
        $useDatabase(['host' => 'localhost;unix_socket=' . $injectionSocket]);
        bts_check(str_starts_with($runtime(), 'ERROR: The database host in _bonumark_stream/config.php contains a semicolon') && $since('socket') === 0, $tag . 'At runtime a config.php host with ;unix_socket= is refused');
        $useDatabase(['host' => '127.0.0.1', 'name' => getenv('BMS_DB_NAME') . ';port=' . $injectionPort]);
        bts_check(str_starts_with($runtime(), 'ERROR: The database name in _bonumark_stream/config.php contains a semicolon') && $connections('port') === $portBefore, $tag . 'At runtime a config.php database name with ;port= is refused');
        $useDatabase(['host' => $dbHost]);
        bts_check($runtime() === 'CONNECTED', $tag . 'At runtime a plain config.php host keeps working');
        $useDatabase(['host' => $dbHost . ':' . $dbPort]);
        bts_check($runtime() === 'CONNECTED', $tag . 'At runtime a config.php host:port keeps working');
        if (!$external) {
            // The built-in server reads config.php on every request.
            $useDatabase(['host' => '127.0.0.1;port=' . $injectionPort]);
            $errorLog = $temporary . '/php-errors.log';
            clearstatcache();
            $loggedBefore = is_file($errorLog) ? (int)filesize($errorLog) : 0;
            $failed = bts_http($base . $p . '/admin/login.php', $login);
            clearstatcache();
            $logged = is_file($errorLog) ? (string)file_get_contents($errorLog, false, null, $loggedBefore) : '';
            bts_check($failed['status'] >= 500 && $connections('port') === $portBefore, $tag . 'A request with a refused config.php host fails without connecting');
            bts_check(str_contains($logged, 'The database host in _bonumark_stream/config.php contains a semicolon'), $tag . 'The PHP error log names the refused config.php host');
        }
        file_put_contents($configPath, $originalConfig);
        bts_check(bts_http($base . $p . '/admin/', $visitor)['status'] === 200, $tag . 'Admin works again with the installed config.php');
    }
} catch (Throwable $e) {
    bts_check(false, 'The installer test ran without error (' . get_class($e) . ': ' . $e->getMessage() . ')');
}

// Sockets are not regular files: remove them here.
@unlink($socket);
if (isset($injectionSocket)) {
    @unlink($injectionSocket);
}
if (bts_failed()) {
    $serverLogs = array_map(static fn(string $site): string => bts_site($site)['root'] . '/http.log', $sites);
    foreach ([...$serverLogs, $temporary . '/php-errors.log', $temporary . '/listener-errors.log'] as $log) {
        if (is_file($log)) {
            fwrite(STDERR, basename($log) . ":\n" . substr((string)file_get_contents($log), -3000) . "\n");
        }
    }
}
bts_finish('Installer runtime test');
