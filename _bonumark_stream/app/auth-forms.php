<?php

/**
 * Forms: the session's anti-forgery token and the signed tokens of forms
 * shown without a session. Whether a request came from another site is
 * bms_request_is_cross_site(), in functions-requests.php. auth.php loads
 * this file.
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
 * Refuse a form post whose token bms_csrf_token_is_valid() doesn't take. What
 * the form changes may take as long as the database needs
 * (bms_db_wait_for_change()).
 */
function bms_verify_csrf(string $form = ''): void
{
    if (!bms_csrf_token_is_valid($form)) {
        bms_abort_request('Invalid request token.', 403);
    }
    bms_note_admin_folder();
    bms_db_wait_for_change();
}

/**
 * Whether this form post carries this session's token.
 *
 * $form names a form that visitors without a session use, such as
 * 'account-login'. For those forms only, a visitor who is not signed in may
 * instead send the signed token bms_form_token() gave the form, from a page
 * on this site: a post the browser says came from another site is refused.
 * A signed-in visitor always needs the session's token.
 */
function bms_csrf_token_is_valid(string $form = ''): bool
{
    $token = bms_request_text($_POST, 'csrf_token');
    $sessionToken = session_status() === PHP_SESSION_ACTIVE ? (string)($_SESSION['csrf_token'] ?? '') : '';
    if ($token !== '' && $sessionToken !== '' && hash_equals($sessionToken, $token)) {
        return true;
    }
    return $form !== '' && bms_form_token_is_valid($form, $token) && !bms_request_is_cross_site() && !bms_is_logged_in();
}

/** The form field that names the account a page was opened by (bms_refuse_page_of_another_account()). */
function bms_form_account_input(): string
{
    return '<input type="hidden" name="form_account" value="' . (int)bms_current_user_id() . '">';
}

/**
 * End a request of a page that another account opened in this browser than the
 * one that is signed in now: what was written there is neither posted, saved
 * nor kept as this one's. The page's form and scripts name its account
 * (form_account); a page from before an upgrade doesn't. The answer says who is
 * signed in, and the words stay on the page.
 */
function bms_refuse_page_of_another_account(): void
{
    $account = bms_request_text($_POST, 'form_account', bms_request_text($_GET, 'form_account'));
    if ($account === '' || $account === (string)bms_current_user_id()) {
        return;
    }
    $name = (string)(bms_current_user()['username'] ?? '');
    $message = 'This browser is signed in as “' . $name . '” now. Another account opened this page, so nothing was posted or saved. What you typed is still here. To go on, sign in again in another tab as the account that wrote it.';
    if (str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html')) {
        // A form sent without its script: the page is left.
        bms_abort_request(str_replace('is still here', 'is still there when you go back', $message), 403);
    }
    http_response_code(403);
    bms_json_headers();
    echo json_encode(['ok' => false, 'signed_in_as' => $name, 'message' => $message], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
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
