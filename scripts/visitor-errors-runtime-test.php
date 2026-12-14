<?php
/**
 * What visitors see when something goes wrong: HTTP regression test
 * (Work 66B).
 *
 * The disposable install is served with display_errors on, as some hosts
 * have it:
 *
 * - A web request runs with display_errors off, so PHP's own messages,
 *   which can name files and queries, reach the error log and not the
 *   visitor. A profile or a search asked for with ?user[]=x or ?q[]=x shows
 *   no PHP message.
 * - A database error on the profile route shows the visitor the notice the
 *   other public routes show, with HTTP 500, and the error log keeps it.
 * - The command line keeps its own display_errors.
 *
 * BMS_VISITOR_ERRORS_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit. Requires BMS_DB_HOST,
 * BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and BMS_DB_DANGER_RESET=1. Only
 * random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = rtrim((string)getenv('BMS_VISITOR_ERRORS_TEST_SOURCE') ?: dirname(__DIR__), '/');

// The router runs this at the start of every request: at the end of the
// request it writes the display_errors the request ran with.
$work = bts_temp_dir('visitor-errors');
$settingLog = $work . '/display-errors.log';
$errorLog = $work . '/php-errors.log';
$hook = $work . '/hook.php';
file_put_contents($hook, '<?php' . "\n"
    . 'register_shutdown_function(static function (): void {' . "\n"
    . '    file_put_contents(' . var_export($settingLog, true) . ', ($_SERVER[\'REQUEST_URI\'] ?? \'\') . \' \' . var_export(ini_get(\'display_errors\'), true) . "\n", FILE_APPEND | LOCK_EX);' . "\n"
    . '});' . "\n");

$site = bts_site_start([
    'source' => $source,
    'php_ini' => ['display_errors=1', 'error_reporting=-1', 'html_errors=0', 'log_errors=1', 'error_log=' . $errorLog],
    'request_hook' => $hook,
]);
$root = bts_site($site)['root'];

/** The display_errors the request for $uri ran with, as the hook wrote it. */
function ve_display_errors(string $uri): string
{
    global $settingLog;
    clearstatcache();
    $found = 'not written';
    foreach (is_file($settingLog) ? (file($settingLog, FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
        if (str_starts_with($line, $uri . ' ')) {
            $found = substr($line, strlen($uri) + 1);
        }
    }
    return $found;
}

/** The PHP messages and internal detail in a response body, if any. */
function ve_internal_detail(string $body): array
{
    global $root;
    $found = [];
    foreach (['Warning:', 'Notice:', 'Deprecated:', 'Fatal error', 'Uncaught', 'Stack trace', 'SQLSTATE', 'PDOException', 'Array to string conversion', '.php on line', '.php:', $root] as $text) {
        if (str_contains($body, $text)) {
            $found[] = $text === $root ? 'the site folder' : $text;
        }
    }
    return $found;
}

/** The error log, or '' when nothing was logged. */
function ve_error_log(): string
{
    global $errorLog;
    clearstatcache();
    return is_file($errorLog) ? (string)file_get_contents($errorLog) : '';
}

bts_section('A web request shows visitors no PHP message, even where display_errors is on', static function () use ($site): void {
    $jar = [];
    $profile = bts_request($site, '/profile/owner/', $jar);
    bts_check($profile['status'] === 200 && str_contains($profile['body'], '>Owner<'), 'The owner\'s profile is shown (HTTP ' . $profile['status'] . ')');
    bts_check(ve_display_errors('/profile/owner/') === "'0'", 'A web request runs with display_errors off (' . ve_display_errors('/profile/owner/') . ')');

    $jar = [];
    $array = bts_request($site, '/profile/?user%5B%5D=x', $jar);
    $detail = ve_internal_detail($array['body']);
    bts_check($detail === [] && $array['status'] === 404, 'A profile asked for with ?user[]=x is not found, with no PHP message (HTTP ' . $array['status'] . ($detail === [] ? '' : '; shows: ' . implode(', ', $detail)) . ')');

    $jar = [];
    $search = bts_request($site, '/search/?q%5B%5D=x', $jar);
    $detail = ve_internal_detail($search['body']);
    bts_check($detail === [] && $search['status'] === 200, 'A search asked for with ?q[]=x shows no PHP message (HTTP ' . $search['status'] . ($detail === [] ? '' : '; shows: ' . implode(', ', $detail)) . ')');
});

bts_section('A database error on the profile route shows the notice the other public routes show', static function () use ($site): void {
    $pdo = bts_pdo();
    $prefix = bts_site($site)['prefix'];
    $before = strlen(ve_error_log());
    $pdo->exec('RENAME TABLE `' . $prefix . 'users` TO `' . $prefix . 'users_away`');
    try {
        $jar = [];
        $failed = bts_request($site, '/profile/owner/', $jar);
    } finally {
        $pdo->exec('RENAME TABLE `' . $prefix . 'users_away` TO `' . $prefix . 'users`');
    }
    $detail = ve_internal_detail($failed['body']);
    bts_check($failed['status'] === 500 && str_contains($failed['body'], 'The request could not be completed. Try again or contact the site admin.'), 'The visitor gets HTTP 500 and the notice: The request could not be completed. Try again or contact the site admin. (HTTP ' . $failed['status'] . ')');
    bts_check($detail === [] && !str_contains($failed['body'], 'users_away') && !str_contains($failed['body'], $prefix), 'The page names no table, query, file or PHP message' . ($detail === [] ? '' : ' (shows: ' . implode(', ', $detail) . ')'));
    $logged = substr(ve_error_log(), $before);
    bts_check(str_contains($logged, 'public-route'), 'The error log keeps the error');
    $jar = [];
    bts_check(bts_request($site, '/profile/owner/', $jar)['status'] === 200, 'Once the database answers again, the profile is shown');
});

bts_section('The command line keeps its own display_errors', static function () use ($root): void {
    foreach (['1', 'stderr', '0'] as $setting) {
        $output = [];
        $code = 0;
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=' . escapeshellarg($setting) . ' -r ' . escapeshellarg('require ' . var_export($root . '/_bonumark_stream/app/functions.php', true) . '; echo ini_get("display_errors");') . ' 2>&1', $output, $code);
        bts_check($code === 0 && implode("\n", $output) === $setting, 'With display_errors=' . $setting . ', the command line still has ' . $setting . ' once the application is loaded (' . implode(' ', $output) . ')');
    }
});

bts_finish('Visitor errors runtime test');
