<?php
/**
 * The first install: HTTP regression test of the installer (Work 86F).
 *
 * - Before anything is made, the installer checks the lengths of the display
 *   name, the email address and the table prefix, and that the database user
 *   can create, change and drop a table. The table it tries that on is gone
 *   after.
 * - Install pressed twice ends signed in, and no setup key file stays on an
 *   installed site.
 * - A session PHP can't give a new ID keeps nothing under the ID the browser
 *   had, at the setup key and at the end.
 * - A request without a session is told of cookies and of PHP's session folder.
 * - On a PHP that is too old, install.php says so before it loads anything.
 * - The redirect from Home to the installer isn't kept by the browser.
 * - A database host that takes the connection and never answers, such as the
 *   port of another program, is given up after a while (Work 93). The tables
 *   are made however long that takes.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS, optional
 * BMS_DB_PORT, and requires BMS_DB_DANGER_RESET=1. Only random bms_t* tables
 * are created and removed. The part with a database user that lacks a right
 * runs with PHP's own refusals, and also with a real one where BMS_DB_USER
 * may make users. BMS_FIRST_INSTALL_TEST_SOURCE names another tree.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
require __DIR__ . '/fixtures/database-relay.php';
bts_require_database();

$source = rtrim((string)getenv('BMS_FIRST_INSTALL_TEST_SOURCE') ?: dirname(__DIR__), '/');
const FI_PASSWORD = 'First-Owner-Pass-51!';

/** An uninstalled copy. */
function fi_site(array $options = []): string
{
    global $source;
    $site = bts_site_start($options + ['source' => $source, 'install' => false]);
    @unlink(bts_site($site)['root'] . '/_bonumark_stream/setup-key.php');
    return $site;
}

function fi_file(string $site, string $name): string
{
    clearstatcache();
    return bts_site($site)['root'] . '/_bonumark_stream/' . $name;
}

function fi_text(array $response): string
{
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string)preg_replace('#<head>.*?</head>#s', '', $response['body'])), ENT_QUOTES, 'UTF-8')) ?? '');
}

function fi_token(array $page): string
{
    return bts_token($page['body'], '', 'install_token');
}

/** The setup key's step. */
function fi_key(string $site, array &$cookies): array
{
    $page = bts_request($site, '/install.php', $cookies);
    preg_match('/Setup key: ([A-Z0-9-]+)/', (string)@file_get_contents(fi_file($site, 'setup-key.php')), $key);
    return bts_request($site, '/install.php?step=key', $cookies, ['install_token' => fi_token($page), 'setup_key' => (string)($key[1] ?? '')]);
}

function fi_database(string $site, array &$cookies, array $fields = []): array
{
    $page = bts_request($site, '/install.php?step=database', $cookies);
    $port = (string)getenv('BMS_DB_PORT');
    return bts_request($site, '/install.php?step=database', $cookies, $fields + ['install_token' => fi_token($page), 'db_name' => (string)getenv('BMS_DB_NAME'), 'db_user' => (string)getenv('BMS_DB_USER'),
        'db_password' => (string)getenv('BMS_DB_PASS'), 'db_host' => (string)getenv('BMS_DB_HOST') . ($port !== '' && !str_contains((string)getenv('BMS_DB_HOST'), ':') ? ':' . $port : ''), 'table_prefix' => bts_site($site)['prefix']]);
}

function fi_setup_fields(string $site, array &$cookies): array
{
    return ['install_token' => fi_token(bts_request($site, '/install.php?step=setup', $cookies)), 'site_name' => 'First Site', 'site_tagline' => '', 'timezone' => 'UTC', 'display_name' => 'First Owner',
        'username' => 'owner', 'email' => 'owner@example.test', 'password' => FI_PASSWORD, 'confirm_password' => FI_PASSWORD, 'private_storage_verified' => '1'];
}

