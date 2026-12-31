<?php

/**
 * The request and its answer: HTTPS, the client's address and trusted
 * proxies, the request's origin and folder, the session and its flash
 * messages, the headers every answer sends, JSON answers and redirects.
 * functions.php loads this file.
 */

require_once __DIR__ . '/functions.php';

function bms_abort_request(string $message, int $status = 400): void
{
    http_response_code($status);
    if (!headers_sent()) {
        header('Content-Type: text/plain; charset=utf-8');
    }
    echo $message;
    exit;
}

function bms_flash(string $message, string $type = 'info'): void
{
    $_SESSION['flash'][] = ['message' => $message, 'type' => $type];
}

/** The notices for this page, which are then forgotten, unless the page doesn't go out (bms_put_back_notices()). */
function bms_get_flash(): array
{
    $messages = $_SESSION['flash'] ?? [];
    // A page can ask more than once, as Home and its composer do.
    $GLOBALS['bms_taken_notices']['flash'] = array_merge($GLOBALS['bms_taken_notices']['flash'] ?? [], $messages);
    unset($_SESSION['flash']);
    return $messages;
}

/** Whether no one sees this page: a HEAD, or one that a script of the site's asks for to read a part of it, as Load More and a form's new token do. */
function bms_page_is_shown_to_no_one(): bool
{
    return strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'HEAD' || strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
}

/** Keep for the next page what a page took and doesn't show, as when a failure's answer takes its place. What it would have done once it is shown isn't done (bms_when_page_is_shown()). */
function bms_put_back_notices(): void
{
    foreach (session_status() === PHP_SESSION_ACTIVE ? ($GLOBALS['bms_taken_notices'] ?? []) : [] as $key => $taken) {
        if ($taken !== []) {
            $_SESSION[$key] = array_merge((array)$taken, (array)($_SESSION[$key] ?? []));
        }
    }
    $GLOBALS['bms_taken_notices'] = [];
    $GLOBALS['bms_when_page_is_shown'] = [];
}

/** Do $work once this page is finished and goes out to someone (bms_page_is_shown()), as noting that a share was shown. */
function bms_when_page_is_shown(callable $work): void
{
    $GLOBALS['bms_when_page_is_shown'][] = $work;
}

/** This page goes out, to someone: what waited for that is done. Where it can't be, the page is right all the same. */
function bms_page_is_shown(): void
{
    $waiting = $GLOBALS['bms_when_page_is_shown'] ?? [];
    $GLOBALS['bms_when_page_is_shown'] = [];
    foreach ($waiting as $work) {
        try {
            $work();
        } catch (Throwable $e) {
            bms_log_sanitized_exception('page-shown', $e);
        }
    }
}

/**
 * Note that the server saved a post the editor may have kept a browser copy
 * of. When autosave fails, the editor keeps a full copy of the post in the
 * browser's localStorage under its autosave key. Once the post is saved, the
 * next Admin page names that key, and assets/admin.js deletes the copy. The
 * key is noted with the others the same editor screen has used: its path
 * alone, and, for the Stream Post with $postId, both the one with its id and
 * the one with its file, $file, that an earlier version used. So is the one
 * this editor used if the post had changed elsewhere. The path can have a
 * space in it, as in a site's folder, and no other whitespace.
 */
function bms_note_saved_editor_copy(string $key, string $file = '', int $postId = 0): void
{
    $key = trim($key);
    if (session_status() !== PHP_SESSION_ACTIVE || preg_match('/^bonumark-autosave:(?:[^\s"\'<>\\\\]| ){1,300}$/', $key) !== 1) {
        return;
    }
    $keys = is_array($_SESSION['bms_saved_editor_copies'] ?? null) ? $_SESSION['bms_saved_editor_copies'] : [];
    $keys[] = $key;
    $keys[] = $key . ':older:' . substr((string)preg_replace('/[^0-9a-f]/', '', bms_request_text($_POST, 'autosave_editor')), 0, 16);
    if (preg_match('/^(bonumark-autosave:.+?):(?:file:.+|post:[0-9]+|new-stream-post)$/', $key, $older) === 1) {
        $keys[] = $older[1];
        if ($postId > 0) {
            array_push($keys, $older[1] . ':post:' . $postId, $older[1] . ':file:' . basename($file));
        }
    }
    $_SESSION['bms_saved_editor_copies'] = array_slice(array_values(array_unique(array_filter($keys, 'is_string'))), -20);
}

/**
 * The key an earlier version kept the same copy under, by the post's file,
 * $file, when $key names a post by its id (bms_editor_autosave_key()). Any
 * other key is returned as it is.
 */
function bms_autosave_key_by_file(string $key, string $file): string
{
    return $file !== '' && preg_match('/^(bonumark-autosave:.+):post:[0-9]+$/D', $key, $match) === 1 ? $match[1] . ':file:' . basename($file) : $key;
}

/** The editor copies noted since the last Admin page, which are then forgotten, unless the page doesn't go out. */
function bms_take_saved_editor_copies(): array
{
    $keys = is_array($_SESSION['bms_saved_editor_copies'] ?? null) ? $_SESSION['bms_saved_editor_copies'] : [];
    $GLOBALS['bms_taken_notices']['bms_saved_editor_copies'] = $keys;
    unset($_SESSION['bms_saved_editor_copies']);
    return array_values(array_filter($keys, 'is_string'));
}

/**
 * Deletes the signed-in user's server autosave of the post just saved: the
 * record under the autosave_key its editor sent, and, for a Stream Post, the
 * one under its other key. Call it only once the save has succeeded. The key
 * must name that post, by its id ($postId) or its file ($file, as the editor
 * opened it), or, for a new post, as a new post, so a save never deletes
 * another post's autosave. An autosave that can't be deleted is logged: the
 * save it follows is stored all the same.
 *
 * A copy that another editor kept since the one being saved was opened, and
 * that this one was not shown, stays: the editor offers it once the save is
 * done, as written over an older version. The form says which copy it was
 * shown last (autosave_shown_time and autosave_shown_editor); one without, as
 * from before an upgrade, means whatever is there.
 */
