<?php
/**
 * The shared harness for the runtime tests.
 *
 * A runtime test runs Bonumark itself: over HTTP, on the command line, or
 * against the test database. This file gives every such test the same parts:
 *
 * - Checks. bts_check() records a check and goes on; bts_expect() records it
 *   and stops the test, or the section, at the first failure; bts_check_same()
 *   checks a value and shows it; bts_skip() says what was not checked and
 *   why. bts_section() runs one part of a test and bts_finish() prints the
 *   summary and exits with the result.
 * - Disposable installs. bts_site_start() copies an application tree into a
 *   new temporary directory, writes a configuration with a random table
 *   prefix, installs the schema and the accounts through the install's own
 *   code, and serves the copy with PHP's built-in server on a free loopback
 *   port, through a router that applies the shipped Apache rules.
 *   bts_site_stop() stops the server and removes the directory and every
 *   table with that prefix. bts_run() runs code inside the install.
 *   bts_serve() serves files a test made itself, and bts_command() runs a
 *   command, such as a browser test, with a time limit; bts_capture() runs
 *   a short one and returns its output. bts_start() starts a process that
 *   runs beside the test, such as a worker, and bts_wait() waits for it.
 * - HTTP. bts_request() and bts_http() send one request and keep the cookies
 *   the response sets; bts_token(), bts_form_fields() and bts_login() read
 *   and submit forms as a browser does.
 * - Cleanup. Every server, table prefix, temporary file and helper process
 *   the harness or a test creates is tracked, and removed when the test
 *   ends: on success, on a failure, on an uncaught error, and when the run
 *   is stopped by a signal. A small cleanup process started with the first
 *   tracked resource does the same if the test process itself is killed.
 *   Temporary files go in one folder of the run: sys_get_temp_dir() names
 *   it in the test, and TMPDIR in every process the test starts. A site at
 *   a fixed place is the exception: see bts_site_start().
 *   bts_on_cleanup() adds a step of the test's own, which runs first.
 *
 * Nothing else is touched: no installed site, no system service.
 *
 * The application tree is the checkout the test runs from unless the test
 * passes another one, for example a checkout of an earlier commit, so a test
 * can show what that tree does. Never point it at an installed site.
 *
 * A site with a database requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER,
 * BMS_DB_PASS and BMS_DB_DANGER_RESET=1. BMS_TEST_SITE_KEEP=1 keeps the
 * temporary files for a look afterwards; servers and tables are removed
 * still. CLI only.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

// The cleanup process: php disposable-site.php --cleanup <test process id>.
if (($argv[1] ?? '') === '--cleanup' && realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    bts_cleanup_process((int)($argv[2] ?? 0));
    exit(0);
}

const BTS_OWNER_PASSWORD = 'Disposable-Owner-Pass-51!';

/** Thrown by bts_expect() when its check fails: the test or the section stops there. */
final class BtsStop extends RuntimeException
{
}

$GLOBALS['bts_checks'] = 0;
$GLOBALS['bts_failures'] = [];
$GLOBALS['bts_skips'] = [];
$GLOBALS['bts_sites'] = [];
$GLOBALS['bts_servers'] = [];
$GLOBALS['bts_processes'] = [];
$GLOBALS['bts_tracked'] = ['process' => [], 'tables' => [], 'path' => []];
$GLOBALS['bts_cleanup_pipe'] = null;
$GLOBALS['bts_cleanup_handle'] = null;
$GLOBALS['bts_cleanup_steps'] = [];

register_shutdown_function('bts_cleanup');
set_exception_handler('bts_uncaught');
if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    foreach ([SIGINT, SIGTERM, SIGHUP] as $signal) {
        pcntl_signal($signal, static function (int $signal): void {
            fwrite(STDERR, "\nStopped by signal {$signal}; removing the test's servers, tables and files.\n");
            // exit() runs the shutdown functions, bts_cleanup() among them.
            exit(128 + $signal);
        });
    }
}

// One temporary folder for the run. From here on sys_get_temp_dir() and
// tempnam() name it, and the sites, browsers and commands the test starts
// find it in TMPDIR, so every temporary file of the run lands in it and
// goes with the rest when the test ends, also when the test is killed. A
// test that another test starts shares that test's folder. Other accounts,
// such as the web server test's Apache and Nginx workers, can pass through
// it to a folder the test opens to them, but cannot list it.
$GLOBALS['bts_system_temp'] = rtrim((string)(getenv('BTS_SYSTEM_TEMP') ?: ini_get('sys_temp_dir') ?: getenv('TMPDIR') ?: '/tmp'), '/');
if ((string)getenv('BTS_RUN_TEMP') === '' || !is_dir((string)getenv('BTS_RUN_TEMP'))) {
    $btsRunTemp = $GLOBALS['bts_system_temp'] . '/bms-run-' . bin2hex(random_bytes(6));
    if (@mkdir($btsRunTemp, 0711)) {
        @chmod($btsRunTemp, 0711);
        putenv('BTS_SYSTEM_TEMP=' . $GLOBALS['bts_system_temp']);
        putenv('BTS_RUN_TEMP=' . $btsRunTemp);
        putenv('TMPDIR=' . $btsRunTemp);
        bts_track('path', $btsRunTemp);
    }
    unset($btsRunTemp);
}

// ---------------------------------------------------------------- Checks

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

/** Record one check and go on, whatever its result. */
function bts_check(bool $condition, string $label): bool
{
    $GLOBALS['bts_checks']++;
    fwrite(STDOUT, ($condition ? 'PASS ' : 'FAIL ') . $label . "\n");
    if (!$condition) {
        $GLOBALS['bts_failures'][] = $label;
    }
    return $condition;
}

/**
 * Record one check; when it fails, stop: the section it is in, or the test.
 * For checks that later steps depend on.
 */
function bts_expect(bool $condition, string $label): void
{
    if (!bts_check($condition, $label)) {
        throw new BtsStop($label);
    }
}

/**
 * Record that $actual is $expected: "<what> reads <expected>", and what it
 * read instead when it is not.
 */
function bts_check_same(mixed $actual, mixed $expected, string $what): bool
{
    return bts_check($actual === $expected, $what . ' reads ' . bts_show($expected) . ($actual === $expected ? '' : ' (got ' . bts_show($actual) . ')'));
}

/** A value as a check's label shows it. */
function bts_show(mixed $value): string
{
    return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: 'null';
}

/** Say that something was not checked, and why. A skip is never a pass. */
function bts_skip(string $label, string $reason): void
{
    $GLOBALS['bts_skips'][] = $label;
    fwrite(STDOUT, 'SKIP ' . $label . ': ' . $reason . "\n");
}

/** Run one section; an unexpected exception is reported as one failure. */
function bts_section(string $label, callable $callback): void
{
    fwrite(STDOUT, "\n== {$label}\n");
    try {
        $callback();
    } catch (BtsStop $stop) {
        fwrite(STDOUT, "The section stopped at its first failure.\n");
    } catch (Throwable $e) {
        bts_check(false, $label . ' ran without error (' . bts_describe($e) . ')');
    }
}

function bts_describe(Throwable $e): string
{
    return get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine();
}

/** How many checks the test has recorded so far. */
function bts_count(): int
{
    return (int)$GLOBALS['bts_checks'];
}

/** Whether a check has failed so far. */
function bts_failed(): bool
{
    return $GLOBALS['bts_failures'] !== [];
}

/** Remove what the test made, print the summary, and exit with the test result. */
function bts_finish(string $name): never
{
    bts_cleanup();
    $failed = count($GLOBALS['bts_failures']);
    $skipped = count($GLOBALS['bts_skips']);
    fwrite(STDOUT, "\n{$name}: " . ($GLOBALS['bts_checks'] - $failed) . " passed, {$failed} failed"
        . ($skipped > 0 ? ", {$skipped} skipped" : '') . ".\n");
    exit($failed === 0 && $GLOBALS['bts_checks'] > 0 ? 0 : 1);
}