/** The tables under $prefix. */
function fi_tables(string $prefix): array
{
    $stmt = bts_pdo()->prepare('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ? ORDER BY TABLE_NAME');
    $stmt->execute([addcslashes($prefix, '_%\\') . '%']);
    return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

bts_section('What the installer checks before it makes anything', static function (): void {
    $site = fi_site();
    $prefix = bts_site($site)['prefix'];
    $jar = [];
    $home = bts_request($site, '/', $jar);
    bts_check($home['status'] === 302 && $home['location'] === '/install.php' && bts_header($home, 'Cache-Control') === 'no-store', 'Home leads to the installer, and no browser keeps that (Cache-Control: ' . bts_header($home, 'Cache-Control') . ')');
    bts_check_same(fi_key($site, $jar)['status'], 302, 'The setup key\'s step');
    foreach (['my-blog_' => 'The table prefix can have letters, numbers and underscores only.', str_repeat('p', 24) . '_' => 'The table prefix is too long. Keep it to 24 characters.'] as $written => $says) {
        bts_check(str_contains(fi_text(fi_database($site, $jar, ['table_prefix' => $written])), $says), 'The prefix ' . $written . ': "' . $says . '"');
    }
    bts_check(!is_file(fi_file($site, 'config.php')) && fi_tables($prefix) === [] && fi_tables(str_repeat('p', 20)) === [], 'Nothing is made for them');
    $passed = fi_database($site, $jar);
    bts_check($passed['status'] === 302 && fi_tables($prefix) === [], 'The database step goes on, and leaves no table (' . bts_show(fi_tables($prefix)) . ')');

    $fields = fi_setup_fields($site, $jar);
    $long = str_repeat('a', 60) . '@' . str_repeat('b', 60) . '.' . str_repeat('c', 60) . '.example.test';
    foreach ([['display_name' => str_repeat('R', 121)], ['email' => $long], ['display_name' => "\u{200B}"]] as $wrong) {
        $response = bts_request($site, '/install.php?step=setup', $jar, $wrong + $fields);
        $says = ['Display name is too long. Keep it under 120 characters.', 'Email address is too long. Keep it to 190 characters.', 'Display name cannot be empty.'];
        bts_check(array_filter($says, static fn(string $line): bool => str_contains(fi_text($response), $line)) !== [] && !is_file(fi_file($site, 'config.php')) && fi_tables($prefix) === [],
            'A ' . array_key_first($wrong) . ' of ' . mb_strlen((string)reset($wrong)) . ' characters is refused, and nothing is made');
    }
    bts_check(str_contains(fi_text(bts_request($site, '/install.php?step=setup', $jar)), 'a forgotten password can be reset only through this address'), 'The email field says what the address is for');
    $installed = bts_request($site, '/install.php?step=setup', $jar, ['display_name' => str_repeat("\u{00E9}", 120)] + $fields);
    bts_check($installed['status'] === 302 && $installed['location'] === '/admin', 'A display name of 120 letters installs at once after them (HTTP ' . $installed['status'] . ')');
    $tables = array_map(static fn(string $table): string => substr($table, strlen($prefix)), fi_tables($prefix));
    $longest = max(array_map('strlen', $tables));
    bts_check($longest + 24 <= 64, 'The longest prefix leaves room for the longest table name (' . $longest . ' characters)');
    bts_check_same(bts_request($site, '/admin/', $jar)['status'], 200, 'Admin, signed in');
    bts_site_stop($site);
});

bts_section('A port where another program listens', static function (): void {
    $site = fi_site();
    // One second in place of thirty.
    $file = bts_site($site)['root'] . '/_bonumark_stream/app/database.php';
    file_put_contents($file, preg_replace('/^const BMS_DATABASE_ANSWER_SECONDS = 30;$/m', 'const BMS_DATABASE_ANSWER_SECONDS = 1;', (string)file_get_contents($file)));
    $relay = bts_relay_start();
    $jar = [];
    fi_key($site, $jar);
    $relay['say']('silent');
    $answer = fi_database($site, $jar, ['db_host' => $relay['address']]);
    bts_check($answer['status'] === 200 && str_contains(fi_text($answer), 'Bonumark Stream could not connect to the database with these details.') && $relay['connections']() === 1, 'A server that takes the connection and says nothing is tried once, and the installer says that it could not connect (HTTP ' . $answer['status'] . ')');
    $relay['say']('');
    bts_check_same(fi_database($site, $jar, ['db_host' => $relay['address']])['status'], 302, 'The database step once it answers');
    $fields = fi_setup_fields($site, $jar);
    $relay['say']('silent');
    $answer = bts_request($site, '/install.php?step=setup', $jar, $fields);
    bts_check($answer['status'] === 200 && str_contains(fi_text($answer), 'could not connect to the database') && !is_file(fi_file($site, 'config.php')), 'So does the last step, and nothing is made (HTTP ' . $answer['status'] . ')');
    $relay['say']('hold 3 CREATE TABLE IF NOT EXISTS `' . bts_site($site)['prefix'] . 'users`');
    $answer = bts_request($site, '/install.php?step=setup', $jar, $fields);
    $relay['say']('');
    bts_check($answer['status'] === 302 && $answer['location'] === '/admin' && bts_request($site, '/admin/', $jar)['status'] === 200, 'A table that takes long is waited for (HTTP ' . $answer['status'] . ' ' . substr(fi_text($answer), 0, 200) . ')');
    bts_site_stop($site);
});

bts_section('A database user that may not change tables', static function () use ($source): void {
    $code = 'require ' . var_export($source . '/_bonumark_stream/app/database.php', true) . '; ini_set("error_log", "/dev/null");' . <<<'PHP'
        final class Refusing extends PDO {
            public array $asked = [];
            public function __construct(private string $refused) {}
            public function exec(string $statement): int|false {
                $this->asked[] = strtok($statement, ' ') . (str_contains($statement, 'ADD KEY') ? ' ADD KEY' : '');
                if (preg_match($this->refused, $statement) === 1) { throw new PDOException('SQLSTATE[42000]: 1142 command denied to user \'secret_user\'@\'localhost\''); }
                return 0;
            }
        }
        $results = [];
        foreach (['none' => '/^$/', 'drop' => '/^DROP/', 'create' => '/^CREATE/', 'alter' => '/ADD COLUMN/', 'index' => '/ADD KEY/'] as $name => $refused) {
            $pdo = new Refusing($refused);
            try { bms_database_require_table_rights($pdo, ['prefix' => 'bms_t_']); $said = ''; } catch (RuntimeException $e) { $said = $e->getMessage(); }
            $results[$name] = [$said, implode(', ', $pdo->asked)];
        }
        echo json_encode($results);
        PHP;
    $run = bts_capture([PHP_BINARY, '-r', $code]);
    $results = json_decode($run['stdout'], true);
    if (!is_array($results)) {
        bts_check(false, 'The rights check runs (' . trim($run['stdout'] . $run['stderr']) . ')');
        return;
    }
    bts_check_same($results['none'], ['', 'DROP, CREATE, ALTER, ALTER ADD KEY, DROP'], 'With every right, what is asked');
    foreach (['drop' => ['drop', 'DROP'], 'create' => ['create', 'DROP, CREATE'], 'alter' => ['alter', 'DROP, CREATE, ALTER, DROP'], 'index' => ['add an index to', 'DROP, CREATE, ALTER, ALTER ADD KEY, DROP']] as $right => [$words, $asked]) {
        bts_check(str_starts_with($results[$right][0], 'The database user could connect, but could not ' . $words . ' a table in this database.') && !str_contains($results[$right][0], 'secret_user') && $results[$right][1] === $asked,
            'Without the right to ' . $right . ', the installer says so, and leaves no table behind (' . $results[$right][1] . ')');
    }

    $user = 'bms_t' . bin2hex(random_bytes(4));
    $pdo = bts_pdo();
    try {
        foreach (['localhost', '%'] as $host) {
            $pdo->exec("CREATE USER '{$user}'@'{$host}' IDENTIFIED BY 'Fewer-Rights-51!'");
            $pdo->exec('GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, INDEX ON `' . getenv('BMS_DB_NAME') . "`.* TO '{$user}'@'{$host}'");
        }
    } catch (PDOException) {
        bts_skip('A real user without ALTER', 'BMS_DB_USER may not make users here');
        return;
    }
    try {
        $site = fi_site();
        $jar = [];
        fi_key($site, $jar);
        $response = fi_database($site, $jar, ['db_user' => $user, 'db_password' => 'Fewer-Rights-51!']);
        bts_check(str_contains(fi_text($response), 'could not alter a table in this database') && fi_tables(bts_site($site)['prefix']) === [] && !is_file(fi_file($site, 'config.php')), 'A real user without ALTER is refused at the database step, and nothing stays (' . substr(fi_text($response), 0, 200) . ')');
        bts_site_stop($site);
    } finally {
        foreach (['localhost', '%'] as $host) {
            $pdo->exec("DROP USER IF EXISTS '{$user}'@'{$host}'");
        }
    }
});

bts_section('Install pressed twice', static function (): void {
    $site = fi_site();
    $jar = [];
    fi_key($site, $jar);
    fi_database($site, $jar);
    $fields = fi_setup_fields($site, $jar);
    $stranger = [];
    $first = bts_send($site, '/install.php?step=setup', $jar, $fields);
    usleep(150000);
    // The browser drops the first answer, and shows the second's.
    $second = $jar;
    $answer = bts_request($site, '/install.php?step=setup', $second, $fields);
    $earlier = bts_answer($first);
    bts_check($earlier['status'] === 302, 'The first press installs the site (HTTP ' . $earlier['status'] . ')');
    bts_check($answer['status'] === 302 && $answer['location'] === '/admin', 'The second leads into Admin (HTTP ' . $answer['status'] . ' ' . $answer['location'] . ')');
    bts_check_same(bts_request($site, '/admin/', $second)['status'], 200, 'Admin, with the second answer\'s cookies');
    bts_check(!is_file(fi_file($site, 'setup-key.php')), 'No setup key file stays');
    bts_check_same((int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . 'users`')->fetchColumn(), 1, 'The accounts of the site');

    $response = bts_request($site, '/install.php?step=setup', $stranger, $fields);
    bts_check($response['location'] === '/admin/login.php' && bts_request($site, '/admin/', $stranger)['status'] === 302, 'The same form from another browser leads to sign-in');
    $without = $jar;
    $response = bts_request($site, '/install.php?step=setup', $without, ['install_token' => 'x'] + $fields);
    bts_check($response['location'] === '/admin/login.php' && bts_request($site, '/admin/', $without)['status'] === 302, 'So does one of the same browser without the form\'s token');
    foreach (glob(bts_site($site)['root'] . '/sessions/sess_*') ?: [] as $file) {
        file_put_contents($file, preg_replace_callback('/("at";i:)(\d+)/', static fn(array $match): string => $match[1] . ((int)$match[2] - 61), (string)file_get_contents($file)));
    }
    $late = $jar;
    $response = bts_request($site, '/install.php?step=setup', $late, $fields);
    bts_check($response['location'] === '/admin/login.php' && bts_request($site, '/admin/', $late)['status'] === 302, 'And after a minute, so does the browser that installed the site');

    // A key file made while the site's files were lost, and put back.
    foreach (['/install.php', '/admin/login.php', '/'] as $path) {
        file_put_contents(fi_file($site, 'setup-key.php'), "<?php\n");
        $visitor = [];
        bts_request($site, $path, $visitor);
        bts_check(!is_file(fi_file($site, 'setup-key.php')), 'A key file on an installed site goes once someone opens ' . $path);
    }
    bts_site_stop($site);
});

bts_section('Where PHP can\'t give the session a new ID', static function (): void {
    // As after output: a copy of the installer prints before it asks for one.
    $print = static function (string $site, string $before): bool {
        $file = fi_file($site, 'app/installer.php');
        $code = (string)@file_get_contents($file);
        $changed = str_replace($before, "echo ' '; flush(); " . $before, $code);
        file_put_contents($file, $changed);
        return $changed !== $code;
    };
    $ini = ['php_ini' => ['output_buffering=0', 'opcache.enable=0']];
    $site = fi_site($ini);
    $jar = [];
    $page = bts_request($site, '/install.php', $jar);
    $planted = $jar;
    if (!$print($site, 'if (!bms_regenerate_session()) {')) {
        bts_check(false, 'The installer looks at whether its session got a new ID');
        return;
    }
    $response = fi_key($site, $jar);
    bts_check(str_contains(fi_text($response), 'Enter the setup key again') && str_contains(fi_text($response), 'the installer did not go on'), 'At the setup key, the installer says so and doesn\'t go on');
    foreach (['the browser' => $jar, 'a copy of its cookie' => $planted] as $who => $cookies) {
        bts_check(str_contains(fi_text(bts_request($site, '/install.php?step=database', $cookies)), 'Enter your setup key'), 'With ' . $who . ', the installer asks for the setup key');
    }
    bts_site_stop($site);

    $site = fi_site($ini);
    $jar = [];
    fi_key($site, $jar);
    fi_database($site, $jar);
    $fields = fi_setup_fields($site, $jar);
    $print($site, 'if (bms_regenerate_session(false, [])) {');
    $planted = $jar;
    $response = bts_request($site, '/install.php?step=setup', $jar, $fields);
    bts_check(str_contains(fi_text($response), 'Bonumark Stream is installed') && str_contains($response['body'], 'href="/admin/login.php"'), 'At the end, the installer says that the site is installed, and leads to sign-in');
    foreach (['The browser' => $jar, 'A copy of its cookie' => $planted] as $who => $cookies) {
        $again = bts_request($site, '/install.php?step=setup', $cookies, $fields);
        bts_check(bts_request($site, '/admin/', $cookies)['status'] === 302 && $again['location'] === '/admin/login.php', $who . ' isn\'t signed in');
    }
    $owner = bts_login($site, 'owner', FI_PASSWORD);
    bts_check_same(bts_request($site, '/admin/', $owner)['status'], 200, 'Admin, once the new owner has signed in');
    bts_site_stop($site);
});

bts_section('A request that brings no session', static function (): void {
    $says = 'allow cookies for this site in your browser. If they are allowed, PHP can\'t keep sessions: the folder that session.save_path names in PHP\'s settings has to be one PHP can write to.';
    foreach (['a browser without cookies' => [], 'PHP without a session folder' => ['php_ini' => ['session.save_path=/nowhere/at/all']]] as $what => $options) {
        $site = fi_site($options);
        $none = [];
        $page = bts_request($site, '/install.php', $none);
        $none = [];
        $response = bts_request($site, '/install.php?step=key', $none, ['install_token' => fi_token($page), 'setup_key' => 'x']);
        bts_check($response['status'] === 403 && str_contains(fi_text($response), $says), 'With ' . $what . ', the installer names cookies and PHP\'s session folder (' . substr(fi_text($response), 0, 90) . ')');
        bts_site_stop($site);
    }
    $site = fi_site();
    $jar = [];
    bts_request($site, '/install.php', $jar);
    bts_check(str_contains(fi_text(bts_request($site, '/install.php?step=key', $jar, ['install_token' => 'x', 'setup_key' => 'x'])), 'The installer request token was missing or invalid.'), 'With a session and a wrong token, it says that the token is wrong');
    bts_site_stop($site);
});

bts_section('A PHP that is too old', static function () use ($source): void {
    // install.php and Home as they are, but for the version they ask for, in
    // a folder without the site's other files.
    $folder = bts_temp_dir('old-php');
    foreach (['install.php', 'index.php'] as $name) {
        file_put_contents($folder . '/' . $name, str_replace('PHP_VERSION_ID < 80100', 'PHP_VERSION_ID < 990000', (string)file_get_contents($source . '/' . $name)));
    }
    $log = $folder . '/server.log';
    $address = bts_serve(['-t', $folder], $log);
    $jar = [];
    $response = bts_http('http://' . $address . '/install.php', $jar);
    bts_check($response['status'] === 503 && str_contains(fi_text($response), 'It needs PHP 8.1 or newer, and this server runs PHP ' . PHP_VERSION . ' for this site.'), 'install.php says which PHP it needs, and loads nothing (HTTP ' . $response['status'] . ')');
    $response = bts_http('http://' . $address . '/index.php', $jar);
    bts_check($response['status'] === 302 && $response['location'] === 'install.php', 'Home leads there (HTTP ' . $response['status'] . ' ' . $response['location'] . ')');
    bts_serve_stop($address);
    // No PHP that old is at hand: what PHP 5.4 can't read is looked for.
    foreach (['install.php', 'index.php'] as $name) {
        $newer = [];
        $tokens = PhpToken::tokenize((string)file_get_contents($source . '/' . $name));
        foreach ($tokens as $index => $token) {
            // A ':' right after a ')' starts a return type here.
            $returns = $token->text === ':' && $index > 0 && $tokens[$index - 1]->text === ')';
            if ($returns || $token->is([T_COALESCE, T_COALESCE_EQUAL, T_FN, T_MATCH, T_SPACESHIP, T_ELLIPSIS, T_NULLSAFE_OBJECT_OPERATOR, T_ENUM, T_ATTRIBUTE, T_POW, T_READONLY])) {
                $newer[] = $token->text . ' on line ' . $token->line;
            }
        }
        bts_check($newer === [], $name . ' has none of the syntax PHP got after 5.4 (' . bts_show($newer) . ')');
    }
});

bts_finish('First install test');