function bms_clear_submitted_autosave(string $file = '', int $postId = 0): void
{
    $key = trim(bms_request_text($_POST, 'autosave_key'));
    $names = [$file !== '' ? ':file:' . basename($file) : ':new-stream-post'];
    if ($postId > 0) {
        $names[] = ':post:' . $postId;
    }
    $named = implode('|', array_map(static fn(string $name): string => preg_quote($name, '/'), $names));
    if (preg_match('/^(bonumark-autosave:\/(?:[^\s:"\'<>\\\\]| )*)(?:' . $named . ')$/', $key, $match) !== 1 || !function_exists('bms_delete_autosave')) {
        return;
    }
    try {
        foreach ($names as $name) {
            $there = isset($_POST['autosave_shown_time']) ? bms_get_autosave($match[1] . $name) : null;
            if ($there === null || !bms_autosave_is_unseen($there, bms_request_text($_POST, 'autosave_editor'), bms_request_text($_POST, 'autosave_shown_time'), bms_request_text($_POST, 'autosave_shown_editor'))
                || str_replace(' ', 'T', (string)$there['updated_at']) . 'Z' < bms_request_text($_POST, 'autosave_saved_at')
                || trim(str_replace("\r\n", "\n", (string)$there['markdown'])) === trim(str_replace("\r\n", "\n", bms_request_text($_POST, 'body_markdown')))) {
                bms_delete_autosave($match[1] . $name);
                continue;
            }
            if ($postId > 0) {
                bms_keep_autosave_past_save($there);
            }
        }
    } catch (Throwable $e) {
        bms_log_admin_exception('autosave', $e);
    }
}

/**
 * The address fragment that sends the page loaded after a successful
 * sign-out the code the sign-out form sent, so assets/sign-out.js there
 * deletes the editor's browser copies. Empty when the form sent no code.
 */
function bms_signed_out_fragment(): string
{
    $code = bms_request_text($_POST, 'sign_out_code');
    return preg_match('/^[0-9a-f]{32}$/', $code) === 1 ? '#bonumark-signed-out=' . $code : '';
}

/**
 * True when the visitor reached this site over HTTPS.
 *
 * The web server says so in PHP's HTTPS variable for a connection it took
 * over TLS. Behind a reverse proxy that ends TLS itself, the proxy says so
 * in X-Forwarded-Proto, which is honored only from a proxy listed in
 * config.php's trusted_proxies: from any other address, it is a header the
 * client chose, and is ignored.
 */
function bms_is_https(): bool
{
    return bms_is_https_from(
        (string)($_SERVER['HTTPS'] ?? ''),
        (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''),
        (string)($_SERVER['REMOTE_ADDR'] ?? ''),
        bms_trusted_proxy_ranges(bms_config()['trusted_proxies'] ?? [])
    );
}

/**
 * Whether a request is HTTPS, from PHP's HTTPS variable $https, the
 * X-Forwarded-Proto value $forwardedProto, and the connecting address
 * $remoteAddress. X-Forwarded-Proto counts only when $remoteAddress is in
 * $trustedProxies. When proxies list a protocol each, as in "https, http",
 * the first is the one the visitor used.
 *
 * @param list<array{0:string,1:int}> $trustedProxies From bms_trusted_proxy_ranges().
 */
function bms_is_https_from(string $https, string $forwardedProto, string $remoteAddress, array $trustedProxies): bool
{
    if ($https !== '' && $https !== '0' && $https !== 'off') {
        return true;
    }
    if (trim($forwardedProto) === '' || $trustedProxies === [] || !bms_address_in_ranges(trim($remoteAddress), $trustedProxies)) {
        return false;
    }
    return strtolower(trim(explode(',', $forwardedProto)[0])) === 'https';
}

function bms_session_cookie_path(): string
{
    return bms_cookie_path(bms_cookie_folder());
}

/**
 * The path of a cookie for the install's folder $base: the folder as a
 * browser sends it in its requests, which is what a browser matches a
 * cookie's path against. A browser sends a space as %20, and so each byte
 * of the WHATWG URL standard's path percent-encode set: controls, space,
 * the quotation mark, #, <, >, ?, `, {, } and every byte outside ASCII. A
 * folder of other characters is its own path, so /blog stays /blog/.
 */
function bms_cookie_path(string $base): string
{
    $path = $base !== '' ? rtrim($base, '/') . '/' : '/';
    return (string)preg_replace_callback('/[\x00-\x20"#<>?`{}\x7f-\xff]/', static fn(array $byte): string => sprintf('%%%02X', ord($byte[0])), $path);
}

/** The name of the session cookie of a site in the folder $base, or in the one this site's cookies are for (bms_cookie_folder()). */
function bms_session_cookie_name(?string $base = null): string
{
    $base ??= bms_cookie_folder();
    if ($base === '') {
        return 'bms_session_root';
    }
    return 'bms_session_' . substr(hash('sha256', $base), 0, 16);
}

/**
 * The name of the remembered-device cookie of a site in the folder $folder,
 * or in the one this site's cookies are for (bms_cookie_folder()): the plain
 * name in the site's own folder, and another where Admin is open in another
 * one, so the two are told apart.
 */
function bms_remember_cookie_name(?string $folder = null): string
{
    $folder ??= bms_cookie_folder();
    return 'bms_remember' . ($folder === bms_base_path() ? '' : '_' . substr(hash('sha256', $folder), 0, 16));
}

/**
 * True when the browser says this request came from another site: its
 * Origin names another host, or, without an Origin, Sec-Fetch-Site is
 * cross-site. Only the host is compared, not the scheme, so the answer is
 * the same whether or not bms_is_https() can see the visitor's HTTPS.
 * Sign-in, Likes and mobile sharing all ask this.
 */
function bms_request_is_cross_site(): bool
{
    $origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
    if ($origin === '') {
        return strtolower(trim((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''))) === 'cross-site';
    }
    $host = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
    $parts = parse_url($origin);
    if ($host === '' || !is_array($parts) || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)
        || (string)($parts['host'] ?? '') === '' || isset($parts['path']) || isset($parts['query']) || isset($parts['user'])) {
        return true;
    }
    $originHost = strtolower((string)$parts['host']) . (isset($parts['port']) ? ':' . (int)$parts['port'] : '');
    return !hash_equals($host, $originHost);
}

/**
 * Accept same-site browser requests and browser/OS handoffs with no Origin:
 * the host-only check that sign-in uses (bms_request_is_cross_site()). A
 * form on another site supplies its own Origin or Sec-Fetch-Site.
 */
function bms_request_origin_is_same_site_or_absent(): bool
{
    return !bms_request_is_cross_site();
}

/**
 * True when assets/admin-steps.js sent this step of an export or an import
 * itself, asking with Accept: application/json for the step's result
 * instead of a flash and a redirect. A form sent without JavaScript asks
 * for a page.
 */
function bms_admin_step_wants_json(): bool
{
    return str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');
}