/** An exception no section caught ends the test as a failure. */
function bts_uncaught(Throwable $e): void
{
    if (!$e instanceof BtsStop) {
        bts_check(false, 'The test ran without error (' . bts_describe($e) . ')');
        fwrite(STDERR, $e->getTraceAsString() . "\n");
    }
    bts_finish(basename((string)($_SERVER['SCRIPT_FILENAME'] ?? 'Test'), '.php'));
}

// ---------------------------------------------------------------- Cleanup

/**
 * Track a resource until bts_untrack(): a process (its id, and text its
 * command line holds, to be sure of it), a table prefix, or a path.
 */
function bts_track(string $kind, string $value, string $match = ''): void
{
    $GLOBALS['bts_tracked'][$kind][$value] = $match;
    bts_cleanup_send(['op' => 'track', 'kind' => $kind, 'value' => $value, 'match' => $match]);
}

function bts_untrack(string $kind, string $value): void
{
    if (!isset($GLOBALS['bts_tracked'][$kind][$value])) {
        return;
    }
    unset($GLOBALS['bts_tracked'][$kind][$value]);
    bts_cleanup_send(['op' => 'untrack', 'kind' => $kind, 'value' => $value]);
}

/** A new temporary directory, removed when the test ends. */
function bts_temp_dir(string $label = 'files'): string
{
    $path = sys_get_temp_dir() . '/bms-test-' . preg_replace('/[^a-z0-9-]+/i', '-', $label) . '-' . bin2hex(random_bytes(6));
    if (!mkdir($path, 0700, true)) {
        throw new RuntimeException('Could not create a temporary directory.');
    }
    bts_track('path', $path);
    return $path;
}

/**
 * The system's temporary folder, outside the run's own: for a report a
 * person reads after the test, which the test names and does not remove.
 */
function bts_system_temp_dir(): string
{
    return $GLOBALS['bts_system_temp'];
}

/** A path for a new temporary file, removed when the test ends. */
function bts_temp_file(string $label = 'file', string $suffix = ''): string
{
    $path = sys_get_temp_dir() . '/bms-test-' . preg_replace('/[^a-z0-9-]+/i', '-', $label) . '-' . bin2hex(random_bytes(6)) . $suffix;
    bts_track('path', $path);
    return $path;
}

/**
 * Remove every site, process, table prefix and path still tracked. Runs from
 * bts_finish(), at shutdown after an error or exit(), and after a signal.
 */
function bts_cleanup(): void
{
    static $running = false;
    if ($running) {
        return;
    }
    $running = true;
    // A test's own steps come first, such as rolling back a transaction its
    // connection holds, which would keep the tables from being dropped.
    foreach (array_reverse($GLOBALS['bts_cleanup_steps']) as $step) {
        try {
            $step();
        } catch (Throwable $e) {
            fwrite(STDERR, 'A cleanup step failed: ' . bts_describe($e) . "\n");
        }
    }
    $GLOBALS['bts_cleanup_steps'] = [];
    // Processes stop before the sites: a worker or a browser still inside a
    // transaction would keep a site's tables from being dropped. Those
    // bts_start() started go the last first: a web server before its PHP
    // pool. A site's own server stops with the site.
    foreach (array_reverse($GLOBALS['bts_processes'], true) as $process) {
        bts_stop($process);
    }
    foreach (array_keys($GLOBALS['bts_servers']) as $address) {
        bts_end_processes(bts_server_processes((string)$address));
    }
    $GLOBALS['bts_servers'] = [];
    $siteServers = array_map(static fn(array $site): string => (string)($site['pid'] ?? ''), $GLOBALS['bts_sites']);
    foreach ($GLOBALS['bts_tracked']['process'] as $pid => $match) {
        if (!in_array((string)$pid, $siteServers, true)) {
            bts_stop_process((int)$pid, (string)$match);
            bts_untrack('process', (string)$pid);
        }
    }
    foreach (array_keys($GLOBALS['bts_sites']) as $id) {
        try {
            bts_site_stop((string)$id);
        } catch (Throwable $e) {
            fwrite(STDERR, 'Could not stop test site ' . $id . ': ' . $e->getMessage() . "\n");
        }
    }
    // Anything left, such as the server of a site that could not be stopped.
    foreach ($GLOBALS['bts_tracked']['process'] as $pid => $match) {
        bts_stop_process((int)$pid, (string)$match);
        bts_untrack('process', (string)$pid);
    }
    foreach (array_keys($GLOBALS['bts_tracked']['tables']) as $prefix) {
        bts_release_tables((string)$prefix);
    }
    // The last tracked first: the run's temporary folder, which holds the
    // rest, goes last.
    foreach (array_reverse(array_keys($GLOBALS['bts_tracked']['path'])) as $path) {
        if (getenv('BMS_TEST_SITE_KEEP') === '1') {
            if (file_exists((string)$path)) {
                fwrite(STDOUT, 'Kept ' . $path . "\n");
            }
        } else {
            bts_remove_tree((string)$path);
        }
        bts_untrack('path', (string)$path);
    }
    if (is_resource($GLOBALS['bts_cleanup_pipe'])) {
        fclose($GLOBALS['bts_cleanup_pipe']);
    }
    $GLOBALS['bts_cleanup_pipe'] = null;
    $running = false;
}

/**
 * Run $step when the test ends, before anything is removed: on success, on
 * a failure, on an uncaught error, and after a signal. Steps run the last
 * registered first.
 */
function bts_on_cleanup(callable $step): void
{
    $GLOBALS['bts_cleanup_steps'][] = $step;
}

/**
 * Tell the cleanup process about a resource, starting it first if needed.
 * It runs on after the test process and removes what is still tracked when
 * that process ends, however it ends. Without it a test still cleans up
 * after itself in every case but a kill it cannot catch.
 */
function bts_cleanup_send(array $message): void
{
    if ($message['op'] === 'track' && !is_resource($GLOBALS['bts_cleanup_pipe'])) {
        // proc_open() moves a file that STDERR shares with STDOUT, as in
        // "> log 2>&1", back to where STDERR last wrote, and STDOUT would then
        // write over the start of the log. Move STDERR to the end first.
        @fseek(STDERR, 0, SEEK_END);
        $process = @proc_open([PHP_BINARY, '-d', 'display_errors=stderr', __FILE__, '--cleanup', (string)getmypid()], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => STDERR], $pipes);
        if (is_resource($process)) {
            // Freeing the process handle would close the pipe: keep it.
            $GLOBALS['bts_cleanup_handle'] = $process;
            $GLOBALS['bts_cleanup_pipe'] = $pipes[0];
            // Replay what is already tracked.
            foreach ($GLOBALS['bts_tracked'] as $kind => $values) {
                foreach ($values as $value => $match) {
                    fwrite($pipes[0], json_encode(['op' => 'track', 'kind' => $kind, 'value' => (string)$value, 'match' => $match]) . "\n");
                }
            }
            return;
        }
    }
    if (is_resource($GLOBALS['bts_cleanup_pipe'])) {
        @fwrite($GLOBALS['bts_cleanup_pipe'], json_encode($message) . "\n");
    }
}

/**
 * The cleanup process. It leaves the test's process group, so a Ctrl-C or a
 * signal to the group reaches the test, which cleans up itself, and not
 * this process. When the test process is gone, it stops the processes,
 * drops the table prefixes and removes the paths still tracked.
 */
