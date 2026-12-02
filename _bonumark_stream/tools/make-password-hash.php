<?php
/**
 * Print a password hash, for example to repair an account by hand.
 *
 *   php _bonumark_stream/tools/make-password-hash.php
 *       Asks for the password twice. Typing is not shown.
 *
 *   printf '%s\n' "$PASSWORD" | php _bonumark_stream/tools/make-password-hash.php
 *       Reads the password from the first line of standard input.
 *
 * The password is not taken as a command-line argument. Only the hash is
 * written to standard output; prompts and messages go to standard error.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo 'Run this from the command line.' . PHP_EOL;
    exit(1);
}

const BMS_HASH_TOOL_USAGE = "Usage: php _bonumark_stream/tools/make-password-hash.php\n"
    . "Type the password when asked; typing is not shown. Or send it on standard input:\n"
    . "  printf '%s\\n' \"\$PASSWORD\" | php _bonumark_stream/tools/make-password-hash.php\n";

/** Stop with a message on standard error and nothing on standard output. */
function bms_hash_tool_fail(string $message): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}

/** The terminal's settings, from stty, or '' when they cannot be read. */
function bms_hash_tool_terminal_state(): string
{
    if (!function_exists('shell_exec')) {
        return '';
    }
    return trim((string)@shell_exec('stty -g 2>/dev/null'));
}

/**
 * Ask for one line on the terminal without showing what is typed. Returns
 * null when the terminal cannot stop showing typing.
 */
function bms_hash_tool_read_hidden(string $prompt): ?string
{
    $saved = bms_hash_tool_terminal_state();
    if ($saved === '') {
        return null;
    }
    $restore = static function () use ($saved): void {
        @shell_exec('stty ' . escapeshellarg($saved) . ' 2>/dev/null');
    };
    @shell_exec('stty -echo 2>/dev/null');
    if (bms_hash_tool_terminal_state() === $saved) {
        return null;
    }
    if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal') && defined('SIGINT')) {
        // Ctrl-C while typing still leaves the terminal as it was.
        pcntl_async_signals(true);
        pcntl_signal(SIGINT, static function () use ($restore): void {
            $restore();
            fwrite(STDERR, PHP_EOL);
            exit(130);
        });
    }
    try {
        fwrite(STDERR, $prompt);
        $line = fgets(STDIN);
    } finally {
        $restore();
        fwrite(STDERR, PHP_EOL);
    }
    return $line === false ? '' : rtrim($line, "\r\n");
}

$arguments = array_slice($argv, 1);
if ($arguments === ['--help'] || $arguments === ['-h']) {
    fwrite(STDOUT, BMS_HASH_TOOL_USAGE);
    exit(0);
}
if ($arguments !== []) {
    bms_hash_tool_fail("The password is not taken as an argument.\n" . rtrim(BMS_HASH_TOOL_USAGE));
}

if (stream_isatty(STDIN)) {
    $password = bms_hash_tool_read_hidden('Password: ');
    if ($password === null) {
        bms_hash_tool_fail("This terminal cannot hide typing, so the password was not read.\nSend it on standard input instead:\n  printf '%s\\n' \"\$PASSWORD\" | php _bonumark_stream/tools/make-password-hash.php");
    }
    if ($password !== '' && bms_hash_tool_read_hidden('Repeat the password: ') !== $password) {
        bms_hash_tool_fail('The passwords did not match. Nothing was printed.');
    }
} else {
    $input = (string)stream_get_contents(STDIN);
    $password = rtrim(explode("\n", $input, 2)[0], "\r");
}

if ($password === '') {
    bms_hash_tool_fail("No password was given.\n" . rtrim(BMS_HASH_TOOL_USAGE));
}

fwrite(STDOUT, password_hash($password, PASSWORD_DEFAULT) . PHP_EOL);