/**
 * Send the headers of a JSON answer: its Content-Type, its Cache-Control
 * unless $cacheControl is '', and Pragma: no-cache for older caches when
 * $pragma is true. The composer and the analytics collector spell the
 * charset UTF-8, as they always have; every other answer says utf-8.
 */
function bms_json_headers(string $cacheControl = 'no-store', bool $pragma = false, string $charset = 'utf-8'): void
{
    header('Content-Type: application/json; charset=' . $charset);
    if ($cacheControl !== '') {
        header('Cache-Control: ' . $cacheControl);
    }
    if ($pragma) {
        header('Pragma: no-cache');
    }
}

/**
 * Answer a step assets/admin-steps.js sent, and stop. $state is what
 * admin-steps.js does next: 'continue' sends the next step, 'ready'
 * downloads the finished export, 'done' opens $payload['url'], where a flash
 * says how it ended, and 'stopped' shows $payload['message'] and offers
 * Continue when $payload['can_continue'] is true.
 */
function bms_admin_step_json(string $state, array $payload = []): never
{
    bms_json_headers('no-store, no-cache, must-revalidate, max-age=0');
    echo json_encode(['state' => $state] + $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/**
 * Start the site's session, or resume the one its cookie names.
 *
 * The site keeps its session cookie itself, whatever PHP's session cookie
 * settings are and whether the host locks them. PHP is given the session
 * ID to use, so it never looks for a cookie of its own, and the cookie PHP
 * would send for the session is taken back: the browser gets only the
 * site's (bms_send_session_cookie()), with the site's name and path, Secure
 * on HTTPS, HttpOnly and SameSite=Lax.
 *
 * The site checks each session the browser's cookie names itself, so it
 * works the same whether PHP's strict mode is on, locked off, or can't be
 * set. While PHP's upload progress is on, the site changes none of PHP's
 * session settings (bms_session_upload_progress_on()): it needs none of
 * them, as it gives PHP the session ID and sends its own cookie.
 *
 * - A new session, or a new ID for the session, gets the site's cookie.
 * - A session the browser's cookie names, which the site made
 *   (bms_session_is_the_sites()), is resumed without a new cookie when the
 *   site sent that session's cookie with the settings it has now
 *   (bms_session_cookie_mark()). One the site sent its cookie for with
 *   other settings, such as before the site had HTTPS, gets the site's
 *   cookie once, in place of the browser's. Sending it on every request
 *   would let the answer to a request sent before a sign-in changed its
 *   session's ID set the old ID again. A session that handed its sign-in to
 *   a remembered device (bms_end_idle_sign_in()) gets none, for the same
 *   reason.
 * - A sign-in the site made before it recorded the cookie it sent, such as
 *   one kept from a build that left the cookie to PHP, gets a new ID, as
 *   signing in does, and the site's cookie in place of the browser's
 *   (bms_renew_earlier_sign_in()). It stays signed in, and a copy of its
 *   earlier cookie no longer signs in.
 * - Any other session the browser's cookie names was not made by the site:
 *   one PHP keeps under an ID a request chose, where strict mode is off or
 *   its session store doesn't check IDs, or where PHP's upload progress
 *   wrote it. It is left (bms_leave_session_the_site_did_not_make()), and
 *   a new, empty session starts under a new ID in its place.
 * - A session the site closed earlier in this request starts again under
 *   the same ID, and the cookie lines the site sent for it earlier in this
 *   request stay.
 * - A session PHP can't start, such as when its session store can't be
 *   read, gets no cookie: the browser keeps the one it has. A warning PHP
 *   prints meanwhile, where the host shows them, goes out with the page,
 *   after the site's headers.
 *
 * Returns what started: 'resumed', the session the browser's cookie named,
 * under a new ID for an earlier sign-in; 'new', a new session; 'active', a
 * session already started in this request; or '' when none could start.
 */
function bms_start_secure_session(): string
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        bms_send_session_no_cache_headers(true);
        return 'active';
    }

    if (!bms_session_upload_progress_on()) {
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        session_name(bms_session_cookie_name());
    }

    $sent = bms_sent_session_id();
    // PHP keeps the ID of a session closed earlier in this request.
    $id = (string)session_id();
    if ($id === '') {
        $id = $sent;
    }
    if ($id === '') {
        $id = bms_new_session_id();
    }
    if (!headers_sent()) {
        session_id($id);
    }
    // PHP sends a cookie of its own for a session it is given the ID of, as
    // it starts it and before it reads it, with its own settings.
    $earlier = bms_session_cookie_lines();
    // What PHP prints as it starts the session, such as a warning where the
    // host shows them, waits in a buffer: printing it would send PHP's
    // cookie with the headers.
    $level = ob_get_level();
    ob_start();
    // With strict mode, PHP starts a new session under a new ID when it has
    // no session of this ID. Without it, PHP starts one under this ID.
    session_start();
    bms_end_session_link_rewriting();
    if (session_status() !== PHP_SESSION_ACTIVE) {
        $started = '';
    } elseif ((string)session_id() !== $sent) {
        bms_send_session_cookie();
        $started = 'new';
    } elseif (bms_session_is_the_sites()) {
        if (!isset($_SESSION['bms_handed_to_device_at']) && ($_SESSION['bms_session_cookie'] ?? null) !== bms_session_cookie_mark()) {
            bms_send_session_cookie(true);
        } else {
            bms_keep_session_cookie_lines($earlier);
        }
        $started = 'resumed';
    } elseif (bms_session_holds_earlier_sign_in()) {
        bms_renew_earlier_sign_in();
        $started = 'resumed';
    } elseif (bms_leave_session_the_site_did_not_make()) {
        $started = 'new';
    } else {
        $started = '';
    }
    if ($started === '' || session_status() !== PHP_SESSION_ACTIVE) {
        bms_keep_session_cookie_lines($earlier);
        $started = '';
    }
    bms_send_session_no_cache_headers();
    // What PHP printed goes into the buffer around this one. With none, this
    // one stays until the page ends, so the request can still send its own
    // headers.
    while (ob_get_level() > max($level, 1)) {
        ob_end_flush();
    }
    if ($level === 0 && ob_get_level() === 1 && ob_get_length() === 0) {
        ob_end_clean();
    }
    return $started;
}

/**
 * Whether PHP's session upload progress, session.upload_progress.enabled,
 * is on. While it is, PHP's current releases refuse every change to a
 * session setting at runtime with an error, and PHP can write a session
 * file for an upload that asks for its progress, under a session ID the
 * request names, before the site's code runs. The site never uses it, and
 * changes no session setting while it is on, on every PHP release.
 */