function bts_cleanup_process(int $parent): void
{
    if (function_exists('pcntl_signal')) {
        foreach ([SIGINT, SIGTERM, SIGHUP, SIGQUIT] as $signal) {
            pcntl_signal($signal, SIG_IGN);
        }
    }
    if (function_exists('posix_setsid')) {
        @posix_setsid();
    }
    $tracked = ['process' => [], 'tables' => [], 'path' => []];
    $buffer = '';
    $apply = static function (string $line) use (&$tracked): void {
        $message = json_decode($line, true);
        if (!is_array($message) || !isset($tracked[$message['kind'] ?? ''])) {
            return;
        }
        if (($message['op'] ?? '') === 'track') {
            $tracked[$message['kind']][(string)$message['value']] = (string)($message['match'] ?? '');
        } else {
            unset($tracked[$message['kind']][(string)$message['value']]);
        }
    };
    stream_set_blocking(STDIN, false);
    $open = true;
    while ($open) {
        $read = [STDIN];
        $write = $except = null;
        if (@stream_select($read, $write, $except, 1) > 0) {
            $chunk = fread(STDIN, 65536);
            if ($chunk === false || ($chunk === '' && feof(STDIN))) {
                $open = false;
            } else {
                $buffer .= $chunk;
            }
        }
        if ($parent > 0 && !bts_process_alive($parent)) {
            // Read what the test sent before it ended.
            while (($chunk = fread(STDIN, 65536)) !== false && $chunk !== '') {
                $buffer .= $chunk;
            }
            $open = false;
        }
        while (($end = strpos($buffer, "\n")) !== false) {
            $apply(substr($buffer, 0, $end));
            $buffer = substr($buffer, $end + 1);
        }
    }
    if ($tracked['process'] === [] && $tracked['tables'] === [] && $tracked['path'] === []) {
        return;
    }
    // The test closed the pipe with something left, such as tables its own
    // open transaction kept: wait until it has ended.
    while ($parent > 0 && bts_process_alive($parent)) {
        usleep(200000);
    }
    fwrite(STDERR, 'The test process ended without removing everything; removing '
        . count($tracked['process']) . ' processes, ' . count($tracked['tables']) . ' table prefixes and ' . count($tracked['path']) . " paths.\n");
    foreach ($tracked['process'] as $pid => $match) {
        bts_stop_process((int)$pid, $match);
    }
    // A statement or a child process still running when the test ended can
    // create a table after the first pass: drop them again a moment later.
    foreach ([0, 2] as $pause) {
        sleep($pause);
        foreach (array_keys($tracked['tables']) as $prefix) {
            bts_drop_tables((string)$prefix);
        }
    }
    if (getenv('BMS_TEST_SITE_KEEP') !== '1') {
        foreach (array_reverse(array_keys($tracked['path'])) as $path) {
            bts_remove_tree((string)$path);
        }
    }
}

function bts_process_alive(int $pid): bool
{
    // A process that ended but was not yet collected by its parent is not alive.
    $stat = is_file('/proc/' . $pid . '/stat') ? (string)@file_get_contents('/proc/' . $pid . '/stat') : '';
    if ($stat !== '' && preg_match('/\)\s+([A-Za-z])\s/', $stat, $state) === 1 && in_array($state[1], ['Z', 'X'], true)) {
        return false;
    }
    if (function_exists('posix_kill')) {
        return @posix_kill($pid, 0) || (function_exists('posix_get_last_error') && posix_get_last_error() === 1);
    }
    return is_dir('/proc') ? is_dir('/proc/' . $pid) : true;
}

function bts_signal(int $pid, int $number): void
{
    if (function_exists('posix_kill')) {
        @posix_kill($pid, $number);
    } else {
        @exec('kill -' . $number . ' ' . $pid . ' 2>/dev/null');
    }
}

/**
 * Stop processes that are not the test's own children: SIGTERM, then
 * SIGKILL to any still running after five seconds.
 */
function bts_end_processes(array $pids): void
{
    $running = static fn(array $pids): array => array_values(array_filter($pids, static fn(int $pid): bool => $pid > 0 && bts_process_alive($pid)));
    $pids = $running($pids);
    foreach ($pids as $pid) {
        bts_signal($pid, 15);
    }
    for ($attempt = 0; $attempt < 500 && ($pids = $running($pids)) !== []; $attempt++) {
        usleep(10000);
    }
    foreach ($pids as $pid) {
        bts_signal($pid, 9);
    }
}

/**
 * The processes of PHP's built-in server at $address (host:port): its first
 * process and its workers. Depending on the PHP version and the system, the
 * workers outlive the first process and go on serving, so a server stops
 * only when all of them do.
 */
function bts_server_processes(string $address): array
{
    $found = [];
    if (is_dir('/proc/self')) {
        foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $file) {
            $arguments = explode("\0", (string)@file_get_contents($file));
            $at = array_search('-S', $arguments, true);
            if ($at !== false && ($arguments[$at + 1] ?? '') === $address) {
                $found[] = (int)basename(dirname($file));
            }
        }
        return $found;
    }
    $lines = [];
    @exec('ps -A -o pid= -o args= 2>/dev/null', $lines);
    foreach ($lines as $line) {
        if (preg_match('/^\s*(\d+)\s.*\s-S\s+' . preg_quote($address, '/') . '(?:\s|$)/', $line, $match) === 1) {
            $found[] = (int)$match[1];
        }
    }
    return $found;
}

/**
 * Stop a process the test started: SIGTERM, then SIGKILL after a moment.
 * $match, when given, must appear in its command line, so a process id that
 * was reused is left alone. When $match is the address of PHP's built-in
 * server, as it is for the servers the harness starts, every process of
 * that server stops too: its workers can outlive the first one.
 */
function bts_stop_process(int $pid, string $match = ''): void
{
    if ($pid > 0 && bts_process_alive($pid)) {
        $command = is_file('/proc/' . $pid . '/cmdline') ? str_replace("\0", ' ', (string)@file_get_contents('/proc/' . $pid . '/cmdline')) : null;
        if ($match === '' || $command === null || str_contains($command, $match)) {
            bts_end_processes([$pid]);
        }
    }
    if ($match !== '') {
        bts_end_processes(bts_server_processes($match));
    }
}

/**
 * Drop every table of the test database whose name starts with $prefix.
 * Returns false when a table could not be dropped, such as one a test's
 * own open transaction holds: the wait for it ends after 20 seconds.
 */
