<?php

/**
 * Errors: what the error log gets, and the message Admin and the public
 * pages show. functions.php loads this file.
 */

require_once __DIR__ . '/functions.php';

/**
 * Log an exception without secrets. Admin screens show the owner a short
 * reason, so the detail that explains a failure (a server path, a database
 * error, a transport error) is kept here: each earlier exception it was
 * thrown from is logged after it, with its class.
 */
function bms_log_sanitized_exception(string $context, Throwable $e, string $kind = 'admin error'): void
{
    $context = preg_replace('/[^a-z0-9._-]+/i', '-', trim($context)) ?: 'application';
    $parts = [];
    for ($current = $e, $depth = 0; $current !== null && $depth < 5; $current = $current->getPrevious(), $depth++) {
        $message = str_replace(["\r", "\n"], ' ', trim($current->getMessage()));
        $message = preg_replace('/\b(password|pass|token|secret|api[_ -]?key|cron[_ -]?key|authorization|cookie|session(?:[_ -]?id)?)\s*[:=]\s*(?:"[^"]*"|\'[^\']*\'|[^\s,;]+)/i', '$1=[redacted]', $message) ?? $message;
        $message = preg_replace('/\b(?:bms[a-z0-9_-]{10,}|[a-f0-9]{48,})\b/i', '[redacted]', $message) ?? $message;
        if (strlen($message) > 900) {
            $message = substr($message, 0, 900) . '…';
        }
        $parts[] = $depth === 0 ? $message : 'Caused by ' . get_class($current) . ': ' . $message;
    }
    error_log('Bonumark Stream ' . $kind . ' [' . $context . ']: ' . implode(' | ', $parts));
}

function bms_log_admin_exception(string $context, Throwable $e): void
{
    bms_log_sanitized_exception($context, $e);
}

/**
 * A lookup that answers a database error with its default, such as a
 * setting's fallback, no post, or an empty list, keeps the page working:
 * the error log says why it shows less. Each lookup is logged once a
 * request, as "Bonumark Stream lookup failed [lookup]: ...", with secrets
 * redacted (bms_log_sanitized_exception()).
 */
function bms_log_lookup_failure(string $lookup, Throwable $e): void
{
    static $logged = [];
    if (isset($logged[$lookup])) {
        return;
    }
    $logged[$lookup] = true;
    bms_log_sanitized_exception($lookup, $e, 'lookup failed');
}

/**
 * The message of a failure that Bonumark wrote for people to read, or ''.
 *
 * Bonumark throws a RuntimeException or an InvalidArgumentException, or one
 * of its own subclasses of either, with a message written for the owner or a
 * Remote API client, such as why a package, an image or a field was refused.
 * A database error (PDOException, itself a RuntimeException), another
 * subclass PHP or a library raises, an error PHP raises, and anything else
 * can carry internal detail, so its message is never shown or stored for
 * people: Admin screens, Remote API answers, ActivityPub records, System
 * Check and import results show a general message instead, and the error
 * log keeps the detail.
 */
function bms_bonumark_exception_message(Throwable $e): string
{
    $class = get_class($e);
    $bonumarkClass = stripos($class, 'bms') === 0;
    $ownMessage = ($e instanceof RuntimeException && !$e instanceof PDOException && ($class === RuntimeException::class || $bonumarkClass))
        || ($e instanceof InvalidArgumentException && ($class === InvalidArgumentException::class || $bonumarkClass));
    return $ownMessage ? trim($e->getMessage()) : '';
}

/**
 * The message an Admin screen shows for an action that failed: Bonumark's
 * own (bms_bonumark_exception_message()), or the screen's general $fallback.
 * The Admin catch that calls it logs the failure.
 */
function bms_admin_exception_message(Throwable $e, string $fallback): string
{
    $message = bms_bonumark_exception_message($e);
    return $message !== '' ? $message : $fallback;
}

/**
 * The message a record or a result keeps for a failure outside an Admin
 * screen's own catch, such as an ActivityPub delivery or an import result:
 * Bonumark's own message, or $fallback. A failure that gets $fallback is
 * logged in full under $logContext, so its detail is not lost.
 */
function bms_failure_message(Throwable $e, string $fallback, string $logContext): string
{
    $message = bms_bonumark_exception_message($e);
    if ($message !== '') {
        return $message;
    }
    bms_log_sanitized_exception($logContext, $e);
    return $fallback;
}

/** Flash bms_admin_exception_message() for a failed Admin action. */
function bms_admin_flash_exception(Throwable $e, string $fallback, string $type = 'error'): void
{
    bms_flash(bms_admin_exception_message($e, $fallback), $type);
}

/**
 * A database failure described for System Check: the SQLSTATE code, the
 * server's error number and a plain reason, as in "SQLSTATE[HY000] [1045]
 * The database did not accept the user name and password in
 * _bonumark_stream/config.php." The driver's own text is left out, because
 * it can name the database user, the host, the database and its tables; the
 * error log keeps it. A message Bonumark wrote is returned as it is.
 */
function bms_database_error_summary(Throwable $e): string
{
    $own = bms_bonumark_exception_message($e);
    if ($own !== '') {
        return $own;
    }
    bms_log_sanitized_exception('system-check', $e);
    if (!$e instanceof PDOException) {
        return 'An error on this site stopped the check. The server error log has the detail.';
    }
    // The SQLSTATE code and the error number come from errorInfo, or from
    // the message when PDO left errorInfo empty. Nothing else is read.
    $info = is_array($e->errorInfo) ? $e->errorInfo : [];
    $state = preg_match('/^[0-9A-Z]{5}$/', (string)($info[0] ?? '')) === 1 ? (string)$info[0] : '';
    $number = (int)($info[1] ?? 0);
    $text = $e->getMessage();
    if ($state === '' && preg_match('/SQLSTATE\[([0-9A-Z]{5})\]/', $text, $match) === 1) {
        $state = $match[1];
    }
    if ($number === 0 && preg_match('/SQLSTATE\[[0-9A-Z]{5}\](?: \[(\d+)\]|:[^:]*: (\d+) )/', $text, $match) === 1) {
        $number = (int)(($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? 0));
    }
    $reason = match ($number) {
        1045 => 'The database did not accept the user name and password in _bonumark_stream/config.php.',
        1044 => 'The database user may not use the database named in _bonumark_stream/config.php.',
        1049 => 'The database named in _bonumark_stream/config.php does not exist.',
        2002, 2003 => 'The database server did not answer at the host in _bonumark_stream/config.php.',
        2005 => 'The database host in _bonumark_stream/config.php could not be found.',
        2006, 2013 => 'The connection to the database server was lost.',
        1040 => 'The database server has too many connections.',
        1142, 1143 => 'The database user lacks a permission this check needs.',
        1146 => 'A table is missing. Run the database upgrade, or restore the database from a backup.',
        1054 => 'A column is missing. Run the database upgrade.',
        default => 'The database reported an error. The server error log has the detail.',
    };
    return ($state !== '' ? 'SQLSTATE[' . $state . ']' . ($number > 0 ? ' [' . $number . ']' : '') . ' ' : '') . $reason;
}
