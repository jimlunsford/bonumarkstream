<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
    }
    exit('CLI only.');
}

error_reporting(E_ALL);
ini_set('display_errors', '1');
set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

// Comment times go through bms_format_stored_datetime() in functions.php,
// which reads the site's timezone from the configuration. A copy of
// functions.php beside a temporary configuration puts the site in New York.
$temporary = sys_get_temp_dir() . '/bms-comments-ui-test-' . bin2hex(random_bytes(4));
mkdir($temporary . '/_bonumark_stream/app', 0700, true);
copy(dirname(__DIR__) . '/_bonumark_stream/app/functions.php', $temporary . '/_bonumark_stream/app/functions.php');
file_put_contents($temporary . '/_bonumark_stream/config.php', "<?php\nreturn ['timezone' => 'America/New_York'];\n");
register_shutdown_function(static function () use ($temporary): void {
    @unlink($temporary . '/_bonumark_stream/config.php');
    @unlink($temporary . '/_bonumark_stream/app/functions.php');
    @rmdir($temporary . '/_bonumark_stream/app');
    @rmdir($temporary . '/_bonumark_stream');
    @rmdir($temporary);
});
require $temporary . '/_bonumark_stream/app/functions.php';
require_once dirname(__DIR__) . '/admin/_comments-ui.php';

// Comment times are stored in UTC. 21:31:50 UTC on August 5 is 5:31 PM on
// the site's clock in New York, four hours behind in summer. Admin names the
// site's timezone after every stored time (Work 54).
$formatted = bms_comments_admin_date('2026-08-05 21:31:50');
if ($formatted !== 'Aug 5, 2026 5:31 PM America/New_York') {
    fwrite(STDERR, "Unexpected comment date output: {$formatted}\n");
    exit(1);
}
// In winter New York is five hours behind: 03:15 UTC on January 10 is the
// evening before.
$formatted = bms_comments_admin_date('2026-01-10 03:15:00');
if ($formatted !== 'Jan 9, 2026 10:15 PM America/New_York') {
    fwrite(STDERR, "Unexpected winter comment date output: {$formatted}\n");
    exit(1);
}

if (bms_comments_admin_status_class('trash') !== 'trash') {
    fwrite(STDERR, "Unexpected comment status class.\n");
    exit(1);
}

if (bms_comments_admin_return_url('pending', 'jim') !== '/admin/comments.php?status=pending&q=jim') {
    fwrite(STDERR, "Unexpected comment return URL.\n");
    exit(1);
}

restore_error_handler();
fwrite(STDOUT, "Admin comments runtime helper test passed.\n");
