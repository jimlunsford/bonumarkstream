<?php
/**
 * Password hash tool regression test (Work 55B).
 *
 * _bonumark_stream/tools/make-password-hash.php does not take the password
 * as a command-line argument. It reads it from standard input, or, on a
 * terminal, asks for it twice without showing what is typed. Only the hash
 * goes to standard output, and the password never appears in the output.
 *
 * The terminal check runs the tool in a pseudo-terminal through the
 * util-linux script command, typing each line only after its prompt; it is
 * reported as skipped where script is not installed, and fails if
 * BMS_HASH_TOOL_TEST_REQUIRE_TTY=1.
 *
 * BMS_HASH_TOOL_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit. Needs no database.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
$source = (string)getenv('BMS_HASH_TOOL_TEST_SOURCE') ?: dirname(__DIR__);
$tool = $source . '/_bonumark_stream/tools/make-password-hash.php';
$checks = 0;
$failures = [];

function ht_check(bool $condition, string $label): bool
{
    global $checks, $failures;
    $checks++;
    fwrite(STDOUT, ($condition ? 'PASS ' : 'FAIL ') . $label . "\n");
    if (!$condition) {
        $failures[] = $label;
    }
    return $condition;
}

/** Run the tool with arguments and standard input; returns [exit code, stdout, stderr]. */
function ht_run(array $arguments, string $input): array
{
    global $tool;
    $run = bts_capture(array_merge([PHP_BINARY, $tool], $arguments), $input, 60);
    return [$run['status'], $run['stdout'], $run['stderr']];
}

/** The single hash line on $stdout, or '' when there is not exactly one. */
function ht_hash(string $stdout): string
{
    $lines = array_values(array_filter(explode("\n", trim($stdout)), static fn(string $line): bool => trim($line) !== ''));
    return count($lines) === 1 ? trim($lines[0]) : '';
}

$password = 'Correct-Horse-Battery-55!';

fwrite(STDOUT, "== The password is not taken as an argument\n");
[$code, $stdout, $stderr] = ht_run([$password], '');
ht_check($code !== 0, 'Given the password as an argument, the tool stops with an error');
ht_check(trim($stdout) === '', 'Given the password as an argument, the tool prints no hash');
ht_check(str_contains($stderr, 'not taken as an argument'), 'The tool says the password is not taken as an argument');

fwrite(STDOUT, "\n== Standard input\n");
[$code, $stdout, $stderr] = ht_run([], $password . "\n");
$hash = ht_hash($stdout);
ht_check($code === 0 && $hash !== '' && password_verify($password, $hash), 'A password sent on standard input is hashed');
ht_check(!str_contains($stdout . $stderr, $password), 'The password is not printed');
[$code, $stdout] = ht_run([], $password . "\r\nsecond line\n");
$hash = ht_hash($stdout);
ht_check($code === 0 && $hash !== '' && password_verify($password, $hash), 'Only the first line is used, without its line ending');
[$code, $stdout, $stderr] = ht_run([], '');
ht_check($code !== 0 && trim($stdout) === '' && str_contains($stderr, 'No password was given'), 'Empty input prints no hash and says why');

fwrite(STDOUT, "\n== A terminal\n");
$script = trim((string)@shell_exec('command -v script 2>/dev/null'));
if ($script === '') {
    if (getenv('BMS_HASH_TOOL_TEST_REQUIRE_TTY') === '1') {
        ht_check(false, 'The script command is installed for the terminal check');
    } else {
        fwrite(STDOUT, "SKIP The script command is not installed; the terminal check did not run\n");
    }
} else {
    /** Type lines into the tool on a pseudo-terminal, each after its prompt; returns [exit code, everything shown]. */
    $onTerminal = static function (array $answers) use ($script, $tool): array {
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tool);
        // The tool is answered prompt by prompt, which a command run to its
        // end cannot do, so this keeps its own pipes; the harness tracks the
        // process, so a test that is stopped stops it too.
        $process = proc_open([$script, '-qfec', $command, '/dev/null'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start script.');
        }
        $pid = (string)proc_get_status($process)['pid'];
        bts_track('process', $pid, '-qfec');
        stream_set_blocking($pipes[1], false);
        $shown = '';
        $deadline = microtime(true) + 20;
        $waitFor = static function (string $text) use (&$shown, $pipes, $deadline): bool {
            while (!str_contains($shown, $text) && microtime(true) < $deadline) {
                $read = [$pipes[1]];
                $write = $except = null;
                if (@stream_select($read, $write, $except, 0, 200000) > 0) {
                    $chunk = fread($pipes[1], 8192);
                    if ($chunk === '' || $chunk === false) {
                        if (feof($pipes[1])) {
                            return false;
                        }
                        continue;
                    }
                    $shown .= $chunk;
                }
            }
            return str_contains($shown, $text);
        };
        $prompted = true;
        foreach ($answers as [$prompt, $line]) {
            if (!$waitFor($prompt)) {
                $prompted = false;
                break;
            }
            // The prompt is printed just before the line is read; leave the
            // terminal a moment to stop showing typing, as a person would.
            usleep(300000);
            fwrite($pipes[0], $line . "\n");
            fflush($pipes[0]);
        }
        fclose($pipes[0]);
        while (microtime(true) < $deadline && !feof($pipes[1])) {
            $read = [$pipes[1]];
            $write = $except = null;
            if (@stream_select($read, $write, $except, 0, 200000) > 0) {
                $shown .= (string)fread($pipes[1], 8192);
            }
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        bts_untrack('process', $pid);
        return [$code, $shown, $prompted];
    };

    [$code, $shown, $prompted] = $onTerminal([['Password:', $password], ['Repeat the password:', $password]]);
    ht_check($prompted, 'On a terminal, the tool asks for the password and to repeat it');
    preg_match('/\$2y\$\d\d\$[.\/A-Za-z0-9]{53}|\$argon2[a-z]*\$[^\s]+/', $shown, $match);
    ht_check($code === 0 && isset($match[0]) && password_verify($password, $match[0]), 'The typed password is hashed');
    ht_check(!str_contains($shown, $password), 'Typing is not shown on the terminal');

    [$code, $shown, $prompted] = $onTerminal([['Password:', $password], ['Repeat the password:', 'Something-Else-55!']]);
    ht_check($prompted && $code !== 0 && str_contains($shown, 'did not match') && preg_match('/\$2y\$|\$argon2/', $shown) !== 1, 'Passwords that do not match print no hash');

}

fwrite(STDOUT, "\nPassword hash tool test: " . ($checks - count($failures)) . ' passed, ' . count($failures) . " failed.\n");
exit($failures === [] && $checks > 0 ? 0 : 1);