function bts_drop_tables(string $prefix): bool
{
    if ($prefix === '' || (string)getenv('BMS_DB_HOST') === '') {
        return true;
    }
    try {
        $pdo = bts_pdo();
        $pdo->exec('SET SESSION lock_wait_timeout = 20');
        $tables = $pdo->query('SHOW TABLES LIKE ' . $pdo->quote(str_replace('_', '\\_', $prefix) . '%'));
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($tables ? $tables->fetchAll(PDO::FETCH_COLUMN) : [] as $table) {
            if (is_string($table) && str_starts_with($table, $prefix)) {
                $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', $table) . '`');
            }
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        return true;
    } catch (Throwable $e) {
        fwrite(STDERR, 'Could not remove the test tables: ' . $e->getMessage() . "\n");
        return false;
    }
}

/**
 * Drop a table prefix's tables now. When that fails, they are left to the
 * cleanup process, which still tracks them, and drops them once the test
 * process has ended and its connections with it.
 */
function bts_release_tables(string $prefix): void
{
    if (bts_drop_tables($prefix)) {
        bts_untrack('tables', $prefix);
    } else {
        unset($GLOBALS['bts_tracked']['tables'][$prefix]);
    }
}

/** Remove a file or a directory tree; what is already gone is skipped. */
function bts_remove_tree(string $path): void
{
    // Files, links, and the sockets and pipes a test may make.
    if (is_link($path) || (file_exists($path) && !is_dir($path))) {
        @unlink($path);
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    // A test may leave a folder read-only to check a refusal.
    @chmod($path, 0700);
    foreach (@scandir($path) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            bts_remove_tree($path . '/' . $entry);
        }
    }
    @rmdir($path);
}

// ---------------------------------------------------------------- Processes

/**
 * Run a command, such as a browser test in Node.js, with its output in
 * $log, which starts empty, for at most $timeout seconds; a command still
 * running then is stopped. It is tracked while it runs, so a test that is
 * stopped stops it too. Returns its exit code, or -1 when it was stopped.
 * $input is what the command reads on its standard input, which is empty
 * otherwise. With $errors, its standard error goes to that file, which also
 * starts empty, instead of $log.
 *
 * @return array{status:int,timed_out:bool,seconds:float}
 */
function bts_command(array $command, string $log, int $timeout = 900, ?array $environment = null, ?string $directory = null, ?string $input = null, ?string $errors = null): array
{
    $started = microtime(true);
    file_put_contents($log, '');
    if ($errors !== null) {
        file_put_contents($errors, '');
    }
    // Standard input is read from a file, so input of any length cannot
    // block on a full pipe.
    $inputFile = null;
    if ($input !== null) {
        $inputFile = (string)tempnam(sys_get_temp_dir(), 'bms-input-');
        file_put_contents($inputFile, $input);
    }
    $process = proc_open($command, [0 => $inputFile !== null ? ['file', $inputFile, 'r'] : ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $errors ?? $log, 'a']], $pipes, $directory, $environment);
    if ($inputFile !== null) {
        @unlink($inputFile);
    }
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start ' . basename((string)($command[1] ?? $command[0])) . '.');
    }
    if (isset($pipes[0])) {
        fclose($pipes[0]);
    }
    $pid = (int)proc_get_status($process)['pid'];
    bts_track('process', (string)$pid);
    $status = -1;
    $timedOut = false;
    while (true) {
        $state = proc_get_status($process);
        if (!$state['running']) {
            $status = (int)$state['exitcode'];
            break;
        }
        if (microtime(true) - $started > $timeout) {
            $timedOut = true;
            proc_terminate($process, 15);
            for ($attempt = 0; $attempt < 50 && proc_get_status($process)['running']; $attempt++) {
                usleep(100000);
            }
            if (proc_get_status($process)['running']) {
                proc_terminate($process, 9);
            }
            file_put_contents($log, "\nStopped after {$timeout} seconds.\n", FILE_APPEND);
            break;
        }
        usleep(50000);
    }
    proc_close($process);
    bts_untrack('process', (string)$pid);
    return ['status' => $timedOut ? -1 : $status, 'timed_out' => $timedOut, 'seconds' => microtime(true) - $started];
}

/**
 * Run a short command, such as one of the site's CLI tools or a child
 * check, through bts_command(), and return its exit code with what it wrote
 * on standard output and on standard error. $input is what it reads on
 * standard input.
 *
 * @return array{status:int,timed_out:bool,seconds:float,stdout:string,stderr:string}
 */
function bts_capture(array $command, ?string $input = null, int $timeout = 300, ?array $environment = null, ?string $directory = null): array
{
    $stdout = (string)tempnam(sys_get_temp_dir(), 'bms-stdout-');
    $stderr = (string)tempnam(sys_get_temp_dir(), 'bms-stderr-');
    try {
        $run = bts_command($command, $stdout, $timeout, $environment, $directory, $input, $stderr);
        return $run + ['stdout' => (string)file_get_contents($stdout), 'stderr' => (string)file_get_contents($stderr)];
    } finally {
        @unlink($stdout);
        @unlink($stderr);
    }
}

/**
 * Start a long-running process, such as a web server or a worker that runs
 * beside the test, with its output in $log, or its standard error in
 * $errors when that is given. It is tracked, so it is stopped when the test
 * ends however it ends; $match is text its command line holds, such as its
 * address. Returns the process handle for bts_wait() and bts_stop().
 *
 * @return resource
 */
function bts_start(array $command, string $log, ?string $directory = null, ?array $environment = null, string $match = '', ?string $errors = null)
{
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $errors ?? $log, 'a']], $pipes, $directory, $environment);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start ' . basename((string)$command[0]) . '.');
    }
    fclose($pipes[0]);
    $pid = (int)proc_get_status($process)['pid'];
    $GLOBALS['bts_processes'][$pid] = $process;
    bts_track('process', (string)$pid, $match);
    return $process;
}

/** Stop a process bts_start() started: SIGTERM, then SIGKILL after five seconds. */
function bts_stop($process): void
{
    if (!is_resource($process)) {
        return;
    }
    $pid = (int)proc_get_status($process)['pid'];
    if (proc_get_status($process)['running']) {
        proc_terminate($process, 15);
        for ($attempt = 0; $attempt < 50 && proc_get_status($process)['running']; $attempt++) {
            usleep(100000);
        }
        if (proc_get_status($process)['running']) {
            proc_terminate($process, 9);
        }
    }
    proc_close($process);
    unset($GLOBALS['bts_processes'][$pid]);
    bts_untrack('process', (string)$pid);
}

/**
 * Wait, at most $timeout seconds, for a process bts_start() started to end,
 * and return its exit code. One still running then is stopped, and null is
 * returned.
 */
function bts_wait($process, float $timeout): ?int
{
    $until = microtime(true) + $timeout;
    $status = null;
    while (is_resource($process)) {
        $state = proc_get_status($process);
        if (!$state['running']) {
            $status = (int)$state['exitcode'];
            break;
        }
        if (microtime(true) > $until) {
            break;
        }
        usleep(10000);
    }
    bts_stop($process);
    return $status;
}

/** Whether something accepts connections at $address (host:port) within $seconds. */
function bts_wait_for_address(string $address, float $seconds = 30.0): bool
{
    $until = microtime(true) + $seconds;
    do {
        $socket = @stream_socket_client('tcp://' . $address, $error, $message, 0.1);
        if ($socket !== false) {
            fclose($socket);
            return true;
        }
        usleep(100000);
    } while (microtime(true) < $until);
    return false;
}

/**
 * Wait until PHP's built-in server $process answers at $address, up to 30
 * seconds, or until it ends, as it does when its port is taken. It says in
 * its log that it has started, after the $written bytes the log held before:
 * a connection alone can be to another program that took the port.
 *
 * @param resource $process
 */
function bts_server_answers($process, string $address, string $log, int $written): bool
{
    $until = microtime(true) + 30.0;
    while (proc_get_status($process)['running'] && microtime(true) < $until) {
        $said = (string)@file_get_contents($log, false, null, $written);
        if (preg_match('/Development Server \\(.*\\) started/', $said) === 1 && bts_wait_for_address($address, 0.2)) {
            return true;
        }
        usleep(20000);
    }
    return false;
}

/**
 * Start PHP's built-in server for files a test serves itself rather than an
 * install: $arguments follow the address, such as ['-t', $folder] or a
 * router script; $ini are extra -d settings. The server is stopped when the
 * test ends, or earlier with bts_serve_stop(). Returns its address.
 */
function bts_serve(array $arguments, string $log, array $ini = [], ?string $directory = null): string
{
    $options = [];
    foreach ($ini as $setting) {
        array_push($options, '-d', (string)$setting);
    }
    // Once more on another port when the first is taken or doesn't answer.
    for ($try = 1; ; $try++) {
        $address = bts_free_address();
        clearstatcache(true, $log);
        $written = is_file($log) ? (int)filesize($log) : 0;
        $process = bts_start([PHP_BINARY, ...$options, '-S', $address, ...$arguments], $log, $directory, null, $address);
        $GLOBALS['bts_servers'][$address] = $process;
        if (bts_server_answers($process, $address, $log, $written)) {
            return $address;
        }
        if (proc_get_status($process)['running']) {
            bts_serve_stop($address);
        } else {
            unset($GLOBALS['bts_servers'][$address]);
            bts_stop($process);
        }
        $failure = new BtsServerNotStarted('A loopback server did not start at ' . $address . '.', $log);
        if ($try >= 2) {
            throw $failure;
        }
        fwrite(STDOUT, $failure->getMessage() . "\nTrying once more on another port.\n");
    }
}

/** Stop a server bts_serve() started, with its workers if it has any. */
function bts_serve_stop(string $address): void
{
    $process = $GLOBALS['bts_servers'][$address] ?? null;
    unset($GLOBALS['bts_servers'][$address]);
    bts_stop($process);
    bts_end_processes(bts_server_processes($address));
}

/** Whether Node.js can load $module, such as playwright-core (set NODE_PATH). */
function bts_node_module(string $module): bool
{
    $process = proc_open(['node', '-e', 'require.resolve(' . json_encode($module) . ')'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        return false;
    }
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return proc_close($process) === 0;
}

// ---------------------------------------------------------------- Sites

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
    if (!is_dir($target)) {
        mkdir($target, 0700, true);
    }
    $skip = ['.git', '_bonumark_stream/config.php', '_bonumark_stream/installed.lock', '_bonumark_stream/setup-key.php', '_bonumark_stream/data', '_bonumark_stream/tmp',
        '_bonumark_stream/backups', '_bonumark_stream/imports', '_bonumark_stream/import-staging', '_bonumark_stream/content', 'media', 'index.html', 'stream',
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

/**
 * A loopback address with a port nothing listens on, and one this run has
 * not handed out before: a test that sets up several servers asks for each
 * one's port before any of them listens, and the system can give a port it
 * gave a moment ago.
 */
function bts_free_address(): string
{
    static $given = [];
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $listener = stream_socket_server('tcp://127.0.0.1:0', $error, $message);
        if ($listener === false) {
            throw new RuntimeException('Cannot reserve a loopback port: ' . $message);
        }
        $address = (string)stream_socket_get_name($listener, false);
        fclose($listener);
        if (!isset($given[$address])) {
            $given[$address] = true;
            return $address;
        }
    }
    throw new RuntimeException('Cannot reserve a loopback port this run has not handed out before.');
}

/**
 * Start a disposable install and return its id.
 *
 * Options: source (application tree), timezone (site timezone), config
 * (extra configuration values), accounts (more accounts, username => role,
 * each with the owner's password), install (false to leave the database
 * empty for installer tests), php_ini (extra -d settings for the server),
 * environment (extra environment variables for the server), request_hook (a
 * PHP file the router includes at the start of every request). Up to PHP
 * 8.3, PHP's built-in server applies auto_prepend_file only to the files a
 * router passes through, and the router's own shutdown functions run before
 * such a file, so a hook that inspects a page uses request_hook for clean
 * routes and php_ini auto_prepend_file for files such as admin/*.php. PHP
 * 8.4 and later apply auto_prepend_file to the router as well; the server
 * gets a php_ini auto_prepend_file in a wrapper that runs it only after the
 * router has passed a file through, once, as PHP 8.3 does. id (s and 8
 * hex digits) and address (127.0.0.1:port) fix the table prefix, folder and
 * port, so two trees can be served at the same address one after the other.
 * With both, the folder is in the system's temporary folder, not the run's,
 * so it is the same in every run.
 * serve (false) installs the site without starting its server. first_address
 * is tried first in place of a free one: the site then moves to another when
 * its server doesn't start there.
 */
function bts_site_start(array $options = []): string
{
    bts_require_database();
    $id = (string)($options['id'] ?? ('s' . bin2hex(random_bytes(4))));
    if (preg_match('/^s[0-9a-f]{8}$/D', $id) !== 1 || isset($GLOBALS['bts_sites'][$id])) {
        throw new InvalidArgumentException('A site id is s and 8 hex digits, not already in use.');
    }
    $source = rtrim((string)($options['source'] ?? dirname(__DIR__, 2)), '/');
    // The folder the site is installed in, such as /blog or /my blog; '' for the root.
    $path = (string)($options['path'] ?? '');
    if ($path !== '' && preg_match('#^/[a-z0-9-]+(?: [a-z0-9-]+)*$#D', $path) !== 1) {
        throw new InvalidArgumentException('A site folder is one name after a slash, such as /blog or /my blog.');
    }
    // A site at a fixed place, with the id and the address a tour gives it,
    // gets a fixed folder too: in the system's temporary folder, not the
    // run's, so the paths its screens show read the same in every run (a
    // screenshot comparison can use a baseline tour from an earlier run). It
    // is tracked and removed like any other.
    $fixedPlace = isset($options['id'], $options['address']);
    $docroot = ($fixedPlace ? $GLOBALS['bts_system_temp'] : sys_get_temp_dir()) . '/bms-test-site-' . $id;
    $root = $docroot . $path;
    $prefix = 'bms_t' . substr($id, 1) . '_';
    bts_track('path', $docroot);
    bts_track('tables', $prefix);
    mkdir($root, 0700, true);
    bts_copy_tree($source, $root);
    foreach (['sessions', 'media', '_bonumark_stream/tmp', '_bonumark_stream/data', '_bonumark_stream/backups', '_bonumark_stream/content/published'] as $directory) {
        if (!is_dir($root . '/' . $directory)) {
            mkdir($root . '/' . $directory, 0700, true);
        }
    }
    $address = (string)($options['address'] ?? $options['first_address'] ?? bts_free_address());
    // Requests send the folder as a browser does, a space as %20. The
    // configuration holds the folder and the site's address as the installer
    // stores them, from the server's decoded script path, with the space.
    $base = 'http://' . $address . str_replace(' ', '%20', $path);
    $site = ['id' => $id, 'source' => $source, 'root' => $root, 'docroot' => $docroot, 'path' => $path, 'prefix' => $prefix, 'address' => $address, 'origin' => 'http://' . $address, 'base' => $base, 'process' => null];
    $GLOBALS['bts_sites'][$id] = $site;

    if (($options['install'] ?? true) !== false) {
        $config = array_merge([
            'site_name' => 'Disposable Test Site', 'site_tagline' => 'Disposable', 'site_admin_email' => 'owner@example.test',
            'timezone' => (string)($options['timezone'] ?? 'UTC'), 'base_url' => 'http://' . $address . $path, 'base_path' => $path, 'security_salt' => bin2hex(random_bytes(24)),
            'scheduled_tasks_public_traffic_enabled' => '0', 'scheduled_tasks_heartbeat_enabled' => '0',
            'activitypub_enabled' => '0', 'pwa_enabled' => '0', 'mail_transport' => 'disabled', 'remote_media_import_enabled' => '0',
        ], (array)($options['config'] ?? []));
        $config['database'] = ['host' => (string)getenv('BMS_DB_HOST'), 'name' => (string)getenv('BMS_DB_NAME'),
            'user' => (string)getenv('BMS_DB_USER'), 'password' => (string)getenv('BMS_DB_PASS'), 'charset' => 'utf8mb4', 'prefix' => $prefix];
        file_put_contents($root . '/_bonumark_stream/config.php', "<?php\nreturn " . var_export($config, true) . ";\n");
        touch($root . '/_bonumark_stream/installed.lock');
        $accounts = ['owner' => 'admin'];
        foreach ((array)($options['accounts'] ?? []) as $username => $role) {
            $accounts[(string)$username] = (string)$role;
        }
        bts_run($id, <<<'PHP'
            bms_database_require_supported($pdo);
            bms_install_schema($pdo, $prefix);
            $insert = $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
            // The installer stores neither of these: migrations 0029 and 0044
            // remove them.
            foreach (bms_config() as $key => $value) {
                if (is_string($value) && $key !== 'mail_sendmail_path' && $key !== 'version') {
                    $insert->execute([$key, $value]);
                }
            }
            $user = $pdo->prepare('INSERT INTO `' . $prefix . "users` (username, display_name, email, email_verified_at, password_hash, role, status, created_at, updated_at) VALUES (?, ?, ?, UTC_TIMESTAMP(), ?, ?, 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP())");
            $ids = [];
            foreach ($arguments['accounts'] as $username => $role) {
                $user->execute([$username, ucfirst($username), $username . '@example.test', password_hash((string)$arguments['password'], PASSWORD_DEFAULT), $role]);
                $ids[$username] = (int)$pdo->lastInsertId();
            }
            bts_out(['owner_id' => $ids['owner'], 'ids' => $ids]);
            PHP, ['password' => BTS_OWNER_PASSWORD, 'accounts' => $accounts]);
    }

    $ini = ['session.save_path=' . $root . '/sessions', 'upload_max_filesize=64M', 'post_max_size=64M'];
    foreach ((array)($options['php_ini'] ?? []) as $setting) {
        $setting = (string)$setting;
        if (str_starts_with($setting, 'auto_prepend_file=')) {
            // The hook runs for the file the router passes through, not for the router.
            $wrapper = $docroot . '-prepend.php';
            bts_track('path', $wrapper);
            file_put_contents($wrapper, "<?php\n// Disposable test prepend: the hook, for the file the router passed through.\n"
                . "if (defined('BTS_ROUTER_PASSED')) {\n    require " . var_export(substr($setting, strlen('auto_prepend_file=')), true) . ";\n}\n");
            $GLOBALS['bts_sites'][$id]['prepend'] = $wrapper;
            $setting = 'auto_prepend_file=' . $wrapper;
        }
        $ini[] = $setting;
    }
    $command = [PHP_BINARY];
    foreach ($ini as $setting) {
        $command[] = '-d';
        $command[] = $setting;
    }
    $router = $docroot . '-router.php';
    bts_track('path', $router);
    file_put_contents($router, bts_router_source($root, (string)($options['request_hook'] ?? ''), $path));
    $GLOBALS['bts_sites'][$id]['router'] = $router;
    array_push($command, '-S', $address, '-t', $docroot, $router);
    $GLOBALS['bts_sites'][$id]['command'] = $command;
    $GLOBALS['bts_sites'][$id]['environment'] = (array)($options['environment'] ?? []);
    if (($options['serve'] ?? true) !== false) {
        try {
            bts_server_launch($id);
        } catch (BtsServerNotStarted $e) {
            // Another program can take the port between the moment it was
            // free and this one. A test that names no address of its own
            // gets another, once.
            if (isset($options['address'])) {
                throw $e;
            }
            fwrite(STDOUT, $e->getMessage() . "\nTrying once more on another port.\n");
            bts_site_move($id, bts_free_address());
            bts_server_launch($id);
        }
    }
    return $id;
}

/** Give a site whose server isn't running another loopback address: in its configuration, its settings and its server's command. */
function bts_site_move(string $id, string $address): void
{
    $site = bts_site($id);
    $from = 'http://' . $site['address'] . $site['path'];
    $to = 'http://' . $address . $site['path'];
    $config = $site['root'] . '/_bonumark_stream/config.php';
    if (is_file($config)) {
        file_put_contents($config, str_replace(var_export($from, true), var_export($to, true), (string)file_get_contents($config)));
        bts_pdo()->prepare('UPDATE `' . $site['prefix'] . "settings` SET setting_value = ? WHERE setting_key = 'base_url' AND setting_value = ?")->execute([$to, $from]);
    }
    $command = $site['command'];
    $command[(int)array_search('-S', $command, true) + 1] = $address;
    $GLOBALS['bts_sites'][$id] = array_replace($site, ['address' => $address, 'origin' => 'http://' . $address, 'base' => 'http://' . $address . str_replace(' ', '%20', $site['path']), 'command' => $command]);
}

/** Thrown when a loopback server doesn't answer. Its message ends with the end of the server's log. */
final class BtsServerNotStarted extends RuntimeException
{
    public function __construct(string $what, string $log)
    {
        $written = trim(is_file($log) ? substr((string)file_get_contents($log), -4000) : '');
        parent::__construct($what . ($written !== '' ? " Its log ends with:\n" . $written : ' Its log is empty.'));
    }
}

/**
 * Start the site's loopback server with its command, and wait until it
 * answers: up to 30 seconds, or until its process ends, as it does when
 * its port is taken.
 */
function bts_server_launch(string $id): void
{
    $site = bts_site($id);
    $environment = array_merge(getenv(), ['PHP_CLI_SERVER_WORKERS' => '4'], $site['environment'] ?? []);
    $log = $site['root'] . '/http.log';
    clearstatcache(true, $log);
    $written = is_file($log) ? (int)filesize($log) : 0;
    $process = proc_open($site['command'], [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $site['root'], $environment);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start the loopback PHP server.');
    }
    fclose($pipes[0]);
    $GLOBALS['bts_sites'][$id]['process'] = $process;
    $GLOBALS['bts_sites'][$id]['pid'] = (int)proc_get_status($process)['pid'];
    bts_track('process', (string)$GLOBALS['bts_sites'][$id]['pid'], $site['address']);
    if (bts_server_answers($process, $site['address'], $log, $written)) {
        return;
    }
    if (proc_get_status($process)['running']) {
        bts_server_stop($id);
    } else {
        // Its port may be another program's: only this process is ended.
        proc_close($process);
        bts_untrack('process', (string)$GLOBALS['bts_sites'][$id]['pid']);
        $GLOBALS['bts_sites'][$id]['process'] = null;
        unset($GLOBALS['bts_sites'][$id]['pid']);
    }
    throw new BtsServerNotStarted('The loopback PHP server did not start at ' . $site['address'] . '.', $log);
}

/** Whether the site's loopback server accepts a connection. */
function bts_site_answers(string $id): bool
{
    $socket = @stream_socket_client('tcp://' . bts_site($id)['address'], $error, $message, 1.0);
    if ($socket === false) {
        return false;
    }
    fclose($socket);
    return true;
}

/** Stop the site's loopback server, its workers too, and wait until nothing answers. */
function bts_server_stop(string $id): void
{
    $site = bts_site($id);
    if (is_resource($site['process'])) {
        proc_terminate($site['process']);
        proc_close($site['process']);
    }
    $GLOBALS['bts_sites'][$id]['process'] = null;
    if (isset($site['pid'])) {
        bts_untrack('process', (string)$site['pid']);
    }
    // On PHP 8.3 on Linux the workers end with the first process; on PHP 8.1
    // they go on serving, also after a test stopped the first process.
    bts_end_processes(bts_server_processes($site['address']));
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $socket = @stream_socket_client('tcp://' . $site['address'], $error, $message, 0.1);
        if ($socket === false) {
            break;
        }
        fclose($socket);
        usleep(50000);
    }
}

