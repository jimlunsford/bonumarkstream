<?php
/**
 * Admin error messages (Work 51): which failure an Admin screen explains.
 *
 * bms_admin_exception_message() shows the message of a RuntimeException that
 * Bonumark throws, or one of Bonumark's own subclasses, and the screen's
 * general message for a database error, a RuntimeException subclass that PHP
 * raises, and any other error. No database or server is used.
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

restore_error_handler();
fwrite(STDOUT, "\nAdmin flash exception test: " . ($failures === 0 ? 'passed' : $failures . ' failed') . ".\n");
exit($failures === 0 ? 0 : 1);
