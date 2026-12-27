<?php
/**
 * Admin error messages (Work 54): a static check of the source.
 *
 * 1. Every catch in admin/ goes through bms_admin_flash_exception() or
 *    bms_admin_exception_message(), so the owner sees Bonumark's own reason
 *    (a RuntimeException or an InvalidArgumentException) and a database or
 *    PHP error keeps the general message, and it logs the failure. The few
 *    that report no failure of their own, or show a message of their own for
 *    one Bonumark exception, are listed below with the reason.
 * 2. No message that Admin or the API can show copies another error's
 *    text (an exception's, PHP's, JSON's, or the XML readers' from libxml),
 *    the output of a transport or program, or a server path into itself.
 * 3. Outside Admin, the same rule: every place shipped code reads an
 *    exception's text or libxml's error text either writes it only to the
 *    error log or is listed below with the reason, and no caught exception
 *    is turned into text.
 *    The Remote API, public notices, the ActivityPub error records, System
 *    Check and the import and media results each keep only a message that
 *    meets the rule, or a general one.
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

// Every catch in admin/ either goes through the helper and logs, or is
// listed here with the reason. Each listed catch is found by its file and a
// fragment of its body (an empty fragment means an empty body), and the
// count must match, so a changed or added catch is checked again.
$listed = [
    ['admin/upgrade.php', 'bms_upgrade_recovery_different_package_message()', 1, 'A package that is not the one recovery started with: its own message, and the package stays staged for the owner to confirm.'],
    ['admin/import.php', 'bms_import_source_unavailable_message(', 1, 'A staged export that is gone or changed: its own message, which says what to do.'],
    ['admin/_activitypub-ui.php', 'return bms_ap_admin_h($value);', 1, 'A stored time that cannot be read is shown as stored.'],
    ['admin/_system-ui.php', 'return null;', 1, 'System Check shows its results as unavailable, never as an all-clear.'],
    ['admin/tools.php', '$taskStatus = [];', 1, 'Tools shows the scheduled task status as not yet checked.'],
    ['admin/export.php', '$staticRendererReady = false;', 1, 'Export reports the renderer as unavailable with its own message.'],
    ['admin/export.php', '$failure = $e;', 1, 'The failure branch below logs it and uses bms_admin_exception_message().'],
    ['admin/upgrade.php', '$upgradeHistory = [];', 1, 'Upgrade shows no history and says an empty list verifies nothing.'],
    ['admin/user-edit.php', '', 3, 'A record count that cannot be read shows 0.'],
    ['admin/mail.php', '', 1, 'Recording the failed test email is best effort; the outer catch reports the failure.'],
    ['admin/scheduled-runner.php', "'Scheduled task check failed.'", 1, 'The browser heartbeat ignores this response; the owner never sees it.'],
    ['admin/share-target.php', "bms_log_sanitized_exception('share-target', \$e);\n            \$token = '';", 1, 'A share sent while signed out that cannot be kept: the log keeps the cause, and the sender, who is not signed in, sees the fixed message that follows the catch.'],
];
$listedFound = array_fill(0, count($listed), 0);
$helper = '/\bbms_admin_(flash_exception|exception_message)\s*\(/';
$catchCount = 0;
$helperCount = 0;
foreach (glob($root . '/admin/*.php') as $path) {
    $file = 'admin/' . basename($path);
    foreach (bms_error_messages_test_catches((string)file_get_contents($path)) as $catch) {
        $catchCount++;
        $usesHelper = preg_match($helper, $catch['body']) === 1;
        $helperCount += $usesHelper ? 1 : 0;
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
        $expect($catch['variable'] === '' || !preg_match('/' . preg_quote($catch['variable'], '/') . '->getMessage\(\)/', $catch['body']), $label . ' shows no exception message directly');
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
        if (!in_array($class, ['RuntimeException', 'InvalidArgumentException'], true) && stripos($class, 'bms') !== 0) {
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

// libxml's error text is the message of a LibXMLError (libxml_get_errors(),
// libxml_get_last_error()); xml_error_string() is the XML parser's.
$unsafe = '/->getMessage\(\)|\bcurl_error\(|\berror_get_last\(|\bjson_last_error_msg\(|\blibxml_get_(?:errors|last_error)\(|->message\b|\bxml_error_string\(|\$(errstr|stderr|stdout)\b/';
foreach ([
    "'Line ' . \$error->line . ': ' . trim(\$error->message)" => true,
    "'Not well-formed: ' . libxml_get_last_error()?->message" => true,
    "'XML error: ' . xml_error_string(xml_get_error_code(\$parser))" => true,
    "'The export is not well-formed XML at line ' . (int)\$error->line . '.'" => false,
] as $sample => $caught) {
    $expect((preg_match($unsafe, $sample) === 1) === $caught, 'The message check ' . ($caught ? 'refuses' : 'allows') . ': ' . $sample);
}
$pathVariable = '/(?<!bms_site_path_label\(|bms_upgrade_label\(|basename\()\$(path|dir|directory|destination|source|zipPath|file|target|root|tmpRoot|backupRoot|publicRoot|packageRoot)\b/';
$throwCount = 0;
$files = array_merge(glob($root . '/admin/*.php'), glob($root . '/_bonumark_stream/app/*.php'), glob($root . '/_bonumark_stream/app/importers/*.php'));
foreach ($files as $path) {
    $file = substr($path, strlen($root) + 1);
    foreach (bms_error_messages_test_throws((string)file_get_contents($path)) as $throw) {
        $throwCount++;
        $label = $file . ':' . $throw['line'];
        $expect(preg_match($unsafe, $throw['message']) !== 1, $label . ' does not copy another error or program output into its message');
        $expect(preg_match($pathVariable, $throw['message']) !== 1, $label . ' names no server path in its message');
    }
}
fwrite(STDOUT, 'Checked ' . $throwCount . " messages Admin or the API can show.\n");

// 3. Outside Admin. Every PHP file the release ships, outside scripts/.
$shipped = glob($root . '/*.php');
foreach (['admin', 'api', '_bonumark_stream/app', '_bonumark_stream/migrations', '_bonumark_stream/tools'] as $folder) {
    if (!is_dir($root . '/' . $folder)) {
        continue;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $folder, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
            $shipped[] = $file->getPathname();
        }
    }
}
sort($shipped);

/**
 * Each place a file reads an exception's text (getMessage(), getFile(),
 * getTrace(), getTraceAsString() or __toString()) or libxml's error text (a
 * message property, as a LibXMLError has, or xml_error_string()), with the
 * statement it is in (comments left out, whitespace collapsed).
 */
