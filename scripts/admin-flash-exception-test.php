<?php
/**
 * Admin error messages (Work 51): which failure an Admin screen explains.
 *
 * bms_admin_exception_message() shows the message of a RuntimeException that
 * Bonumark throws, or one of Bonumark's own subclasses, and the screen's
 * general message for a database error, a RuntimeException subclass that PHP
 * raises, and any other error. No database or server is used.
 *
 * Work 54: the error log keeps each exception a failure was thrown from,
 * and an InvalidArgumentException follows the RuntimeException rule.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

error_reporting(E_ALL);
set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

require_once dirname(__DIR__) . '/_bonumark_stream/app/functions.php';

/** Stands in for an exception class of Bonumark's own. */
final class BmsFlashTestException extends RuntimeException
{
}

/** Stands in for a validation exception class of Bonumark's own. */
final class BmsFlashTestArgumentException extends InvalidArgumentException
{
}

/** Stands in for a validation exception a library raises. */
final class LibraryFlashTestArgumentException extends InvalidArgumentException
{
}

$failures = 0;
$expect = static function (bool $condition, string $label) use (&$failures): void {
    fwrite(STDOUT, ($condition ? 'PASS ' : 'FAIL ') . $label . "\n");
    if (!$condition) {
        $failures++;
    }
};

$fallback = 'Could not save. Please try again.';
$expect(bms_admin_exception_message(new RuntimeException('Favicons must be JPG, PNG, GIF, or WebP images.'), $fallback) === 'Favicons must be JPG, PNG, GIF, or WebP images.', 'A RuntimeException Bonumark throws shows its message');
$expect(bms_admin_exception_message(new BmsFlashTestException('Bonumark subclass message.'), $fallback) === 'Bonumark subclass message.', "A subclass of Bonumark's own shows its message");
$expect(bms_admin_exception_message(new PDOException('SQLSTATE[42S02]: Base table or view not found: bms_settings'), $fallback) === $fallback, 'A database error shows the general message');
$expect(bms_admin_exception_message(new UnexpectedValueException('RecursiveDirectoryIterator::__construct(/srv/site/private): Failed to open directory'), $fallback) === $fallback, 'A RuntimeException subclass PHP raises shows the general message');
$expect(bms_admin_exception_message(new TypeError('Argument #1 must be of type string'), $fallback) === $fallback, 'A PHP error shows the general message');
$expect(bms_admin_exception_message(new Exception('Generic exception'), $fallback) === $fallback, 'A plain Exception shows the general message');
$expect(bms_admin_exception_message(new RuntimeException('   '), $fallback) === $fallback, 'An empty message shows the general message');
// Work 54: a validation message follows the same rule.
$expect(bms_admin_exception_message(new InvalidArgumentException('Alt text must be 255 characters or fewer. Shorten the description and try again.'), $fallback) === 'Alt text must be 255 characters or fewer. Shorten the description and try again.', 'An InvalidArgumentException Bonumark throws shows its message');
$expect(bms_admin_exception_message(new BmsFlashTestArgumentException('Bonumark validation subclass message.'), $fallback) === 'Bonumark validation subclass message.', "A validation subclass of Bonumark's own shows its message");
$expect(bms_admin_exception_message(new LibraryFlashTestArgumentException('Library detail: /srv/site/vendor/lib.php'), $fallback) === $fallback, 'An InvalidArgumentException subclass a library raises shows the general message');
$expect(bms_admin_exception_message(new DomainException('Domain detail'), $fallback) === $fallback && bms_admin_exception_message(new LogicException('Logic detail'), $fallback) === $fallback, 'Other logic exceptions show the general message');
$expect(bms_admin_exception_message(new InvalidArgumentException('  '), $fallback) === $fallback, 'An empty validation message shows the general message');

