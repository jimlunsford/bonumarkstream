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

function bms_get_flash(): array
{
    $messages = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $messages;
}

/**
 * Note that the server saved a post the editor may have kept a browser copy
 * of. When autosave fails, the editor keeps a full copy of the post in the
 * browser's localStorage under its autosave key. Once the post is saved, the
 * next Admin page names that key, and assets/admin.js deletes the copy. The
 * key is noted with the older key the same editor screen used.
 */
function bms_note_saved_editor_copy(string $key): void
{
    $key = trim($key);
    if (session_status() !== PHP_SESSION_ACTIVE || preg_match('/^bonumark-autosave:[^\s"\'<>\\\\]{1,300}$/', $key) !== 1) {
        return;
    }
    $keys = is_array($_SESSION['bms_saved_editor_copies'] ?? null) ? $_SESSION['bms_saved_editor_copies'] : [];
    $keys[] = $key;
    if (preg_match('/^(bonumark-autosave:.+?):(?:file:.+|new-stream-post)$/', $key, $older) === 1) {
        $keys[] = $older[1];
    }
    $_SESSION['bms_saved_editor_copies'] = array_slice(array_values(array_unique(array_filter($keys, 'is_string'))), -20);
}

/** The editor copies noted since the last Admin page, which are then forgotten. */
function bms_take_saved_editor_copies(): array
{
    $keys = is_array($_SESSION['bms_saved_editor_copies'] ?? null) ? $_SESSION['bms_saved_editor_copies'] : [];
    unset($_SESSION['bms_saved_editor_copies']);
    return array_values(array_filter($keys, 'is_string'));
}

/**
 * Deletes the signed-in user's server autosave of the post just saved: the
 * record under the autosave_key its editor sent. Call it only once the save
 * has succeeded. The key must name that post, by its file ($file, as the
 * editor opened it) or, for a new post, as a new post, so a save never
 * deletes another post's autosave.
 */
function bms_clear_submitted_autosave(string $file = ''): void
{
    $key = trim((string)($_POST['autosave_key'] ?? ''));
    $names = $file !== '' ? ':file:' . basename($file) : ':new-stream-post';
    if (preg_match('/^bonumark-autosave:\/[^\s:"\'<>\\\\]*' . preg_quote($names, '/') . '$/', $key) !== 1 || !function_exists('bms_delete_autosave')) {
        return;
    }
    bms_delete_autosave($key);
}

/**
 * The address fragment that sends the page loaded after a successful
 * sign-out the code the sign-out form sent, so assets/sign-out.js there
 * deletes the editor's browser copies. Empty when the form sent no code.
 */
function bms_signed_out_fragment(): string
{
    $code = (string)($_POST['sign_out_code'] ?? '');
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
    return bms_cookie_path(bms_base_path());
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

function bms_session_cookie_name(): string
{
    $base = bms_base_path();
    if ($base === '') {
        return 'bms_session_root';
    }
    return 'bms_session_' . substr(hash('sha256', $base), 0, 16);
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

function bms_start_secure_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        bms_send_session_no_cache_headers(true);
        return;
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');

    $secure = bms_is_https();
    session_name(bms_session_cookie_name());
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => bms_session_cookie_path(),
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
    bms_send_session_no_cache_headers();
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
 * name, cookie path, Secure, HttpOnly, SameSite and strict mode, and a
 * request that doesn't leaves no session file and gets no session cookie.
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
    if (filter_var(ini_get('session.use_trans_sid'), FILTER_VALIDATE_BOOLEAN) && !filter_var(ini_get('session.use_only_cookies'), FILTER_VALIDATE_BOOLEAN)) {
        $handlers = ob_list_handlers();
        if (end($handlers) === 'URL-Rewriter') {
            ob_end_flush();
        }
    }
    if (headers_sent()) {
        return;
    }
    $kept = [];
    foreach (headers_list() as $line) {
        if (stripos($line, 'Set-Cookie:') === 0 && preg_match('/^Set-Cookie:\s*' . preg_quote($name, '/') . '=/i', $line) !== 1) {
            $kept[] = $line;
        }
    }
    header_remove('Set-Cookie');
    foreach ($kept as $line) {
        header($line, false);
    }
    bms_take_back_session_cache_headers($limiter);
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

function bms_send_security_headers(): void
{
    if (headers_sent()) {
        return;
    }

    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: geolocation=(self), microphone=(), camera=()');
    header("Content-Security-Policy: default-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'; object-src 'none'; img-src 'self' data: blob: https: http:; style-src 'self'; script-src 'self'");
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

function bms_redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}