function bms_error_messages_test_text_reads(string $source): array
{
    $tokens = token_get_all($source);
    $count = count($tokens);
    $reads = [];
    $operators = [T_OBJECT_OPERATOR, defined('T_NULLSAFE_OBJECT_OPERATOR') ? T_NULLSAFE_OBJECT_OPERATOR : T_OBJECT_OPERATOR];
    $skip = static fn(int $k): bool => is_array($tokens[$k]) && in_array($tokens[$k][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
    $next = static function (int $k) use ($count, $skip): int {
        for ($k++; $k < $count && $skip($k); $k++) {
        }
        return $k;
    };
    for ($i = 0; $i < $count; $i++) {
        if (!is_array($tokens[$i])) {
            continue;
        }
        if (in_array($tokens[$i][0], $operators, true)) {
            $j = $next($i);
            if (!is_array($tokens[$j] ?? null) || $tokens[$j][0] !== T_STRING) {
                continue;
            }
            $exceptionText = in_array(strtolower($tokens[$j][1]), ['getmessage', 'getfile', 'gettrace', 'gettraceasstring', '__tostring'], true);
            // A message property read, not a method called or a property set.
            $libxmlText = $tokens[$j][1] === 'message' && !in_array($tokens[$next($j)] ?? '', ['(', '='], true);
            if (!$exceptionText && !$libxmlText) {
                continue;
            }
        } elseif (!in_array($tokens[$i][0], [T_STRING, T_NAME_FULLY_QUALIFIED], true) || strtolower(ltrim($tokens[$i][1], '\\')) !== 'xml_error_string') {
            continue;
        }
        $start = $i;
        while ($start > 0 && !in_array($tokens[$start - 1], [';', '{', '}'], true) && !(is_array($tokens[$start - 1]) && in_array($tokens[$start - 1][0], [T_OPEN_TAG, T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
            $start--;
        }
        $depth = 0;
        for ($end = $start; $end < $count; $end++) {
            $text = is_array($tokens[$end]) ? $tokens[$end][1] : $tokens[$end];
            if (in_array($text, ['(', '[', '{'], true)) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                if (--$depth < 0) {
                    break;
                }
            } elseif ($text === ';' && $depth === 0) {
                break;
            }
        }
        $statement = '';
        for ($k = $start; $k <= min($end, $count - 1); $k++) {
            if (!$skip($k)) {
                $statement .= is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
            } elseif ($tokens[$k][0] === T_WHITESPACE) {
                $statement .= ' ';
            }
        }
        $reads[] = ['line' => $tokens[$i][2], 'statement' => trim((string)preg_replace('/\s+/', ' ', $statement))];
    }
    return $reads;
}

// libxml's error text is found even when it reaches a message through a
// variable; a line number, or a message property being set, is not a read.
$libxmlSample = "<?php\n\$error = libxml_get_last_error();\n\$this->message = 'Set here.';\n\$line = \$error->line;\n\$reason = trim(\$error->message);\n\$parserReason = xml_error_string(xml_get_error_code(\$parser));\nthrow new BMS_WxrXmlError('Line ' . \$line . ': ' . \$reason);\n";
$expect(array_column(bms_error_messages_test_text_reads($libxmlSample), 'statement') === ['$reason = trim($error->message);', '$parserReason = xml_error_string(xml_get_error_code($parser));'], 'Each read of libxml\'s error text is found, and nothing else');

// A read inside error_log() goes only to the error log. Every other read is
// listed with the reason; each is found by its file and a fragment of its
// statement, and the count must match, so a changed or added read is
// checked again.
$textReads = [
    ['install.php', '$error = $e->getMessage();', 2, "The person installing typed those credentials and needs the driver's reason."],
    ['_bonumark_stream/app/functions-errors.php', 'return $ownMessage ? trim($e->getMessage())', 1, 'The rule itself: only a message Bonumark wrote is returned.'],
    ['_bonumark_stream/app/functions-errors.php', 'trim($current->getMessage())', 1, 'The error log writer, which redacts secrets.'],
    ['_bonumark_stream/app/functions-errors.php', "\$message .= ' in ' . \$current->getFile()", 1, 'The error log writer again: the file and line of an error in the code, or in config.php.'],
    ['_bonumark_stream/app/functions.php', '$inside = $e->getFile() !== __FILE__;', 1, 'Loading config.php tells whether an error is in the file or in opening it.'],
    ['_bonumark_stream/app/functions.php', '$inside ? $e->getFile() : $path', 1, 'The place of an error in config.php, for the error log; its message and its trace are not read.'],
    ['_bonumark_stream/app/functions-errors.php', '$text = $e->getMessage();', 1, 'System Check reads only the SQLSTATE code and the error number from it.'],
    ['_bonumark_stream/app/api.php', '$e instanceof BMS_Api_Exception ? $e->getMessage() :', 1, "The API's own exception: a fixed message, or a reason that meets the rule (bms_api_refused())."],
    ['_bonumark_stream/app/importers.php', '$message = $e->getMessage();', 1, 'Import compares a database error with known causes to name a plain reason.'],
    ['_bonumark_stream/app/database.php', '$message = strtolower($e->getMessage());', 1, 'A migration compares the text with errors that mean the change is already in place.'],
    ['_bonumark_stream/app/auth-users.php', "str_contains((string)\$e->getMessage(), 'email_normalized')", 1, 'An account change compares the text to tell a duplicate address from other errors.'],
    ['_bonumark_stream/app/database-content-save.php', "str_contains(\$e->getMessage(), 'post_type_slug_status')", 1, 'A new post compares the text to tell a slug another post holds from other errors.'],
    ['admin/export.php', "str_contains(\$failure->getMessage(), 'already running')", 1, 'Export compares the text to tell an export in progress from a failure.'],
    ['_bonumark_stream/app/pages.php', "'Page creation cleanup failed: ' . \$cleanup->getMessage()", 1, 'The cause in the exception chain, for the error log; the owner sees the outer message only.'],
    ['_bonumark_stream/app/registration.php', '$mailError = $e->getMessage();', 1, 'The registration route writes it only to the error log.'],
    ['_bonumark_stream/app/upgrader.php', 'get_class($e) === RuntimeException::class ? $e->getMessage()', 1, 'The same rule as bms_bonumark_exception_message(), which an older site the upgrader runs beside does not have.'],
    ['_bonumark_stream/app/routes.php', '$notice = $e->getMessage();', 1, "A comment rate limit: Bonumark's own message (BmsCommentRateLimitException) for the visitor."],
];
$textReadsFound = array_fill(0, count($textReads), 0);
$readCount = 0;
$logOnly = 0;
$caughtCount = 0;
foreach ($shipped as $path) {
    $file = substr($path, strlen($root) + 1);
    $source = (string)file_get_contents($path);
    foreach (bms_error_messages_test_text_reads($source) as $read) {
        $readCount++;
        if (str_starts_with($read['statement'], 'error_log(')) {
            $logOnly++;
            continue;
        }
        $listedIndex = null;
        foreach ($textReads as $index => [$listedFile, $fragment]) {
            if ($listedFile === $file && str_contains($read['statement'], $fragment)) {
                $listedIndex = $index;
                $textReadsFound[$index]++;
                break;
            }
        }
        $expect($listedIndex !== null, $file . ':' . $read['line'] . ' reads an exception\'s or libxml\'s error text outside the error log: ' . $read['statement']);
    }
    // A caught exception turned into text (concatenated, cast, interpolated,
    // echoed or exported) would carry its message and trace.
    foreach (bms_error_messages_test_catches($source) as $catch) {
        $caughtCount++;
        if ($catch['variable'] === '') {
            continue;
        }
        $variable = preg_quote($catch['variable'], '/');
        $asText = '/(?:\.\s*|\(string\)\s*|\b(?:echo|print|strval|print_r|var_export|var_dump|json_encode|sprintf|printf)\s*\(?\s*)' . $variable . '\b(?!\s*->)|' . $variable . '\b(?!\s*->)\s*\.(?!\.)|"[^"]*(?:\{\s*)?' . $variable . '\b(?!\s*->)[^"]*"/';
        $expect(preg_match($asText, $catch['body']) !== 1, $file . ':' . $catch['line'] . ' does not turn the caught exception into text');
    }
}
foreach ($textReads as $index => [$file, $fragment, $expectedCount, $reason]) {
    $expect($textReadsFound[$index] === $expectedCount, 'The listed read is still there, ' . $expectedCount . ' time(s): ' . $file . ' (' . $reason . ')');
}
$routesSource = (string)file_get_contents($root . '/_bonumark_stream/app/routes.php');
$expect(substr_count($routesSource, "'mail_error'") === 2 && str_contains($routesSource, "error_log('Bonumark Stream verification mail error: ' . (string)\$result['mail_error']);"), 'A verification mail error reaches only the error log');
fwrite(STDOUT, 'Checked ' . count($shipped) . ' shipped PHP files: ' . $readCount . ' reads of exception or libxml error text (' . $logOnly . ' only to the error log) and ' . $caughtCount . " catch blocks.\n");

// The Remote API: a refused request passes on only a message that meets the
// rule, as 422; anything else gets the general 500, logged in full. Each
// catch in api.php passes the caught exception to bms_api_refused() or
// bms_api_error_response(), rethrows an API exception, throws one with a
// fixed message, or passes nothing on but, for a lookup that answers with
// its default, to the error log (bms_log_lookup_failure()).
$apiSource = (string)file_get_contents($root . '/_bonumark_stream/app/api.php');
$expect(str_contains($apiSource, '$reason = bms_bonumark_exception_message($e);') && str_contains($apiSource, "return \$reason !== '' ? new BMS_Api_Exception(\$reason, 422, \$apiCode, \$e) : \$e;"), 'bms_api_refused() passes on only a message that meets the rule, as 422');
$expect(str_contains($apiSource, "\$message = \$e instanceof BMS_Api_Exception ? \$e->getMessage() : 'The API request could not be completed.';") && str_contains($apiSource, "if (!\$e instanceof BMS_Api_Exception || \$status >= 500) {\n        bms_log_sanitized_exception('api', \$e);"), 'Any other API failure gets the general message, and the error log keeps it');
$expect(str_contains($apiSource, "throw bms_api_refused(\$e, 'media_upload_invalid');") && str_contains($apiSource, "throw bms_api_refused(\$e, 'media_import_failed');"), 'API media upload and media import pass failures through bms_api_refused()');
$apiCatches = bms_error_messages_test_catches($apiSource);
foreach ($apiCatches as $catch) {
    $body = trim($catch['body']);
    $logged = preg_match('/^bms_log_lookup_failure\(\'[a-z_]+\', ' . preg_quote($catch['variable'], '/') . '\);\s*(.*)$/s', $body, $loggedRest) === 1;
    $passes = preg_match('/^throw bms_api_refused\(\$e, \'[a-z_]+\'\);$/', $body) === 1
        || str_contains($body, 'bms_api_error_response($e);')
        || ($body === 'throw $e;' && $catch['types'] === ['BMS_Api_Exception'])
        || preg_match('/^throw new BMS_Api_Exception\(\'[^\']+\', \d{3}, \'[a-z_]+\'(?:, \$e)?\);$/', $body) === 1
        || ($logged && !str_contains($loggedRest[1], $catch['variable']))
        || !str_contains($body, $catch['variable']);
    $expect($passes, '_bonumark_stream/app/api.php:' . $catch['line'] . ' passes a failure on only under the rule');
}
fwrite(STDOUT, 'Checked ' . count($apiCatches) . " catch blocks in the Remote API.\n");

// Stored and displayed messages: the ActivityPub error records, System
// Check and the import and media results.
$stored = [
    ['_bonumark_stream/app/activitypub-delivery.php', "\$lastError = bms_failure_message(\$e, 'The delivery stopped because of an error on this site. The server error log has the detail.', 'activitypub-delivery');", 'A publication delivery error record'],
    ['_bonumark_stream/app/activitypub-inbox.php', "\$lastError = bms_failure_message(\$error, 'The remote actor could not be fetched because of an error on this site. The server error log has the detail.', 'activitypub-actor-fetch')", 'A remote actor fetch error record'],
    ['_bonumark_stream/app/activitypub-inbox.php', "'last_error' => bms_text_substr(bms_failure_message(\$e, 'The follower response could not be delivered because of an error on this site. The server error log has the detail.', 'activitypub-follower-response'), 0, 1000),", 'A follower response delivery error record'],
    ['_bonumark_stream/app/activitypub-owner.php', "bms_failure_message(\$e, 'The activity could not be delivered because of an error on this site. The server error log has the detail.', 'activitypub-owner-delivery')", 'An owner activity delivery error record'],
    ['_bonumark_stream/app/import-media.php', "'Could not import media ' . \$url . ': ' . bms_failure_message(\$e, ", 'An import media warning'],
    ['_bonumark_stream/app/importers-restore.php', "'Could not restore media ' . basename(\$original) . ': ' . bms_failure_message(\$e, ", 'A media restore warning'],
    ['_bonumark_stream/app/media.php', "\$results['messages'][] = bms_failure_message(\$e, ", 'A bulk media action result'],
    ['_bonumark_stream/app/media-variants.php', "'message' => bms_failure_message(\$e, 'Its image sizes could not be made", 'An image size result'],
    ['_bonumark_stream/app/importers/BlueskyArchiveImporter.php', "'Bluesky archive import failed during preview: ' . bms_failure_message(\$e, ", 'A Bluesky archive preview error'],
    ['_bonumark_stream/app/importers/TwitterArchiveImporter.php', "'Twitter/X archive import failed during preview: ' . bms_failure_message(\$e, ", 'A Twitter/X archive preview error'],
];
foreach ($stored as [$file, $fragment, $label]) {
    $expect(substr_count((string)file_get_contents($root . '/' . $file), $fragment) === 1, $label . ' keeps only a message that meets the rule (' . $file . ')');
}
$functionsSource = (string)file_get_contents($root . '/_bonumark_stream/app/functions-system-check.php');
$statusStart = strpos($functionsSource, 'function bms_security_status(bool $packageFiles = false): array');
$statusEnd = $statusStart === false ? false : strpos($functionsSource, "\nfunction ", $statusStart + 1);
$statusSource = $statusStart === false ? '' : substr($functionsSource, $statusStart, $statusEnd === false ? null : $statusEnd - $statusStart);
$expect(substr_count($statusSource, '. bms_database_error_summary($e)') === 4 && !str_contains($statusSource, 'getMessage('), 'System Check names each database failure by its code and a plain reason');

// Public notices: the rule first, then the patterns of internal detail as a
// second check on a message Bonumark wrote.
$noticeStart = strpos($routesSource, 'function bms_public_safe_exception_notice(');
$noticeEnd = $noticeStart === false ? false : strpos($routesSource, "\nfunction ", $noticeStart + 1);
$noticeSource = $noticeStart === false ? '' : substr($routesSource, $noticeStart, $noticeEnd === false ? null : $noticeEnd - $noticeStart);
$ruleAt = strpos($noticeSource, "\$message = bms_bonumark_exception_message(\$e);\n    if (\$message === '') {\n        bms_log_sanitized_exception('public-route', \$e);\n        return \$fallback;\n    }");
$patternsAt = strpos($noticeSource, '$unsafePatterns = [');
$expect($ruleAt !== false && $patternsAt !== false && $ruleAt < $patternsAt && !str_contains($noticeSource, 'getMessage('), 'A public notice shows only a message that meets the rule, then checks it against the patterns');

fwrite(STDOUT, "\nAdmin error messages test: " . ($failures === 0 ? 'passed, ' . $checks . ' checks' : $failures . ' failed of ' . $checks) . ".\n");
exit($failures === 0 ? 0 : 1);