/**
 * Stop the site's loopback server and start it again with all its workers,
 * as a host restarts PHP. A test that stops the process of a request
 * restarts the server afterwards: PHP's built-in server also answers
 * requests from its first process, and its workers either end with that
 * process or go on without it, depending on the PHP version.
 */
function bts_site_restart(string $id): void
{
    bts_server_stop($id);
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
            define('BTS_ROUTER_PASSED', true);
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
        // A missing static file: the shipped Apache rules and Nginx example
        // answer 404, where the built-in server of PHP 8.4 and later answers
        // with index.php. Static files are the ones the Nginx example serves
        // with try_files $uri =404: a file under media/ or assets/themes/,
        // and one whose name ends in one of its static extensions. Any other
        // missing path is left to PHP, as before.
        if (preg_match('#^(?:media|assets/themes)/.*\.[^/]+$|\.(?:css|js|mjs|jpe?g|png|gif|webp|svg|ico|avif|woff2?|pdf|txt|docx?)$#i', $relative) === 1) {
            http_response_code(404);
            echo 'Not Found';
            return true;
        }
        define('BTS_ROUTER_PASSED', true);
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
    bts_server_stop($id);
    unset($GLOBALS['bts_sites'][$id]);
    bts_release_tables($site['prefix']);
    foreach (['router', 'prepend'] as $file) {
        if (isset($site[$file])) {
            @unlink($site[$file]);
            bts_untrack('path', $site[$file]);
        }
    }
    if (getenv('BMS_TEST_SITE_KEEP') === '1') {
        fwrite(STDOUT, 'Kept ' . $site['root'] . "\n");
    } else {
        bts_remove_tree($site['docroot'] ?? $site['root']);
    }
    bts_untrack('path', $site['docroot'] ?? $site['root']);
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
 * Code for bts_run(), to put before its own: bts_folder_made_meanwhile($times)
 * has another request make a folder at the very moment the code after it makes
 * one, $times times in a row. Each time PHP's mkdir() finds the first folder
 * on the way that wasn't there made by the other request, and gives up, as it
 * does then, with the folders below it not made.
 */
function bts_folder_made_meanwhile_code(): string
{
    return <<<'PHP'
        final class BtsFolderMadeMeanwhile
        {
            /** @var resource|null */
            public $context;
            public static int $times = 0;

            public static function watch(): void
            {
                stream_wrapper_unregister('file');
                stream_wrapper_register('file', self::class);
            }

            public function mkdir(string $path, int $mode, int $options): bool
            {
                stream_wrapper_restore('file');
                for ($next = $path; !is_dir(dirname($next)); $next = dirname($next)) {
                }
                mkdir($next);
                if (--self::$times > 0) {
                    self::watch();
                }
                return false;
            }

            public function url_stat(string $path, int $flags): array|false
            {
                stream_wrapper_restore('file');
                clearstatcache(true, $path);
                $stat = @stat($path);
                self::watch();
                return $stat;
            }
        }
        function bts_folder_made_meanwhile(int $times): void
        {
            BtsFolderMadeMeanwhile::$times = $times;
            BtsFolderMadeMeanwhile::watch();
        }

        PHP;
}

/** One row of a site's table, the first in $order, or [] when none matches. */
function bts_row(string $id, string $table, string $where, array $parameters = [], string $order = 'id ASC'): array
{
    $statement = bts_pdo()->prepare('SELECT * FROM `' . bts_site($id)['prefix'] . $table . '` WHERE ' . $where . ' ORDER BY ' . $order . ' LIMIT 1');
    $statement->execute($parameters);
    $row = $statement->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : [];
}

// ---------------------------------------------------------------- HTTP

/**
 * One HTTP request to a site; see bts_http() for the options.
 *
 * @return array{status:int,headers:list<string>,body:string,location:string}
 */
function bts_request(string $id, string $path, array &$cookies, ?array $form = null, array $options = []): array
{
    return bts_http(bts_site($id)['base'] . $path, $cookies, $form, $options);
}

/**
 * One HTTP request, without following a redirect. $cookies is the cookie
 * jar: it is sent, and the response's cookies are kept in it, or removed
 * when the response deletes them. $form posts urlencoded fields. Options:
 * method, headers (extra request lines), user_agent, timeout (seconds),
 * files (name => [filename, content type, bytes]) to post multipart, body
 * (a raw body; send its Content-Type in headers), bind (the local
 * address to send from, such as 127.0.0.2), protocol_version (1.1 to
 * send HTTP/1.1; 1.0 by default) and sink (a file to write the body to, for
 * a large download; the body returned is then empty).
 *
 * @return array{status:int,headers:list<string>,body:string,location:string,bytes:int}
 */
function bts_http(string $url, array &$cookies, ?array $form = null, array $options = []): array
{
    $headers = ['User-Agent: ' . (string)($options['user_agent'] ?? 'Bonumark Disposable Site Regression'), 'Connection: close'];
    foreach ((array)($options['headers'] ?? []) as $header) {
        $headers[] = (string)$header;
    }
    if ($cookies !== []) {
        $headers[] = 'Cookie: ' . implode('; ', array_map(static fn(string $key, string $value): string => $key . '=' . $value, array_keys($cookies), $cookies));
    }
    $http = ['method' => (string)($options['method'] ?? ($form === null && empty($options['files']) && !isset($options['body']) ? 'GET' : 'POST')), 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => (float)($options['timeout'] ?? 60)];
    if (isset($options['protocol_version'])) {
        $http['protocol_version'] = (float)$options['protocol_version'];
    }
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
    $context = ['http' => $http];
    if (isset($options['bind'])) {
        $context['socket'] = ['bindto' => (string)$options['bind'] . ':0'];
    }
    // Headers come from the stream; PHP 8.5 deprecates the variable file_get_contents() fills.
    $stream = @fopen($url, 'r', false, stream_context_create($context));
    if ($stream === false) {
        $query = (string)parse_url($url, PHP_URL_QUERY);
        throw new RuntimeException('HTTP request failed: ' . (string)parse_url($url, PHP_URL_PATH) . ($query !== '' ? '?' . $query : '') . (isset($options['bind']) ? ' from ' . $options['bind'] : ''));
    }
    if (isset($options['sink'])) {
        $output = fopen((string)$options['sink'], 'wb');
        $bytes = $output === false ? false : stream_copy_to_stream($stream, $output);
        if ($output !== false) {
            fclose($output);
        }
        if ($bytes === false) {
            fclose($stream);
            throw new RuntimeException('Could not write the response to ' . $options['sink'] . '.');
        }
        $body = '';
    } else {
        $body = (string)stream_get_contents($stream);
        $bytes = strlen($body);
    }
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
    return ['status' => (int)($status[1] ?? 0), 'headers' => $lines, 'body' => $body, 'location' => $location, 'bytes' => (int)$bytes];
}

/**
 * Send a form to a site without waiting for its answer, as a second browser
 * does while the first one's is under way: multipart when $files (name =>
 * [filename, content type, bytes]) is given. bts_answer() reads the answer.
 *
 * @return resource
 */
function bts_send(string $id, string $path, array $cookies, array $form, ?array $files = null)
{
    $address = bts_site($id)['address'];
    $socket = stream_socket_client('tcp://' . $address, $number, $error, 10);
    if ($socket === false) {
        throw new RuntimeException('Could not connect to the test site: ' . $error);
    }
    $type = 'application/x-www-form-urlencoded';
    $body = $files === null ? http_build_query($form) : '';
    if ($files !== null) {
        $boundary = 'bts-' . bin2hex(random_bytes(12));
        $type = 'multipart/form-data; boundary=' . $boundary;
        foreach ($form as $key => $value) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$key}\"\r\n\r\n{$value}\r\n";
        }
        foreach ($files as $key => [$filename, $fileType, $bytes]) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$key}\"; filename=\"{$filename}\"\r\nContent-Type: {$fileType}\r\n\r\n{$bytes}\r\n";
        }
        $body .= "--{$boundary}--\r\n";
    }
    $cookie = implode('; ', array_map(static fn(string $key, string $value): string => $key . '=' . $value, array_keys($cookies), $cookies));
    fwrite($socket, implode("\r\n", ['POST ' . bts_site($id)['path'] . $path . ' HTTP/1.0', 'Host: ' . $address, 'User-Agent: Bonumark Disposable Site Regression', 'Connection: close', 'Cookie: ' . $cookie, 'Content-Type: ' . $type, 'Content-Length: ' . strlen($body)]) . "\r\n\r\n" . $body);
    return $socket;
}