// The same rule outside Admin. A record or a result keeps Bonumark's own
// message, or a general one, and a failure that gets the general one is
// logged in full.
$expect(bms_bonumark_exception_message(new BmsFlashTestException('Own reason.')) === 'Own reason.' && bms_bonumark_exception_message(new PDOException('SQLSTATE[42S02]: Base table or view not found')) === '' && bms_bonumark_exception_message(new TypeError('Type detail')) === '', 'The rule outside Admin is the rule Admin uses');
$recordLog = tempnam(sys_get_temp_dir(), 'bms-flash-record-');
$previousRecordLog = ini_set('error_log', $recordLog);
$kept = bms_failure_message(new BmsFlashTestException('The remote inbox returned HTTP 500.'), 'The delivery stopped because of an error on this site.', 'flash-test-record');
$general = bms_failure_message(new PDOException("SQLSTATE[HY000] [1045] Access denied for user 'site'@'db.internal' (using password: YES)"), 'The delivery stopped because of an error on this site.', 'flash-test-record');
ini_set('error_log', $previousRecordLog === false ? '' : $previousRecordLog);
$recordLogged = (string)file_get_contents($recordLog);
unlink($recordLog);
$expect($kept === 'The remote inbox returned HTTP 500.' && $general === 'The delivery stopped because of an error on this site.', "A record keeps Bonumark's own message, or the general one");
$expect(substr_count($recordLogged, 'admin error [flash-test-record]') === 1 && str_contains($recordLogged, 'SQLSTATE[HY000] [1045]'), 'Only the failure that gets the general message is logged, in full');

// System Check names a database failure by its SQLSTATE code, the server's
// error number and a plain reason, never by the user, host, database or
// table the driver names. The error log keeps the driver's text.
$pdoFailure = static function (string $message, ?array $errorInfo = null): PDOException {
    $e = new PDOException($message);
    $e->errorInfo = $errorInfo;
    return $e;
};
$checkLog = tempnam(sys_get_temp_dir(), 'bms-flash-check-');
$previousCheckLog = ini_set('error_log', $checkLog);
$summaries = [
    'credentials' => bms_database_error_summary($pdoFailure("SQLSTATE[HY000] [1045] Access denied for user 'site_user'@'db.internal' (using password: YES)")),
    'database' => bms_database_error_summary($pdoFailure("SQLSTATE[HY000] [1049] Unknown database 'site_db'")),
    'unreachable' => bms_database_error_summary($pdoFailure('SQLSTATE[HY000] [2002] php_network_getaddresses: getaddrinfo for db.internal failed: Name or service not known')),
    'table' => bms_database_error_summary($pdoFailure("SQLSTATE[42S02]: Base table or view not found: 1146 Table 'site_db.bms_users' doesn't exist", ['42S02', 1146, "Table 'site_db.bms_users' doesn't exist"])),
    'permission' => bms_database_error_summary($pdoFailure("SQLSTATE[42000]: Syntax error or access violation: 1142 SELECT command denied to user 'site_user'@'db.internal' for table 'bms_users'")),
    'other' => bms_database_error_summary($pdoFailure("SQLSTATE[HY000]: General error: 1205 Lock wait timeout for user 'site_user'@'db.internal'")),
    'php' => bms_database_error_summary(new TypeError('bms_db(): Return value must be of type PDO, null returned in /srv/site/_bonumark_stream/app/database.php')),
    'own' => bms_database_error_summary(new RuntimeException('Bonumark Stream is not connected to a database yet. Run the installer.')),
];
ini_set('error_log', $previousCheckLog === false ? '' : $previousCheckLog);
$checkLogged = (string)file_get_contents($checkLog);
unlink($checkLog);
$expect($summaries['credentials'] === 'SQLSTATE[HY000] [1045] The database did not accept the user name and password in _bonumark_stream/config.php.', 'System Check names a refused login by its code and a plain reason');
$expect($summaries['database'] === 'SQLSTATE[HY000] [1049] The database named in _bonumark_stream/config.php does not exist.' && $summaries['unreachable'] === 'SQLSTATE[HY000] [2002] The database server did not answer at the host in _bonumark_stream/config.php.', 'System Check names a missing database and an unreachable server by code and reason');
$expect($summaries['table'] === 'SQLSTATE[42S02] [1146] A table is missing. Run the database upgrade, or restore the database from a backup.' && $summaries['permission'] === 'SQLSTATE[42000] [1142] The database user lacks a permission this check needs.', 'System Check reads the error number of a query failure from errorInfo or from the message');
$expect($summaries['other'] === 'SQLSTATE[HY000] [1205] The database reported an error. The server error log has the detail.' && $summaries['php'] === 'An error on this site stopped the check. The server error log has the detail.', 'Any other failure gets a general reason');
$expect($summaries['own'] === 'Bonumark Stream is not connected to a database yet. Run the installer.', "System Check keeps Bonumark's own message");
$named = array_filter($summaries, static fn(string $summary): bool => preg_match('/site_user|db\.internal|site_db|bms_users|getaddrinfo|Access denied|\/srv\//', $summary) === 1);
$expect($named === [], 'No summary names the database user, host, database, table or a server path');
$expect(substr_count($checkLogged, 'admin error [system-check]') === 7 && str_contains($checkLogged, "Access denied for user 'site_user'@'db.internal'"), 'The error log keeps the driver text of each database failure');