function bms_session_upload_progress_on(): bool
{
    return filter_var(ini_get('session.upload_progress.enabled'), FILTER_VALIDATE_BOOLEAN);
}

/** A new session ID, as PHP makes them, for a session that has none yet. */
function bms_new_session_id(): string
{
    $created = session_create_id();
    return is_string($created) && $created !== '' ? $created : bin2hex(random_bytes(16));
}

/**
 * Whether the active session is one the site made: it holds the record of
 * the cookie the site sent for it (bms_send_session_cookie()), or the time
 * it handed its sign-in to a remembered device (bms_end_idle_sign_in()).
 * Each is read only as the site writes it, a string and a whole number, so
 * the progress PHP's upload progress keeps in a session never reads as
 * either.
 */
function bms_session_is_the_sites(): bool
{
    return is_string($_SESSION['bms_session_cookie'] ?? null) || is_int($_SESSION['bms_handed_to_device_at'] ?? null);
}

/**
 * Whether the active session holds a sign-in as the site makes one
 * (bms_bind_login_session()): signed in, to an account's number.
 */
function bms_session_holds_earlier_sign_in(): bool
{
    $userId = $_SESSION['bms_user_id'] ?? null;
    return ($_SESSION['bms_logged_in'] ?? null) === true && is_int($userId) && $userId > 0;
}

/**
 * Give the active session, a sign-in the site made before it recorded the
 * cookie it sent (bms_session_holds_earlier_sign_in()), a new ID, as signing
 * in does, and send the site's cookie for it in place of the browser's
 * (bms_send_session_cookie()). The sign-in and all the session holds move to
 * the new ID, so the browser stays signed in, and a copy of its earlier
 * cookie no longer signs in. The session under the earlier ID keeps only the
 * record of the site's cookie: a request already sent on it, before the
 * browser had the new cookie, is not signed in and gets no cookie, so the
 * browser keeps the new one. Where PHP can't change the ID, as after
 * output, the session keeps its ID and gets the site's cookie.
 */
function bms_renew_earlier_sign_in(): void
{
    $data = $_SESSION;
    $_SESSION = ['bms_session_cookie' => bms_session_cookie_mark()];
    // The cookie a build that left it to PHP set at PHP's cookie path is
    // removed too.
    $GLOBALS['bms_session_cookie_replacing'] = true;
    if (!bms_regenerate_session(false, $data)) {
        $_SESSION = $data;
        bms_send_session_cookie(true);
    }
}

/**
 * Leave the active session, which the browser's cookie named but the site
 * didn't make, and start a new, empty one under a new ID in its place, with
 * the site's cookie: nothing from it carries over. A session that holds
 * nothing, as one PHP starts under an ID a request chose, is removed, so it
 * leaves no file. One that holds something, such as another application's
 * on the same server, is left as it was. False when no new session could
 * start, as after output.
 */
function bms_leave_session_the_site_did_not_make(): bool
{
    if ($_SESSION === []) {
        session_destroy();
    } else {
        session_abort();
    }
    $_SESSION = [];
    if (headers_sent()) {
        return false;
    }
    session_id(bms_new_session_id());
    if (!session_start()) {
        $_SESSION = [];
        return false;
    }
    bms_end_session_link_rewriting();
    $_SESSION = [];
    bms_send_session_cookie();
    return true;
}

/**
 * The cookie $name the browser sent, as the text it holds: '' when it sent
 * none, or sent it as a list, as with name[]=value, which PHP reads as an
 * array. The site never sends a cookie of that shape, and reads its own
 * cookies this way, so another shape is one that names nothing.
 */
function bms_cookie_text(string $name): string
{
    return bms_request_text($_COOKIE, $name);
}

/**
 * The field $name of $fields, the request's $_GET, $_POST or $_COOKIE, as
 * the text it holds: $default when the request didn't send it, and '' when
 * it sent it as a list, as with name[]=value, which PHP reads as an array.
 * The site's forms and links never send a list where it reads text, so a
 * list reads as an empty field. A fallback to another field, as $_POST's
 * when $_GET has none, goes in $default.
 */
function bms_request_text(array $fields, string $name, string $default = ''): string
{
    if (!isset($fields[$name])) {
        return $default;
    }
    return is_string($fields[$name]) ? $fields[$name] : '';
}

/**
 * The session ID the browser sent in the site's session cookie, when it is
 * one PHP's session IDs can be: 1 to 256 letters, digits, commas and
 * hyphens. '' when it sent none, or another value.
 */
function bms_sent_session_id(): string
{
    $value = bms_cookie_text(bms_session_cookie_name());
    return preg_match('/^[A-Za-z0-9,-]{1,256}$/D', $value) === 1 ? $value : '';
}

/**
 * Give the active session a new ID, as signing in and every credential
 * change do, and send the site's cookie for it. With $deleteOld false, the
 * old session is kept with what $_SESSION holds now, and the new one starts
 * with $data. False when PHP could not change the ID, such as after output.
 */
function bms_regenerate_session(bool $deleteOld = true, ?array $data = null): bool
{
    if (session_status() !== PHP_SESSION_ACTIVE || headers_sent() || !session_regenerate_id($deleteOld)) {
        return false;
    }
    if ($data !== null) {
        $_SESSION = $data;
    }
    bms_send_session_cookie();
    return true;
}

/**
 * Send the site's own cookie for the active session, in place of every
 * Set-Cookie for the session sent so far in this request, PHP's included.
 * It has the site's name and path, the domain PHP's session.cookie_domain
 * names, if any, Secure on HTTPS, HttpOnly and SameSite=Lax, and no expiry,
 * so it lasts until the browser closes. The session records it
 * (bms_session_cookie_mark()).
 *
 * With $replace, for a session whose cookie the site didn't send, a cookie
 * of the site's name at the path PHP's session.cookie_path names is removed
 * as well, where it is another path: a build that left the cookie to PHP
 * could have set it there. So is it with every session cookie the site
 * sends later in the same request, such as for a new ID or a sign-out
 * (bms_remove_session_cookie()), which take the place of this one, and
 * with every one it sends where a cookie at that path would come first in
 * the browser's requests (bms_session_cookie_other_path_comes_first()).
 */