/** The answer to a form bts_send() sent. @return array{status:int,location:string,body:string} */
function bts_answer($socket): array
{
    stream_set_timeout($socket, 90);
    [$head, $body] = array_pad(explode("\r\n\r\n", (string)stream_get_contents($socket), 2), 2, '');
    fclose($socket);
    preg_match('/^HTTP\/\S+\s+(\d{3})/', $head, $status);
    preg_match('/^Location:\s*(.*)$/mi', $head, $location);
    return ['status' => (int)($status[1] ?? 0), 'location' => trim($location[1] ?? ''), 'body' => $body];
}

/**
 * Wait until $waiting connections of the site wait to write a row of its
 * tables $names, or to hold one; false when that takes 20 seconds, or once
 * $enough, when given, returns true.
 *
 * @param list<string> $names
 */
function bts_wait_for_rows(string $id, int $waiting, array $names, ?callable $enough = null): bool
{
    $tables = implode('|', array_map(static fn(string $name): string => preg_quote(bts_site($id)['prefix'] . $name, '/'), $names));
    $own = (int)bts_pdo()->query('SELECT CONNECTION_ID()')->fetchColumn();
    $seen = [];
    $until = microtime(true) + 20;
    do {
        $now = [];
        foreach (bts_pdo()->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC) as $process) {
            $info = (string)($process['Info'] ?? '');
            if ((int)$process['Id'] !== $own && preg_match('/\b(?:' . $tables . ')\b/', $info) === 1 && preg_match('/^\s*(?:UPDATE|DELETE|INSERT)\b|FOR UPDATE\s*$/i', $info) === 1) {
                // The same statement, seen three times in a row, is waiting.
                $key = $process['Id'] . ' ' . $info;
                $now[$key] = ($seen[$key] ?? 0) + 1;
            }
        }
        $seen = $now;
        if (count(array_filter($seen, static fn(int $times): bool => $times >= 3)) >= $waiting) {
            return true;
        }
        if ($enough !== null && $enough()) {
            return false;
        }
        usleep(30000);
    } while (microtime(true) < $until);
    return false;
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