// Work 54: the owner sees the short reason; the error log keeps the detail
// it was thrown from, without secrets.
$log = tempnam(sys_get_temp_dir(), 'bms-flash-log-');
$previousLog = ini_set('error_log', $log);
$chained = new RuntimeException('Could not save a file. Check that the site folders are writable.', 0,
    new RuntimeException('Could not write file: /srv/private/site/data/file.json password=hunter2', 0,
        new PDOException('SQLSTATE[42S02]: Base table or view not found: bms_settings')));
bms_log_admin_exception('flash-test', $chained);
ini_set('error_log', $previousLog === false ? '' : $previousLog);
$logged = (string)file_get_contents($log);
unlink($log);
$expect(bms_admin_exception_message($chained, $fallback) === 'Could not save a file. Check that the site folders are writable.', 'The owner sees only the outer reason of a chained failure');
$expect(str_contains($logged, 'admin error [flash-test]: Could not save a file.') && str_contains($logged, 'Caused by RuntimeException: Could not write file: /srv/private/site/data/file.json') && str_contains($logged, 'Caused by PDOException: SQLSTATE[42S02]'), 'The error log keeps each cause with its class');
$expect(!str_contains($logged, 'hunter2') && str_contains($logged, 'password=[redacted]'), 'The error log redacts secrets in causes too');

// Work 54: a message the owner can see names a file by its place inside the
// site, never by the server folders around it.
$siteRoot = dirname(bms_root_path());
$expect(bms_site_path_label($siteRoot . '/_bonumark_stream/backups/upgrades/20260101-120000') === '_bonumark_stream/backups/upgrades/20260101-120000', 'A path inside the site is named from the site root');
$expect(bms_site_path_label('/var/tmp/phpA1B2C3') === 'phpA1B2C3', 'A path outside the site is named by its last part');
$blocker = tempnam(sys_get_temp_dir(), 'bms-flash-block-');
set_error_handler(static fn(): bool => true);
try {
    bms_write_file($blocker . '/folder/file.json', '{}');
    $writeError = null;
} catch (Throwable $e) {
    $writeError = $e;
} finally {
    restore_error_handler();
    unlink($blocker);
}
$expect($writeError instanceof RuntimeException && str_starts_with($writeError->getMessage(), 'Could not create the folder folder.') && !str_contains($writeError->getMessage(), sys_get_temp_dir()), 'A file that cannot be written is named without server folders');

restore_error_handler();
fwrite(STDOUT, "\nAdmin flash exception test: " . ($failures === 0 ? 'passed' : $failures . ' failed') . ".\n");
exit($failures === 0 ? 0 : 1);
