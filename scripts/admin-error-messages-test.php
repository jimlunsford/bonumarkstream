<?php
/**
 * Admin error messages (Work 54): a static check of the source.
 *
 * 1. Every catch in admin/ that catches any error goes through
 *    bms_admin_flash_exception() or bms_admin_exception_message(), so the
 *    owner sees Bonumark's own reason and a database or PHP error keeps the
 *    general message, and it logs the failure. The few that report no
 *    failure of their own are listed below with the reason. A catch of one
 *    exception type with a message of its own is left as it is.
 * 2. No message that Admin can show copies another error's text, the
 *    output of a transport or program, or a server path into itself.
 *
 * No database or server is used.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

error_reporting(E_ALL);
$root = dirname(__DIR__);
$failures = 0;
$checks = 0;
$expect = static function (bool $condition, string $label) use (&$failures, &$checks): void {
    $checks++;
    if (!$condition) {
        $failures++;
        fwrite(STDOUT, 'FAIL ' . $label . "\n");
    }
};

/** Each catch block in a file: its line, caught types, variable and body. */
function bms_error_messages_test_catches(string $source): array
{
    $tokens = token_get_all($source);
    $count = count($tokens);
    $catches = [];
    for ($i = 0; $i < $count; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_CATCH) {
            continue;
        }
        $line = $tokens[$i][2];
        $j = $i + 1;
        while ($j < $count && $tokens[$j] !== '(') {
            $j++;
        }
        $header = '';
        for ($j++; $j < $count && $tokens[$j] !== ')'; $j++) {
            $header .= is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
        }
        preg_match('/^(.*?)(\$[A-Za-z_][A-Za-z0-9_]*)?\s*$/s', trim($header), $parts);
        $types = array_values(array_filter(array_map(static fn(string $type): string => ltrim(trim($type), '\\'), explode('|', (string)($parts[1] ?? '')))));
        while ($j < $count && $tokens[$j] !== '{') {
            $j++;
        }
        $depth = 0;
        $body = '';
        for (; $j < $count; $j++) {
            $text = is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
            if ($text === '{' || (is_array($tokens[$j]) && in_array($tokens[$j][0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
            } elseif ($text === '}') {
                $depth--;
                if ($depth === 0) {
                    break;
                }
            }
            $body .= $text;
        }
        $catches[] = ['line' => $line, 'types' => $types, 'variable' => (string)($parts[2] ?? ''), 'body' => substr($body, 1)];
    }
    return $catches;
}

// Every catch in admin/ that catches any error either goes through the
// helper and logs, or is listed here with the reason it reports no failure
// of its own. Each listed catch is found by its file and a fragment of its
// body (an empty fragment means an empty body), and the count must match,
// so a changed or added catch is checked again.
$listed = [
    ['admin/_activitypub-ui.php', 'return bms_ap_admin_h($value);', 1, 'A stored time that cannot be read is shown as stored.'],
    ['admin/_comments-ui.php', 'return $value;', 1, 'A stored time that cannot be read is shown as stored.'],
    ['admin/_system-ui.php', 'return null;', 1, 'System Check shows its results as unavailable, never as an all-clear.'],
    ['admin/tools.php', '$taskStatus = [];', 1, 'Tools shows the scheduled task status as not yet checked.'],
    ['admin/export.php', '$staticRendererReady = false;', 1, 'Export reports the renderer as unavailable with its own message.'],
    ['admin/export.php', '$failure = $e;', 1, 'The failure branch below logs it and uses bms_admin_exception_message().'],
    ['admin/upgrade.php', '$upgradeHistory = [];', 1, 'Upgrade shows no history and says an empty list verifies nothing.'],
    ['admin/user-edit.php', '', 3, 'A record count that cannot be read shows 0.'],
    ['admin/mail.php', '', 1, 'Recording the failed test email is best effort; the outer catch reports the failure.'],
    ['admin/scheduled-runner.php', "'Scheduled task check failed.'", 1, 'The browser heartbeat ignores this response; the owner never sees it.'],
];
$listedFound = array_fill(0, count($listed), 0);
$generic = ['Throwable', 'Exception', 'RuntimeException', 'ErrorException'];
$helper = '/\bbms_admin_(flash_exception|exception_message)\s*\(/';
$catchCount = 0;
$helperCount = 0;
foreach (glob($root . '/admin/*.php') as $path) {
    $file = 'admin/' . basename($path);
    foreach (bms_error_messages_test_catches((string)file_get_contents($path)) as $catch) {
        $catchCount++;
        $usesHelper = preg_match($helper, $catch['body']) === 1;
        $helperCount += $usesHelper ? 1 : 0;
        if (array_intersect($catch['types'], $generic) === []) {
            // One exception type with a message of its own, such as a
            // validation message or a staged import that is gone.
            continue;
        }
        $listedIndex = null;
        foreach ($listed as $index => [$listedFile, $fragment]) {
            $body = trim($catch['body']);
            if ($listedFile === $file && ($fragment === '' ? $body === '' : str_contains($body, $fragment))) {
                $listedIndex = $index;
                $listedFound[$index]++;
                break;
            }
        }
        if ($listedIndex !== null) {
            continue;
        }
        $label = $file . ':' . $catch['line'];
        $expect($usesHelper, $label . ' reports a failure through bms_admin_flash_exception() or bms_admin_exception_message()');
        $expect(str_contains($catch['body'], 'bms_log_admin_exception(') || str_contains($catch['body'], 'bms_log_sanitized_exception('), $label . ' logs the failure');
        // A validation message (InvalidArgumentException) is shown where the
        // page showed it before the helper existed; nothing else directly.
        $direct = preg_replace('/\$e instanceof InvalidArgumentException \? (?:trim\()?\$e->getMessage\(\)\)?/', '', $catch['body']) ?? $catch['body'];
        $expect($catch['variable'] === '' || !preg_match('/' . preg_quote($catch['variable'], '/') . '->getMessage\(\)/', $direct), $label . ' shows no other exception message directly');
    }
}
foreach ($listed as $index => [$file, $fragment, $expectedCount, $reason]) {
    $expect($listedFound[$index] === $expectedCount, 'The listed catch is still there, ' . $expectedCount . ' time(s): ' . $file . ' (' . $reason . ')');
}
$exportSource = (string)file_get_contents($root . '/admin/export.php');
$expect(str_contains($exportSource, 'bms_admin_exception_message($failure, \'\')') && str_contains($exportSource, "bms_log_admin_exception('export', \$failure)"), 'A failed export step is logged and shown through the helper');
fwrite(STDOUT, 'Checked ' . $catchCount . ' catch blocks in admin/; ' . $helperCount . " use the helper.\n");

/** The first argument of each `throw new` whose message Admin can show. */
function bms_error_messages_test_throws(string $source): array
{
    $tokens = token_get_all($source);
    $count = count($tokens);
    $throws = [];
    for ($i = 0; $i < $count; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_THROW) {
            continue;
        }
        $j = $i + 1;
        while ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
            $j++;
        }
        if (!is_array($tokens[$j]) || $tokens[$j][0] !== T_NEW) {
            continue;
        }
        $j++;
        while ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
            $j++;
        }
        $class = is_array($tokens[$j]) ? ltrim($tokens[$j][1], '\\') : '';
        if ($class !== 'RuntimeException' && stripos($class, 'bms') !== 0) {
            continue;
        }
        $line = $tokens[$j][2];
        while ($j < $count && $tokens[$j] !== '(') {
            $j++;
        }
        $depth = 0;
        $argument = '';
        for ($j++; $j < $count; $j++) {
            $text = is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j];
            if (in_array($text, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif ($text === ',' && $depth === 0) {
                break;
            }
            $argument .= $text;
        }
        $throws[] = ['line' => $line, 'class' => $class, 'message' => trim($argument)];
    }
    return $throws;
}