function bms_send_session_cookie(bool $replace = false): void
{
    if (session_status() !== PHP_SESSION_ACTIVE || headers_sent()) {
        return;
    }
    if ($replace) {
        $GLOBALS['bms_session_cookie_replacing'] = true;
    }
    bms_take_back_session_cookies();
    $otherPath = bms_session_cookie_other_path();
    // The removal comes first, for a client that keeps one cookie a name.
    if ((!empty($GLOBALS['bms_session_cookie_replacing']) || bms_session_cookie_other_path_comes_first()) && $otherPath !== '') {
        header(bms_session_cookie_removal($otherPath), false);
    }
    header('Set-Cookie: ' . bms_session_cookie_name() . '=' . rawurlencode((string)session_id()) . bms_session_cookie_attributes(), false);
    $_SESSION['bms_session_cookie'] = bms_session_cookie_mark();
}

/**
 * Remove the browser's session cookie, as signing out does: the site's
 * cookie, by its name and path, in place of every Set-Cookie for the
 * session sent so far in this request. With $atPhpPath, for a cookie that
 * names no session, a cookie of the site's name at the path PHP's
 * session.cookie_path names is removed too, where it is another path: a
 * build that left the cookie to PHP could have set it there. So is it when
 * the same request sent the site's cookie in place of one the site didn't
 * send (bms_send_session_cookie()), and where a cookie at that path would
 * come first in the browser's requests
 * (bms_session_cookie_other_path_comes_first()).
 */
function bms_remove_session_cookie(bool $atPhpPath = false): void
{
    if (headers_sent()) {
        return;
    }
    bms_take_back_session_cookies();
    header(bms_session_cookie_removal(bms_session_cookie_path()), false);
    $otherPath = bms_session_cookie_other_path();
    if (($atPhpPath || !empty($GLOBALS['bms_session_cookie_replacing']) || bms_session_cookie_other_path_comes_first()) && $otherPath !== '') {
        header(bms_session_cookie_removal($otherPath), false);
    }
}

/**
 * The Set-Cookie line that removes the site's session cookie at $path, as
 * PHP's setcookie() removes a cookie.
 */
function bms_session_cookie_removal(string $path): string
{
    return 'Set-Cookie: ' . bms_session_cookie_name() . '=deleted; expires=Thu, 01 Jan 1970 00:00:01 GMT; Max-Age=0' . bms_session_cookie_attributes($path);
}

/**
 * The settings of the site's session cookie, as they follow its value in a
 * Set-Cookie line: its path, $path or the site's (bms_session_cookie_path()),
 * the domain PHP's session.cookie_domain names, if any, Secure on HTTPS,
 * HttpOnly and SameSite=Lax. A domain with a space, comma or semicolon is
 * left out.
 */
function bms_session_cookie_attributes(string $path = ''): string
{
    $domain = trim((string)ini_get('session.cookie_domain'));
    return '; path=' . ($path !== '' ? $path : bms_session_cookie_path())
        . (preg_match('/^[^\s,;]+$/D', $domain) === 1 ? '; domain=' . $domain : '')
        . (bms_is_https() ? '; secure' : '')
        . '; HttpOnly; SameSite=Lax';
}

/**
 * What a session records about the cookie the site sent for it: the
 * cookie's name and settings. A session that records something else, or
 * nothing, had its cookie set another way, or with other settings, such as
 * before the site had HTTPS.
 */
function bms_session_cookie_mark(): string
{
    return bms_session_cookie_name() . bms_session_cookie_attributes();
}

/**
 * The path PHP's session.cookie_path names, where PHP would have set a
 * session cookie, when it is a path other than the site's. '' when it is
 * the site's path, empty, or not a path a Set-Cookie line can carry.
 */
function bms_session_cookie_other_path(): string
{
    $path = (string)ini_get('session.cookie_path');
    return $path !== bms_session_cookie_path() && preg_match('/^\/[^\s;,]*$/D', $path) === 1 ? $path : '';
}

/**
 * Whether a cookie of the site's name at the path PHP's session.cookie_path
 * names would come before the site's own in the browser's requests: where
 * that path is a longer one within the site's, such as /admin/ for a site
 * at the root. A browser sends the cookie with the longer path first, and
 * PHP reads the first.
 */
function bms_session_cookie_other_path_comes_first(): bool
{
    $otherPath = bms_session_cookie_other_path();
    return $otherPath !== '' && str_starts_with($otherPath, bms_session_cookie_path());
}

/**
 * Take back the Set-Cookie lines sent so far in this request for the site's
 * session cookie and for the cookie of PHP's session name.
 */
function bms_take_back_session_cookies(): void
{
    bms_take_back_cookies([bms_session_cookie_name(), (string)session_name()]);
}

/**
 * The Set-Cookie lines sent so far in this request for the site's session
 * cookie and for the cookie of PHP's session name, in order.
 *
 * @return list<string>
 */
function bms_session_cookie_lines(): array
{
    $names = [bms_session_cookie_name(), (string)session_name()];
    return array_values(array_filter(headers_list(), static fn(string $line): bool => bms_is_cookie_line($line, $names)));
}

/**
 * Keep, of the Set-Cookie lines for the session, only $lines, those sent
 * before PHP started the session: the cookie PHP sent for it as it started,
 * with PHP's own settings, is taken back, and the site's own lines stay.
 *
 * @param list<string> $lines
 */
function bms_keep_session_cookie_lines(array $lines): void
{
    if (headers_sent() || bms_session_cookie_lines() === $lines) {
        return;
    }
    bms_take_back_session_cookies();
    foreach ($lines as $line) {
        header($line, false);
    }
}

/**
 * Whether the header $line is a Set-Cookie line for a cookie of one of the
 * names $names.
 *
 * @param list<string> $names
 */
function bms_is_cookie_line(string $line, array $names): bool
{
    foreach ($names as $name) {
        if ($name !== '' && preg_match('/^Set-Cookie:\s*' . preg_quote($name, '/') . '=/i', $line) === 1) {
            return true;
        }
    }
    return false;
}

/**
 * Take back the Set-Cookie lines sent so far in this request for cookies of
 * the names $names. The request's other cookies are still sent.
 *
 * @param list<string> $names
 */
function bms_take_back_cookies(array $names): void
{
    if (headers_sent()) {
        return;
    }
    $kept = [];
    $taken = false;
    foreach (headers_list() as $line) {
        if (stripos($line, 'Set-Cookie:') !== 0) {
            continue;
        }
        if (bms_is_cookie_line($line, $names)) {
            $taken = true;
            continue;
        }
        $kept[] = $line;
    }
    if (!$taken) {
        return;
    }
    header_remove('Set-Cookie');
    foreach ($kept as $line) {
        header($line, false);
    }
}

