<?php
/**
 * The Comments screen's display helpers in admin/_comments-ui.php, without a
 * database or a server: the file loads without a warning, comment times read
 * on the site's clock, and the status class and return address are right.
 * scripts/admin-comments-management-runtime-test.php tests the screen itself
 * over HTTP.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
    }
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';

// Comment times go through bms_format_stored_datetime() in functions.php,
// which reads the site's timezone from the configuration. A copy of the
// application and of the Admin files _comments-ui.php loads, beside a
// temporary configuration, puts the site in New York.
$temporary = bts_temp_dir('comments-helpers');
mkdir($temporary . '/_bonumark_stream/app', 0700, true);
bts_copy_tree(dirname(__DIR__) . '/_bonumark_stream/app', $temporary . '/_bonumark_stream/app');
mkdir($temporary . '/admin', 0700);
foreach (['_comments-ui.php', '_layout.php', '_navigation.php'] as $partial) {
    copy(dirname(__DIR__) . '/admin/' . $partial, $temporary . '/admin/' . $partial);
}
file_put_contents($temporary . '/_bonumark_stream/config.php', "<?php\nreturn ['timezone' => 'America/New_York'];\n");

// Any warning or notice from here on fails the test.
error_reporting(E_ALL);
ini_set('display_errors', '1');
set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
    throw new ErrorException($message, 0, $severity, $file, $line);
});
require_once $temporary . '/admin/_comments-ui.php';

// Comment times are stored in UTC. 21:31:50 UTC on August 5 is 5:31 PM on
// the site's clock in New York, four hours behind in summer. Admin names the
// site's timezone after every stored time.
$formatted = bms_comments_admin_date('2026-08-05 21:31:50');
bts_check($formatted === 'Aug 5, 2026 5:31 PM America/New_York', 'A summer comment time reads on the site clock, four hours behind UTC (' . $formatted . ')');
// In winter New York is five hours behind: 03:15 UTC on January 10 is the
// evening before.
$formatted = bms_comments_admin_date('2026-01-10 03:15:00');
bts_check($formatted === 'Jan 9, 2026 10:15 PM America/New_York', 'A winter comment time reads on the site clock, five hours behind UTC (' . $formatted . ')');
bts_check(bms_comments_admin_status_class('trash') === 'trash', 'The trash status has its own class');
bts_check(bms_comments_admin_return_url('pending', 'jim') === '/admin/comments.php?status=pending&q=jim' && bms_comments_admin_return_url('pending', 'jim', 3) === '/admin/comments.php?status=pending&q=jim&page=3', 'The return address keeps the status filter, the search and the page');

restore_error_handler();
bts_finish('Admin comments helper test');