/** Every Set-Cookie line of a response, as sent. */
function bts_set_cookies(array $response): array
{
    return array_values(array_filter($response['headers'], static fn(string $line): bool => stripos($line, 'Set-Cookie:') === 0));
}

/** What a response's Set-Cookie line for $name sets, "value; attributes", or '' when it sets none. */
function bts_set_cookie(array $response, string $name): string
{
    foreach ($response['headers'] as $line) {
        if (preg_match('/^Set-Cookie:\s*' . preg_quote($name, '/') . '=(.*)$/i', $line, $match) === 1) {
            return trim($match[1]);
        }
    }
    return '';
}

/** The first form's token, or with $action, the token of the form whose hidden action is $action. */
function bts_token(string $html, string $action = '', string $field = 'csrf_token'): string
{
    $name = preg_quote($field, '/');
    $pattern = $action === '' ? '/name="' . $name . '"\s+value="([^"]+)"/' : '/name="' . $name . '"\s+value="([^"]+)">\s*<input type="hidden" name="action" value="' . preg_quote($action, '/') . '"/';
    if (!preg_match($pattern, $html, $match)) {
        throw new RuntimeException($field === 'csrf_token' ? 'Missing CSRF token in rendered form.' : 'Missing ' . $field . ' in rendered form.');
    }
    return html_entity_decode($match[1], ENT_QUOTES, 'UTF-8');
}