/**
 * Send the headers PHP's default session.cache_limiter, nocache, sends when
 * a session starts, in place of the cache headers sent so far, so neither a
 * shared cache nor the browser keeps a page that has a session. They are
 * sent whatever session.cache_limiter the host sets, a value the site
 * cannot change included, each time bms_start_secure_session() starts a
 * session. A session the site finds already started, such as its own when
 * a sign-in starts one again, gets them once ($once). A page that sends
 * headers of its own after this, such as no-store, private, still sends
 * them.
 */
function bms_send_session_no_cache_headers(bool $once = false): void
{
    static $sent = false;
    if (headers_sent() || ($once && $sent)) {
        return;
    }
    $sent = true;
    header('Expires: Thu, 19 Nov 1981 08:52:00 GMT');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
    header_remove('Last-Modified');
}

/**
 * End a session PHP started before the site's code ran, as PHP does on
 * every request when the host turns session.auto_start on. functions.php
 * calls this once, before anything uses a session, so the rest of the
 * request runs as it does with session.auto_start off: a request that uses
 * a session gets the site's own (bms_start_secure_session()), with its
 * name, cookie path, Secure, HttpOnly and SameSite, and its check that the
 * session is one the site made, and a request that doesn't leaves no
 * session file and gets no session cookie.
 *
 * Nothing is saved to PHP's session:
 *
 * - A session PHP made for this request, or one that holds nothing, is
 *   removed with its file.
 * - A session the browser named that holds a sign-in to the site, made in
 *   PHP's session before the site started one of its own, is removed too.
 *   That sign-in ends: the browser signs in again, or its remembered device
 *   signs it back in.
 * - Any other session the browser named, such as one that another
 *   application on the same host keeps, is closed and left as it was. So
 *   is one named by a cookie of the site's own name, where the host gives
 *   PHP's sessions that name: the site resumes it as its own. PHP keeps the
 *   ID of a session it closed, and would resume it under the site's session
 *   name, so a session started and removed at once under a new ID clears
 *   it.
 *
 * The cookie and the cache headers PHP sent for its session
 * (session.cache_limiter) are taken back, and so is the rewriting of links
 * PHP started to carry its session ID (session.use_trans_sid). The
 * browser's own cookie, which another application may use, is left alone.
 */
function bms_end_session_started_by_php(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    $name = session_name();
    $limiter = strtolower(trim((string)session_cache_limiter()));
    $data = is_array($_SESSION ?? null) ? $_SESSION : [];
    $named = bms_request_names_session_id($name, (string)session_id());
    $signedIn = !empty($data['bms_logged_in']) || !empty($data['bms_user_id']);
    // Where the host gives PHP's sessions a cookie name of the site's own,
    // the session the browser named is the site's, and the site resumes it.
    $sites = str_starts_with($name, 'bms_session_');
    if (!$named || (!$sites && ($data === [] || $signedIn))) {
        $_SESSION = [];
        session_destroy();
    } else {
        session_abort();
        $_SESSION = [];
        // Without the headers, no session can start on this request, so the
        // ID PHP kept is never used.
        if (!headers_sent()) {
            $transient = session_create_id();
            session_id(is_string($transient) && $transient !== '' ? $transient : bin2hex(random_bytes(16)));
            if (@session_start()) {
                $_SESSION = [];
                session_destroy();
            }
        }
    }
    $_SESSION = [];
    bms_end_session_link_rewriting();
    if (headers_sent()) {
        return;
    }
    bms_take_back_cookies([$name]);
    bms_take_back_session_cache_headers($limiter);
}

/**
 * Stop the rewriting of the page's links PHP starts when a session starts,
 * to carry the session ID, where the host turns session.use_trans_sid on
 * and session.use_only_cookies off and the site can't change either. The
 * site's session is kept in its cookie alone.
 */
function bms_end_session_link_rewriting(): void
{
    if (filter_var(ini_get('session.use_trans_sid'), FILTER_VALIDATE_BOOLEAN) && !filter_var(ini_get('session.use_only_cookies'), FILTER_VALIDATE_BOOLEAN)) {
        $handlers = ob_list_handlers();
        if (end($handlers) === 'URL-Rewriter') {
            ob_end_flush();
        }
    }
}

/**
 * Whether this request named the session ID $id for the session $name: in
 * its cookie, or, where the host lets PHP take an ID from the URL or a form
 * (session.use_only_cookies off), there.
 */
function bms_request_names_session_id(string $name, string $id): bool
{
    if ($id === '') {
        return false;
    }
    $sent = [$_COOKIE[$name] ?? null];
    if (!filter_var(ini_get('session.use_only_cookies'), FILTER_VALIDATE_BOOLEAN)) {
        $sent[] = $_GET[$name] ?? null;
        $sent[] = $_POST[$name] ?? null;
    }
    foreach ($sent as $value) {
        if (is_string($value) && $value === $id) {
            return true;
        }
    }
    return false;
}

/**
 * Remove the cache headers PHP sent when it started a session with the
 * session.cache_limiter $limiter, each only while it still holds what PHP
 * sent: nocache sends Expires in 1981, Cache-Control: no-store, no-cache,
 * must-revalidate and Pragma: no-cache; private sends Expires in 1981,
 * Cache-Control: private with a max-age and Last-Modified; private_no_expire
 * the same without Expires; public sends Expires and Last-Modified dates
 * and Cache-Control: public with a max-age.
 */
function bms_take_back_session_cache_headers(string $limiter): void
{
    $date = '[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{4} \d{2}:\d{2}:\d{2} GMT';
    $past = 'Thu, 19 Nov 1981 08:52:00 GMT';
    $sent = match ($limiter) {
        'nocache' => ['Expires' => preg_quote($past, '/'), 'Cache-Control' => 'no-store, no-cache, must-revalidate', 'Pragma' => 'no-cache'],
        'private' => ['Expires' => preg_quote($past, '/'), 'Cache-Control' => 'private, max-age=-?\d+', 'Last-Modified' => $date],
        'private_no_expire' => ['Cache-Control' => 'private, max-age=-?\d+', 'Last-Modified' => $date],
        'public' => ['Expires' => $date, 'Cache-Control' => 'public, max-age=-?\d+', 'Last-Modified' => $date],
        default => [],
    };
    $lines = headers_list();
    foreach ($sent as $header => $value) {
        $found = array_values(array_filter($lines, static fn(string $line): bool => stripos($line, $header . ':') === 0));
        if (count($found) === 1 && preg_match('/^' . preg_quote($header, '/') . ':\s*' . $value . '$/i', $found[0]) === 1) {
            header_remove($header);
        }
    }
}

