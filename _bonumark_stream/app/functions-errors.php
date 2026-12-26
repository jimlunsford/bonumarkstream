<?php

/**
 * Errors: what the error log gets, the message Admin and the public pages
 * show, and the notice that takes a public page's place when it can't be
 * made. functions.php loads this file.
 */

require_once __DIR__ . '/functions.php';

/**
 * Log an exception without secrets. Admin screens show the owner a short
 * reason, so the detail that explains a failure (a server path, a database
 * error, a transport error) is kept here: each earlier exception it was
 * thrown from is logged after it, with its class. Of code PHP can't read,
 * only the kind of error and its place are logged: PHP repeats the text it
 * stopped at. A config.php that can't be read (BmsConfigUnreadable) is
 * logged once, whatever else it stops.
 */
function bms_log_sanitized_exception(string $context, Throwable $e, string $kind = 'admin error', bool $withPlace = false): void
{
    if ($e instanceof BmsConfigUnreadable) {
        if ($e->logged) {
            return;
        }
        $e->logged = true;
    }
    $context = preg_replace('/[^a-z0-9._-]+/i', '-', trim($context)) ?: 'application';
    $parts = [];
    for ($current = $e, $depth = 0; $current !== null && $depth < 5; $current = $current->getPrevious(), $depth++) {
        $message = str_replace(["\r", "\n"], ' ', trim($current->getMessage()));
        $repeats = $current instanceof ParseError;
        if ($repeats) {
            $message = 'PHP stopped at an error (' . get_class($current) . ')';
        } elseif ($current instanceof BmsConfigUnreadable) {
            $message = $current->reason;
        }
        $message = preg_replace('/\b(password|pass|token|secret|api[_ -]?key|cron[_ -]?key|authorization|cookie|session(?:[_ -]?id)?)\s*[:=]\s*(?:"[^"]*"|\'[^\']*\'|[^\s,;]+)/i', '$1=[redacted]', $message) ?? $message;
        $message = preg_replace('/\b(?:bms[a-z0-9_-]{10,}|[a-f0-9]{48,})\b/i', '[redacted]', $message) ?? $message;
        if (strlen($message) > 900) {
            $message = substr($message, 0, 900) . '…';
        }
        if ($withPlace || $repeats || $current instanceof BmsConfigUnreadable) {
            $message .= ' in ' . $current->getFile() . ($current->getLine() > 0 ? ' on line ' . $current->getLine() : '');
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
 *
 * A public page is not shown with less: it would say that a post doesn't
 * exist, or that the site is empty. A failed read stands for the whole page
 * there (bms_answer_public_route()), unless $pageStands is true: the page is
 * right without what the lookup reads, as an image is without its other
 * sizes.
 */
function bms_log_lookup_failure(string $lookup, Throwable $e, bool $pageStands = false): void
{
    static $logged = [];
    if (isset($logged[$lookup]) || (!$pageStands && bms_public_route_keeps_failure($e)) || !empty($GLOBALS['bms_public_notice_rendering'])) {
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

/** The notice a visitor sees when a public page, or an action on one, can't be completed. */
const BMS_PUBLIC_FAILURE_NOTICE = 'The request could not be completed. Try again or contact the site admin.';

/** The seconds a visitor's software is asked to wait before it tries a page again that the database could not be read for. */
const BMS_PUBLIC_RETRY_SECONDS = 300;

/** The errors that end a request where they happen: PHP runs its shutdown functions, and nothing can catch them. */
const BMS_ERRORS_THAT_STOP_PHP = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

/**
 * Answer a public route: $route writes the page, and exits or returns.
 *
 * A page that can't be made is answered with the general notice in its
 * place, sent with headers that keep every cache from storing it, and one
 * line in the error log:
 *
 * - HTTP 503, with Retry-After, when the database can't be read: it doesn't
 *   answer, a table can't be read, or a read the page was made with failed,
 *   also one whose lookup went on with a default, such as an empty list
 *   (bms_log_lookup_failure()). The page is held back until it is finished,
 *   so nothing of it has been sent by then.
 * - HTTP 500 for anything else: an uncaught error, one that stops PHP, or a
 *   config.php that can't be read, as after a typing error in it. The error
 *   log names the file and the line.
 *
 * The notice never holds the error's text, whatever PHP's display_errors is
 * set to.
 *
 * $kind names the route, as the address does (index.php). The feeds, the
 * sitemap and robots.txt answer the notice as plain text, and every other
 * route as a page. The account page is held back only until the database has
 * been read once: it changes sign-ins, and does that as it always has, by
 * whether its output has begun. It sends its page in one piece, once it knows
 * whether a read failed. A site that is not installed yet runs $route with
 * nothing held back.
 *
 * An answer to a form, or to a link the site mailed, says itself what became
 * of it (bms_public_route_answers()), so a failed read doesn't take its page
 * away: a lookup in it goes on with its default. Where that page can't be
 * made at all, the notice in its place says it too.
 *
 * A site whose files are ahead of its migrations goes on showing what it
 * can: a table or a column a pending migration adds is not a failed read.
 */
function bms_answer_public_route(string $kind, callable $route): void
{
    // The error log names the route: any other text in the address is Home's.
    $kind = preg_match('/^[a-z_]{1,30}$/D', $kind = strtolower(trim($kind))) === 1 ? $kind : 'home';
    $level = ob_get_level();
    $GLOBALS['bms_public_route'] = [
        'kind' => $kind,
        'level' => $level,
        'reads' => true,
        'failure' => null,
        'unreadable' => false,
        // What the page says of a form or a mailed link.
        'answer' => '',
        // Given back for the notice, when the page used up PHP's memory.
        'room' => str_repeat("\0", 262144),
    ];
    ob_start();
    if (PHP_SAPI !== 'cli' && ini_get('display_errors') !== '0') {
        // The host keeps display_errors on (functions.php turns it off).
        // PHP prints an error that stops it in place of the page held back
        // when memory runs out, so it leaves those to bms_finish_public_route().
        error_reporting(error_reporting() & ~BMS_ERRORS_THAT_STOP_PHP);
    }
    register_shutdown_function('bms_finish_public_route');
    try {
        // This runs config.php, where an error can stop PHP as well.
        $installed = bms_is_installed();
        if ($installed) {
            bms_check_public_route_database($kind);
        }
        $held = $installed && $kind !== 'account';
        if (!$held) {
            while (ob_get_level() > $level) {
                ob_end_flush();
            }
        }
        // Only a page asked for on its own stands or falls with each lookup.
        $GLOBALS['bms_public_route']['reads'] = $installed && in_array(strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')), ['GET', 'HEAD'], true)
            && !($kind === 'account' && in_array(bms_request_text($_GET, 'action'), ['confirm_email', 'verify'], true));
        $route();
    } catch (Throwable $e) {
        // The first failure counts: what follows can come from it.
        $GLOBALS['bms_public_route']['failure'] ??= $e;
        $GLOBALS['bms_public_route']['unreadable'] = $GLOBALS['bms_public_route']['unreadable'] || bms_database_error_in($GLOBALS['bms_public_route']['failure']) !== null;
    }
    bms_finish_public_route();
}

/**
 * Stop a public page that has no database to read before it does anything
 * else: the settings and the posts are read once. robots.txt reads the
 * settings alone.
 */
function bms_check_public_route_database(string $kind): void
{
    try {
        // Loading the application reads settings.
        require_once __DIR__ . '/database.php';
        bms_db()->query('SELECT 1 FROM ' . bms_table('settings') . ' LIMIT 1')->fetchAll();
        if (!in_array($kind, ['robots'], true)) {
            bms_db()->query('SELECT 1 FROM ' . bms_table('posts') . ' LIMIT 1')->fetchAll();
        }
        if ($GLOBALS['bms_public_route']['failure'] !== null) {
            throw $GLOBALS['bms_public_route']['failure'];
        }
    } catch (Throwable $e) {
        // A connection that config.php doesn't describe can't be read either.
        $GLOBALS['bms_public_route']['unreadable'] = true;
        throw $e;
    }
}

/** The database error in $e or in what caused it, or null. */
function bms_database_error_in(?Throwable $e): ?PDOException
{
    for (; $e !== null; $e = $e->getPrevious()) {
        if ($e instanceof PDOException) {
            return $e;
        }
    }
    return null;
}

/**
 * Whether the public page being made keeps the failed read $e as its own
 * failure, to be answered and logged once for the whole page
 * (bms_finish_public_route()). False when no public page is being made, for
 * the answer to a form, for an error that is not the database's, for a value
 * the database didn't take, and for a table or a column that a pending
 * migration adds: the lookup then handles it as it always has.
 */
function bms_public_route_keeps_failure(Throwable $e): bool
{
    $route = $GLOBALS['bms_public_route'] ?? null;
    if (!is_array($route) || !$route['reads']) {
        return false;
    }
    $error = bms_database_error_in($e);
    if ($error === null) {
        return false;
    }
    $state = (string)($error->errorInfo[0] ?? $error->getCode());
    // SQLSTATE class 22 is about a value, such as text that is not in the
    // table's character set.
    if (str_starts_with($state, '22')) {
        return false;
    }
    if (bms_pending_migration_adds_what_is_missing($error)) {
        return false;
    }
    $GLOBALS['bms_public_route']['failure'] ??= $e;
    $GLOBALS['bms_public_route']['unreadable'] = true;
    return true;
}

/** Whether $error is a missing table or column that a migration which has yet to run adds. */
function bms_pending_migration_adds_what_is_missing(PDOException $error): bool
{
    if (!in_array((string)($error->errorInfo[0] ?? $error->getCode()), ['42S02', '42S22'], true)) {
        return false;
    }
    require_once __DIR__ . '/database.php';
    try {
        return bms_pending_migration_names() !== [];
    } catch (Throwable $e) {
        // The list of migrations can't be read either.
        return false;
    }
}

/**
 * The public page being made says $message of a form or of a mailed link.
 * From here on a failed read doesn't take the page away; one that failed
 * before is logged, and the page goes on without it.
 */
function bms_public_route_answers(string $message): void
{
    if (!is_array($GLOBALS['bms_public_route'] ?? null)) {
        return;
    }
    $failure = $GLOBALS['bms_public_route']['failure'];
    $GLOBALS['bms_public_route'] = array_replace($GLOBALS['bms_public_route'], ['answer' => $message, 'reads' => false, 'failure' => null, 'unreadable' => false]);
    if ($failure !== null) {
        bms_log_lookup_failure('public-route-' . $GLOBALS['bms_public_route']['kind'], $failure);
    }
}

/** The failure the public page being made has met so far, or null: what it holds by then is not whole. */
function bms_public_route_failure(): ?Throwable
{
    return $GLOBALS['bms_public_route']['failure'] ?? null;
}

/**
 * What $work returns, run beside the public page being made: a read that
 * fails in it, as in a scheduled task a visitor's request runs, says
 * nothing about the page.
 */
function bms_beside_public_route(callable $work): mixed
{
    $route = $GLOBALS['bms_public_route'] ?? null;
    if (!is_array($route)) {
        return $work();
    }
    $GLOBALS['bms_public_route']['reads'] = false;
    try {
        return $work();
    } finally {
        $GLOBALS['bms_public_route']['reads'] = $route['reads'];
    }
}

/**
 * Send the public page bms_answer_public_route() held back, or the notice
 * in its place when it could not be made. Runs once: as the route returns,
 * as PHP ends after the route's own exit or an error that stops PHP, or
 * from a route whose page is a finished file, which then follows without
 * being held back. False when the notice was sent.
 */
function bms_finish_public_route(): bool
{
    $route = $GLOBALS['bms_public_route'] ?? null;
    if (!is_array($route)) {
        return true;
    }
    $GLOBALS['bms_public_route'] = null;
    $route['room'] = '';
    $failure = $route['failure'] ?? bms_config_stopped_request();
    $last = error_get_last();
    $stopped = $failure === null && is_array($last) && ($last['type'] & BMS_ERRORS_THAT_STOP_PHP) !== 0;
    if ($failure === null && !$stopped) {
        while (ob_get_level() > $route['level']) {
            ob_end_flush();
        }
        return true;
    }
    while (ob_get_level() > $route['level']) {
        ob_end_clean();
    }
    if ($stopped && (error_reporting() & $last['type']) === 0) {
        $failure = new ErrorException($last['message'], 0, $last['type'], $last['file'], $last['line']);
    }
    if ($failure !== null) {
        // PHP has logged any other error that stopped it itself, and
        // bms_config() a config.php that can't be read. An error in the code
        // is found by its file and line.
        bms_log_sanitized_exception('public-route-' . $route['kind'], $failure, 'public page failed', !$route['unreadable']);
    }
    $plain = in_array($route['kind'], ['feed', 'sitemap', 'robots'], true);
    if (!headers_sent()) {
        header_remove('Location');
        header_remove('Content-Length');
        // PHP names HTTP 500 in a status line of its own when an error stops
        // it, and only another status line takes that one's place.
        $status = $route['unreadable'] ? '503 Service Unavailable' : '500 Internal Server Error';
        header('HTTP/1.1 ' . $status, true, (int)$status);
        if ($route['unreadable']) {
            header('Retry-After: ' . BMS_PUBLIC_RETRY_SECONDS);
        }
        header('Content-Type: text/' . ($plain ? 'plain' : 'html') . '; charset=UTF-8');
        bms_send_session_no_cache_headers();
        bms_send_security_headers();
    }
    echo $plain ? BMS_PUBLIC_FAILURE_NOTICE . "\n" : bms_public_failure_page($stopped || $failure instanceof BmsConfigUnreadable, $route['answer']);
    return false;
}

/**
 * The page that holds the general notice: inside the theme's layout, with
 * the site's header and footer, while the settings can be read; without
 * them otherwise, since the name, the theme and the menu are not known then,
 * and after an error that stopped PHP, which leaves little room, or a
 * config.php that can't be read ($bare).
 * $answer is what the page would have said of a form or a mailed link
 * (bms_public_route_answers()).
 */
function bms_public_failure_page(bool $bare, string $answer = ''): string
{
    $title = 'This page could not be shown.';
    $message = $answer === '' || $answer === BMS_PUBLIC_FAILURE_NOTICE ? BMS_PUBLIC_FAILURE_NOTICE
        : $answer . ' The rest of this page can\'t be shown right now. Open it again in a few minutes.';
    // The page's failure is logged: what else can't be read for the notice
    // is not logged again.
    $GLOBALS['bms_public_notice_rendering'] = true;
    if (!$bare) {
        try {
            require_once __DIR__ . '/renderer.php';
            bms_db()->query('SELECT 1 FROM ' . bms_table('settings') . ' LIMIT 1')->fetchAll();
            // A private page has no sharing tags, and counts as no page view.
            return bms_render_public_notice_page('unavailable', $title, $message, [
                'private_surface' => true,
                'title' => rtrim($title, '.') . ' | ' . (string)bms_setting_or_config('site_name'),
            ]);
        } catch (Throwable $e) {
            // The plain page below needs nothing from the database.
        }
    }
    $css = '';
    foreach (['assets/style.css', 'assets/themes/default/assets/css/theme.css'] as $path) {
        $css .= '<link rel="stylesheet" href="' . htmlspecialchars(bms_notice_asset_url($path), ENT_QUOTES, 'UTF-8') . '">';
    }
    return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . rtrim($title, '.') . '</title>' . $css
        . '</head><body class="bonumark-public public-theme-default context-unavailable ledger-accent-copper ledger-density-comfortable ledger-width-standard"><div class="site-wrapper stream-site-wrapper"><div class="site-shell stream-site-shell"><main class="site-main stream-shell timeline ledger-layout-shell" id="site-main">'
        . '<section class="stream-empty stream-state-card ledger-panel ledger-empty-panel"><h1>' . $title . '</h1><p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p></section></main></div></div></body></html>';
}

/**
 * bms_asset_url() for a notice, which has to be right when neither the
 * database nor config.php can be read: the site's folder is the one
 * config.php names, or else the one the web server runs the request from,
 * and the file is this release's own.
 */
function bms_notice_asset_url(string $path): string
{
    try {
        $folder = bms_is_installed() ? (string)bms_config()['base_path'] : bms_request_base_path();
    } catch (Throwable $e) {
        // config.php can't be read, which is logged.
        $folder = bms_request_base_path();
    }
    $folder = trim($folder, '/');
    $version = trim((string)@file_get_contents(bms_root_path('VERSION')));
    return ($folder !== '' ? '/' . $folder : '') . '/' . $path . '?v=' . rawurlencode($version)
        . '&h=' . substr((string)@hash_file('sha256', dirname(__DIR__, 2) . '/' . $path), 0, 16);
}