// The API wraps validation messages for API clients. These responses never
// reach Admin.
$apiOnly = ['_bonumark_stream/app/api.php'];
$unsafe = '/->getMessage\(\)|\bcurl_error\(|\berror_get_last\(|\bjson_last_error_msg\(|\$(errstr|stderr|stdout)\b/';
$pathVariable = '/(?<!bms_site_path_label\(|basename\()\$(path|dir|directory|destination|source|zipPath|file|target|root|tmpRoot|backupRoot|publicRoot|packageRoot)\b/';
$throwCount = 0;
$files = array_merge(glob($root . '/admin/*.php'), glob($root . '/_bonumark_stream/app/*.php'), glob($root . '/_bonumark_stream/app/importers/*.php'));
foreach ($files as $path) {
    $file = substr($path, strlen($root) + 1);
    foreach (bms_error_messages_test_throws((string)file_get_contents($path)) as $throw) {
        $throwCount++;
        if (in_array($file, $apiOnly, true) && $throw['class'] === 'BMS_Api_Exception') {
            continue;
        }
        $label = $file . ':' . $throw['line'];
        $expect(preg_match($unsafe, $throw['message']) !== 1, $label . ' does not copy another error or program output into its message');
        $expect(preg_match($pathVariable, $throw['message']) !== 1, $label . ' names no server path in its message');
    }
}
fwrite(STDOUT, 'Checked ' . $throwCount . " messages Admin can show.\n");

fwrite(STDOUT, "\nAdmin error messages test: " . ($failures === 0 ? 'passed, ' . $checks . ' checks' : $failures . ' failed of ' . $checks) . ".\n");
exit($failures === 0 ? 0 : 1);