/**
 * Have the page being made load images from this site alone, whatever else
 * sends its headers (bms_send_security_headers()). For the account page,
 * whose own images are all the site's.
 */
function bms_load_images_from_this_site_only(): void
{
    $GLOBALS['bms_images_from_this_site_only'] = true;
}

/**
 * Send the headers every page is sent with. A page also names its own type
 * and character set, unless the answer has named another: a browser takes
 * the header's word over the page's, reads the page by it, and sends its
 * forms back in it. A post and a link card can show an image of any other
 * site, so every page may load one, but for those that
 * bms_load_images_from_this_site_only() names.
 */
function bms_send_security_headers(): void
{
    if (headers_sent()) {
        return;
    }

    if (preg_grep('/^Content-Type:/i', headers_list()) === []) {
        header('Content-Type: text/html; charset=UTF-8');
    }
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: geolocation=(self), microphone=(), camera=()');
    $images = "'self' data: blob:" . (empty($GLOBALS['bms_images_from_this_site_only']) ? ' https: http:' : '');
    header("Content-Security-Policy: default-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'; object-src 'none'; img-src " . $images . "; style-src 'self'; script-src 'self'");
}

/**
 * The network a request comes from, for rate limits. An IPv4 address is used
 * as it is. An IPv6 address counts as its /64 network, because one subscriber
 * usually controls a whole /64. This is the same rule sign-in throttling uses.
 */
function bms_client_network_key(string $ip): string
{
    $ip = trim($ip);
    $packed = $ip !== '' ? @inet_pton($ip) : false;
    if (!is_string($packed)) {
        return $ip !== '' ? $ip : 'unknown';
    }
    if (strlen($packed) === 16) {
        if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            return (string)inet_ntop(substr($packed, 12));
        }
        return (string)inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
    }
    return (string)inet_ntop($packed);
}

/**
 * The address of the client that sent this request. Every rate limit counts
 * requests by it: sign-in, comments, registration, verification resends,
 * password reset, search, the Remote API, Likes, the share target, analytics
 * page views, the setup key, and the ActivityPub inbox.
 *
 * It is REMOTE_ADDR, the address that connected to the web server, unless
 * that address is a reverse proxy listed in config.php's trusted_proxies.
 * Then the client is read from X-Forwarded-For. Returns '' when the address
 * is unknown.
 */
function bms_client_address(): string
{
    return bms_client_address_from(
        (string)($_SERVER['REMOTE_ADDR'] ?? ''),
        (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''),
        bms_trusted_proxy_ranges(bms_config()['trusted_proxies'] ?? [])
    );
}

/**
 * The client address for a connection from $remoteAddress that carried
 * $forwardedFor as X-Forwarded-For.
 *
 * X-Forwarded-For is used only when $remoteAddress is a trusted proxy. Its
 * entries are read from right to left, the order the proxies added them:
 * each trusted proxy is skipped, and the first address that is not one is
 * the client. Entries to the left of it are never used. When the header is
 * missing, or an entry is not an IP address, the last trusted proxy reached
 * stands in for the client.
 *
 * @param list<array{0:string,1:int}> $trustedProxies From bms_trusted_proxy_ranges().
 */
function bms_client_address_from(string $remoteAddress, string $forwardedFor, array $trustedProxies): string
{
    $client = trim($remoteAddress);
    if ($trustedProxies === [] || !bms_address_in_ranges($client, $trustedProxies)) {
        return $client;
    }
    foreach (array_reverse(explode(',', $forwardedFor)) as $entry) {
        $address = bms_forwarded_entry_address($entry);
        if ($address === '') {
            break;
        }
        $client = $address;
        if (!bms_address_in_ranges($address, $trustedProxies)) {
            break;
        }
    }
    return $client;
}

/**
 * The IP address in one X-Forwarded-For entry, or '' when it holds none.
 * A port ("192.0.2.1:443", "[2001:db8::1]:443") is dropped, and an
 * IPv4-mapped IPv6 address is given as IPv4.
 */
function bms_forwarded_entry_address(string $entry): string
{
    $entry = trim($entry);
    if (preg_match('/^\[([0-9A-Fa-f:.]+)\](?::\d{1,5})?$/D', $entry, $match) === 1) {
        $entry = $match[1];
    } elseif (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):\d{1,5}$/D', $entry, $match) === 1) {
        $entry = $match[1];
    }
    $packed = $entry !== '' ? @inet_pton($entry) : false;
    if (!is_string($packed)) {
        return '';
    }
    if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
        $packed = substr($packed, 12);
    }
    return (string)inet_ntop($packed);
}

/**
 * The trusted proxy addresses and CIDR ranges listed in config.php, as
 * [packed network, prefix length] pairs. The setting is a list such as
 * ['192.0.2.10', '10.0.0.0/8', '2001:db8::/32']; a comma-separated string
 * is accepted too. Entries that are not an address or a range are ignored.
 *
 * @return list<array{0:string,1:int}>
 */
