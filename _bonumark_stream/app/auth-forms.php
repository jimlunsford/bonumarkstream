<?php

/**
 * Forms: the session's anti-forgery token, the signed tokens of forms shown
 * without a session, and whether a request came from another site.
 * auth.php loads this file.
 */

require_once __DIR__ . '/auth.php';

/**
 * The session's anti-forgery token. A request without a session has none and
 * gets ''; the forms shown to such a visitor use bms_form_token().
 */
function bms_csrf_token(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return '';
    }
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Refuse a form post that does not carry this session's token.
 *
 * $form names a form that visitors without a session use, such as
 * 'account-login'. For those forms only, a visitor who is not signed in may
 * instead send the signed token bms_form_token() gave the form, from a page
 * on this site: a post the browser says came from another site is refused.
 * A signed-in visitor always needs the session's token.
 */
function bms_verify_csrf(string $form = ''): void
{
    $token = (string)($_POST['csrf_token'] ?? '');
    $sessionToken = session_status() === PHP_SESSION_ACTIVE ? (string)($_SESSION['csrf_token'] ?? '') : '';
    if ($token !== '' && $sessionToken !== '' && hash_equals($sessionToken, $token)) {
        return;
    }
    if ($form !== '' && bms_form_token_is_valid($form, $token) && !bms_request_is_cross_site() && !bms_is_logged_in()) {
        return;
    }
    bms_abort_request('Invalid request token.', 403);
}

/** How long, in seconds, a form shown without a session accepts its token. */
const BMS_FORM_TOKEN_LIFETIME = 7200;

/**
 * The key that signs form tokens, derived from config.php's security_salt
 * (secrets.php), or '' when the salt is missing or too short to keep a token
 * from being forged. The installer writes a 64-character salt.
 */
function bms_form_token_key(): string
{
    return bms_secret_key('form-token');
}

function bms_form_token_signature(string $form, int $issued, string $key): string
{
    return hash_hmac('sha256', $form . "\0" . $issued, $key);
}

/**
 * The anti-forgery token for $form, a form shown to visitors who may have no
 * session: sign-in, registration, and password recovery.
 *
 * A visitor with a session gets the session's token, as every other form
 * does. A visitor without one gets a token signed with the site secret and
 * bound to this form and the time it was issued, which bms_verify_csrf()
 * accepts for BMS_FORM_TOKEN_LIFETIME seconds, so showing the form starts no
 * session. Without a usable security_salt, a session is started instead.
 * Call it before any output.
 */
function bms_form_token(string $form): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        $key = bms_form_token_key();
        if ($key !== '') {
            $issued = time();
            return $issued . '.' . bms_form_token_signature($form, $issued, $key);
        }
        bms_start_secure_session();
    }
    return bms_csrf_token();
}

/** True when $token is a token bms_form_token() issued for $form that has not expired. */
function bms_form_token_is_valid(string $form, string $token): bool
{
    if (preg_match('/^([1-9][0-9]{0,11})\.([a-f0-9]{64})$/D', $token, $match) !== 1) {
        return false;
    }
    $key = bms_form_token_key();
    if ($key === '') {
        return false;
    }
    $issued = (int)$match[1];
    $age = time() - $issued;
    if ($age < -60 || $age > BMS_FORM_TOKEN_LIFETIME) {
        return false;
    }
    return hash_equals(bms_form_token_signature($form, $issued, $key), $match[2]);
}

/**
 * True when the browser says this request came from another site: its
 * Origin names another host, or, without an Origin, Sec-Fetch-Site is
 * cross-site. Only the host is compared, not the scheme, so the answer is
 * the same whether or not bms_is_https() can see the visitor's HTTPS.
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