/**
 * Submit a sign-in form as a browser does: the Admin form, or with path
 * /account.php the account page's. Options: path, remember (true to tick
 * Remember me), request (bts_http() options for both requests). Returns
 * the cookie jar, the sign-in response, and the token the form carried.
 *
 * @return array{cookies:array,response:array,token:string}
 */
function bts_sign_in(string $id, string $username = 'owner', string $password = BTS_OWNER_PASSWORD, array $options = []): array
{
    $path = (string)($options['path'] ?? '/admin/login.php');
    $request = (array)($options['request'] ?? []);
    $cookies = [];
    $page = bts_request($id, $path, $cookies, null, $request);
    $form = ['csrf_token' => bts_token($page['body'])];
    if (str_starts_with($path, '/account.php')) {
        $form['action'] = 'login';
    }
    $form['username'] = $username;
    $form['password'] = $password;
    if (!empty($options['remember'])) {
        $form['remember_me'] = '1';
    }
    $response = bts_request($id, $path, $cookies, $form, $request);
    return ['cookies' => $cookies, 'response' => $response, 'token' => $form['csrf_token']];
}

/** Sign in through the Admin login form, or another sign-in form, and return the session cookies. */
function bts_login(string $id, string $username = 'owner', string $password = BTS_OWNER_PASSWORD, array $options = []): array
{
    $signIn = bts_sign_in($id, $username, $password, $options);
    if ($signIn['response']['status'] !== 302) {
        throw new RuntimeException('Could not sign in as ' . $username . ' (HTTP ' . $signIn['response']['status'] . ').');
    }
    if (!empty($options['remember']) && (string)($signIn['cookies']['bms_remember'] ?? '') === '') {
        throw new RuntimeException('Signing in did not remember ' . $username . '.');
    }
    return $signIn['cookies'];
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

// ---------------------------------------------------------------- Markup

/** The attributes of one tag's markup, such as ' class="a" href="/x"', decoded. */
function bts_attributes(string $markup): array
{
    preg_match_all('/([a-zA-Z-]+)="([^"]*)"/', $markup, $matches, PREG_SET_ORDER);
    $attributes = [];
    foreach ($matches as $match) {
        $attributes[$match[1]] = html_entity_decode($match[2], ENT_QUOTES, 'UTF-8');
    }
    return $attributes;
}

/** Every link of $html, or only those with $class: its attributes, and its text as label. */
function bts_links(string $html, string $class = ''): array
{
    preg_match_all('/<a\b([^>]*)>(.*?)<\/a>/s', $html, $matches, PREG_SET_ORDER);
    $links = [];
    foreach ($matches as $match) {
        $attributes = bts_attributes($match[1]);
        if ($class !== '' && !in_array($class, explode(' ', $attributes['class'] ?? ''), true)) {
            continue;
        }
        $attributes['label'] = trim(html_entity_decode(strip_tags($match[2]), ENT_QUOTES, 'UTF-8'));
        $links[] = $attributes;
    }
    return $links;
}

/** The content of the navigation landmark with $class, never similarly named page content. */
function bts_landmark(string $html, string $class): string
{
    preg_match_all('/<nav\b([^>]*)>(.*?)<\/nav>/s', $html, $matches, PREG_SET_ORDER);
    foreach ($matches as $match) {
        if (in_array($class, explode(' ', bts_attributes($match[1])['class'] ?? ''), true)) {
            return $match[2];
        }
    }
    throw new RuntimeException('Missing navigation landmark: ' . $class);
}

// ---------------------------------------------------------------- Fixtures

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
    $hook = bts_temp_file('edit-before-write', '.php');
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
            // One connection for the whole request, the change in it too.
            if (function_exists('bms_db_wait_for_long_work')) {
                bms_db_wait_for_long_work();
            }
            bms_db()->setAttribute(PDO::ATTR_STATEMENT_CLASS, [BtsEditBeforeWrite::class, []]);
        }
        PHP;
    file_put_contents($hook, str_replace('BTS_MARKER', var_export($marker, true), $code));
    return $hook;
}