function bms_trusted_proxy_ranges(mixed $listed): array
{
    if (is_string($listed)) {
        $listed = preg_split('/[\s,]+/', $listed, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
    $ranges = [];
    foreach (is_array($listed) ? $listed : [] as $entry) {
        if (!is_string($entry)) {
            continue;
        }
        $parts = explode('/', trim($entry), 2);
        $packed = $parts[0] !== '' ? @inet_pton($parts[0]) : false;
        if (!is_string($packed)) {
            continue;
        }
        $maximum = strlen($packed) * 8;
        $bits = $parts[1] ?? (string)$maximum;
        if (!ctype_digit($bits) || (int)$bits > $maximum) {
            continue;
        }
        $ranges[] = [$packed, (int)$bits];
    }
    return $ranges;
}

/**
 * True when $address is inside one of $ranges. An IPv4-mapped IPv6 address
 * also matches the IPv4 ranges.
 *
 * @param list<array{0:string,1:int}> $ranges
 */
function bms_address_in_ranges(string $address, array $ranges): bool
{
    $packed = $address !== '' ? @inet_pton($address) : false;
    if (!is_string($packed)) {
        return false;
    }
    $candidates = [$packed];
    if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
        $candidates[] = substr($packed, 12);
    }
    foreach ($ranges as [$network, $bits]) {
        foreach ($candidates as $candidate) {
            if (strlen($candidate) !== strlen($network)) {
                continue;
            }
            $whole = intdiv($bits, 8);
            if (substr($candidate, 0, $whole) !== substr($network, 0, $whole)) {
                continue;
            }
            $rest = $bits % 8;
            $mask = (0xFF << (8 - $rest)) & 0xFF;
            if ($rest === 0 || (ord($candidate[$whole]) & $mask) === (ord($network[$whole]) & $mask)) {
                return true;
            }
        }
    }
    return false;
}

function bms_request_origin(): string
{
    $scheme = bms_is_https() ? 'https' : 'http';
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    return $host !== '' ? $scheme . '://' . $host : '';
}

/**
 * The URL path of the Bonumark folder for this web request, such as /blog
 * for a site in a subfolder, worked out from where the running script sits
 * in the application folder. It needs no configuration, so it is right
 * before installation, from Admin scripts as well as the front controller.
 * Command-line runs have no request path and get ''.
 */
function bms_request_base_path(): string
{
    if (PHP_SAPI === 'cli') {
        return '';
    }
    return bms_base_path_for_script((string)($_SERVER['SCRIPT_NAME'] ?? ''), (string)($_SERVER['SCRIPT_FILENAME'] ?? ''), dirname(__DIR__, 2));
}

/**
 * The folder part of a script's URL path, given the script's file and the
 * application folder: /blog for /blog/admin/login.php when the file is
 * <application>/admin/login.php.
 */
function bms_base_path_for_script(string $scriptName, string $scriptFile, string $applicationFolder): string
{
    $scriptName = str_replace('\\', '/', $scriptName);
    if (!str_starts_with($scriptName, '/')) {
        return '';
    }
    $base = dirname($scriptName);
    $appRoot = realpath($applicationFolder);
    $scriptPath = $scriptFile !== '' ? realpath($scriptFile) : false;
    if (is_string($appRoot) && is_string($scriptPath)) {
        $appRoot = rtrim(str_replace('\\', '/', $appRoot), '/');
        $scriptPath = str_replace('\\', '/', $scriptPath);
        // For /blog/admin/login.php this is /admin/login.php, so the
        // folder is what comes before it: /blog.
        $relative = str_starts_with($scriptPath, $appRoot . '/') ? substr($scriptPath, strlen($appRoot)) : '';
        if ($relative !== '' && strlen($scriptName) >= strlen($relative)
            && strcasecmp(substr($scriptName, -strlen($relative)), $relative) === 0) {
            $base = substr($scriptName, 0, -strlen($relative));
        }
    }
    $base = trim(str_replace('\\', '/', $base), '/');
    return $base === '' || $base === '.' ? '' : '/' . $base;
}

/**
 * Whether this request is for Home's own address: the site's folder, or
 * index.php in it, with or without its last slash. The folder is taken both
 * as the request gives it and as the site has it configured: behind a proxy
 * that changes the path they differ, and either is Home. So is the domain's
 * root, which reaches a site in a folder only when the server hands it there.
 * Doubled slashes count as one. A query doesn't change the address. When the
 * server gives no path to read, it is Home.
 */
function bms_request_is_home_path(): bool
{
    // A request can name the whole address, as to a proxy; only its path counts.
    $uri = (string)preg_replace('~^[a-z][a-z0-9+.-]*://[^/?#]*~i', '', (string)($_SERVER['REQUEST_URI'] ?? ''));
    $path = substr($uri, 0, strcspn($uri, '?#'));
    if ($path === '') {
        return true;
    }
    $path = (string)preg_replace('#/{2,}#', '/', rawurldecode($path));
    foreach ([bms_request_base_path(), bms_base_path(), ''] as $folder) {
        foreach ([$folder, rawurldecode($folder)] as $written) {
            if (in_array($path, [$written, $written . '/', $written . '/index.php', $written . '/index.php/'], true)) {
                return true;
            }
        }
    }
    return false;
}

function bms_install_base_url_from_request(): string
{
    $origin = bms_request_origin();
    if ($origin === '') {
        return '';
    }
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $dir = rtrim(dirname($script), '/\\');
    if ($dir === '.' || $dir === '/') {
        $dir = '';
    }
    return $origin . $dir;
}

/**
 * Do $work once the answer to this request has gone out, so that how long it
 * takes doesn't show in the answer: where PHP can end a request and go on, as
 * under PHP-FPM and LiteSpeed. Elsewhere it is done now. $work changes neither
 * the answer nor the session, which is stored by then, and what fails in it
 * after the answer is logged.
 */
function bms_after_answer(callable $work): void
{
    $finish = array_values(array_filter(['fastcgi_finish_request', 'litespeed_finish_request'], 'function_exists'))[0] ?? null;
    if ($finish === null) {
        $work();
        return;
    }
    register_shutdown_function(static function () use ($work, $finish): void {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        ignore_user_abort(true);
        $finish();
        try {
            $work();
        } catch (Throwable $e) {
            bms_log_sanitized_exception('after-answer', $e);
        }
    });
}

function bms_redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

/**
 * Go to the installer, for this once: the shipped .htaccess has browsers keep
 * an answer that names no time of its own for five minutes, and Home would
 * lead to the installer after the site is installed.
 */
function bms_redirect_to_installer(): never
{
    header('Cache-Control: no-store');
    bms_redirect(bms_url_path('install.php'));
}

/**
 * The hidden fields that say what a settings form shows in each of its fields
 * as it opens, $shown: a text or a choice, or, for a box, whether it is
 * ticked. A save changes only what differs from this
 * (bms_settings_field_changed()), so a tab left open doesn't put back what
 * another one saved since.
 */
function bms_settings_shown_inputs(array $shown): string
{
    $inputs = '';
    foreach ($shown as $name => $value) {
        $value = is_bool($value) ? ($value ? '1' : '') : (string)$value;
        $inputs .= '<input type="hidden" name="shown[' . htmlspecialchars((string)$name, ENT_QUOTES, 'UTF-8') . ']" value="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '">' . "\n";
    }
    return $inputs;
}

/** Whether the settings form being sent changed its field $name from what it showed. One that doesn't say, as one opened before an upgrade, changes them all. */
function bms_settings_field_changed(string $name): bool
{
    $shown = $_POST['shown'][$name] ?? null;
    return !is_string($shown) || bms_request_text($_POST, $name) !== $shown;
}

/**
 * The number a settings form sent for $key, brought into $min to $max. One
 * that was emptied, or isn't a number, is the setting's default.
 */
function bms_number_setting_from_request(string $key, int $min, int $max): int
{
    $value = trim(bms_request_text($_POST, $key));
    return max($min, min($max, (int)(is_numeric($value) ? $value : bms_default_config()[$key])));
}
