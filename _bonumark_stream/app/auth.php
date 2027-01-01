<?php
/**
 * Signing in: resuming the session, the signed-in user and their session,
 * roles and what each may do, and signing in and out.
 *
 * Users, remembered sign-ins, the sign-in limit, Admin's changes to
 * accounts, a member's changes to their own account, and form tokens are
 * in the auth-*.php files, by topic. This file loads them first, so they
 * are all defined before anything else runs, as when they were all in
 * this file.
 */
// First, so that a page waits while an upgrade puts its files in place.
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/auth-users.php';
require_once __DIR__ . '/auth-remember.php';
require_once __DIR__ . '/auth-login-throttle.php';
require_once __DIR__ . '/auth-user-admin.php';
require_once __DIR__ . '/auth-account.php';
require_once __DIR__ . '/auth-forms.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/secrets.php';
require_once __DIR__ . '/server-rules.php';
require_once __DIR__ . '/throttle.php';

if (!defined('BMS_STATELESS_PROTOCOL_REQUEST') || BMS_STATELESS_PROTOCOL_REQUEST !== true) {
    bms_resume_session();
}
bms_send_security_headers();

/**
 * Resume this visitor's session when they have one, and start none otherwise.
 *
 * A request that carries the session cookie, or the remembered-device cookie
 * that signs a returning visitor back in, resumes its session as before.
 * Any other request starts no session and sets no cookie, so an anonymous
 * page view leaves nothing behind. A session starts when a visitor signs in
 * or registers (bms_attempt_login()); forms shown to a visitor without one
 * carry a signed token instead (bms_form_token()).
 *
 * A resumed session's sign-in ends when the session has been idle longer
 * than a sign-in lasts (bms_end_idle_sign_in()).
 *
 * A cookie that matches nothing leaves nothing behind either. When the
 * session cookie names no session the site made, or only the
 * remembered-device cookie came, a new session starts
 * (bms_start_secure_session()). It is kept when the remembered-device
 * cookie names a device that can sign this browser back in, which it does
 * when the page asks who is signed in (bms_restore_remembered_login()).
 * Otherwise it is removed with the cookie the site was about to send for it
 * (bms_discard_new_session()), so the request leaves no session file and
 * sets no new session cookie. A remembered-device cookie that matches no
 * device is removed, as before. One from just before another page renewed
 * the device stays (bms_remembered_device_went_to_another()).
 *
 * A request without a session still gets the no-cache headers PHP sends for
 * a session: pages differ for signed-in visitors, and a page's form token
 * expires, so neither may be kept by a cache
 * (bms_send_session_no_cache_headers()). A session PHP started before the
 * site's code ran, as with session.auto_start, has already ended by then
 * (bms_end_session_started_by_php()), so this works as it does without one.
 */
function bms_resume_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        bms_send_session_no_cache_headers(true);
        return;
    }
    $sessionCookie = bms_cookie_text(bms_session_cookie_name());
    $rememberCookie = bms_cookie_text(bms_remember_cookie_name());
    if ($sessionCookie === '' && $rememberCookie === '') {
        bms_send_session_no_cache_headers();
        return;
    }
    $started = bms_start_secure_session();
    if ($started === '' || session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    // The session the cookie names is resumed when the site made it, and a
    // new one starts under a new ID otherwise.
    if ($started === 'resumed') {
        bms_end_idle_sign_in();
        return;
    }
    if ($rememberCookie !== '' && bms_is_installed() && bms_remember_cookie_names_device()) {
        bms_session_started_for_device(true);
        bms_end_idle_sign_in();
        return;
    }
    bms_discard_new_session();
}

/**
 * Whether this request started its session, a new and empty one, only for
 * the remembered device to sign the browser back in with
 * (bms_resume_session(), bms_end_idle_sign_in()). $set records it.
 */
function bms_session_started_for_device(?bool $set = null): bool
{
    static $started = false;
    if ($set !== null) {
        $started = $set;
    }
    return $started && session_status() === PHP_SESSION_ACTIVE;
}

/**
 * Remove the new session this request started for a cookie that matched
 * nothing: the session PHP created for it, and the cookie the site was
 * about to send for it. The browser's own session cookie, which names no
 * session, is deleted, so it stops sending it, at the site's path and at
 * the path PHP's session.cookie_path names, where a build that left the
 * cookie to PHP could have set it (bms_remove_session_cookie()). It stays
 * when another page of this browser has the remembered device
 * (bms_remembered_device_went_to_another()): the browser may have that
 * page's session by now, in a cookie of the same name. The
 * request's other cookies, such as the removal of a remembered-device
 * cookie that matched no device, are still sent. A later sign-in on this
 * request starts a session of its own.
 */
function bms_discard_new_session(): void
{
    $_SESSION = [];
    session_destroy();
    if (headers_sent()) {
        return;
    }
    bms_take_back_session_cookies();
    if (bms_cookie_text(bms_session_cookie_name()) !== '' && !bms_remembered_device_went_to_another()) {
        bms_remove_session_cookie(true);
    }
}

/**
 * Do $work with the session let go, so that the browser's other requests
 * don't wait for it, take the session up again, and return what $work
 * returned. $work can read the session as it was, and changes nothing in it.
 * When the browser signed out meanwhile, or in as another account, this
 * request ends as one sent after that does.
 */
function bms_without_session(callable $work): mixed
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return $work();
    }
    $user = bms_current_user_id();
    session_write_close();
    try {
        return $work();
    } finally {
        $started = '';
        for ($try = 0; $try < 3 && $started === ''; $try++) {
            usleep($try * 100000);
            $started = bms_start_secure_session();
        }
        if ($started === 'new') {
            // The session ended meanwhile. The browser has another cookie by
            // now, or none, and keeps it.
            $_SESSION = [];
            session_destroy();
            bms_take_back_session_cookies();
        }
        if ($started === 'new' || ($started !== '' && bms_current_user_id() !== $user)) {
            bms_redirect(bms_login_url_for_request());
        }
    }
}

/**
 * How long a sign-in lasts without a request, in seconds: PHP's
 * session.gc_maxlifetime as the host sets it, read on every request, 1440
 * seconds (24 minutes) unless the host changes it. A value below 1 reads as
 * 1440. PHP's session cleanup removes a session idle that long where it
 * runs; bms_end_idle_sign_in() ends its sign-in on every host.
 */
function bms_sign_in_idle_seconds(): int
{
    $seconds = (int)ini_get('session.gc_maxlifetime');
    return $seconds >= 1 ? $seconds : 1440;
}

/** Whether this session holds a sign-in, as bms_clear_login_session() removes it. */
function bms_session_holds_sign_in(): bool
{
    return !empty($_SESSION['bms_logged_in']) || !empty($_SESSION['bms_user_id']);
}

/**
 * End this session's sign-in when no request has used the session for
 * longer than bms_sign_in_idle_seconds(), then note this request as the
 * session's latest. Every request that carries the session counts: a page,
 * the editor's autosave, and the check every Admin page and the composer
 * send every 30 seconds. A session signed in before sessions kept the time
 * counts from its next request.
 *
 * The sign-in ends as a sign-out does (bms_logout()), except that a
 * remembered device is kept: a browser that has one is given a new, empty
 * session, and the device signs it back in as it does when PHP has removed
 * an idle session (bms_restore_remembered_login()). The old session keeps
 * only the time it was handed over, so a request already sent on it does not
 * use the device's earlier cookie. A browser without one has its session
 * removed and its session cookie deleted.
 */
function bms_end_idle_sign_in(): void
{
    $now = time();
    $latest = $_SESSION['bms_active_at'] ?? null;
    if (bms_session_holds_sign_in() && is_int($latest) && $now - $latest > bms_sign_in_idle_seconds()) {
        bms_clear_session_work();
        if (bms_remember_login_enabled() && bms_cookie_text(bms_remember_cookie_name()) !== '') {
            $_SESSION = ['bms_handed_to_device_at' => $now];
            if (bms_regenerate_session(false, [])) {
                bms_session_started_for_device(true);
            } else {
                // PHP couldn't give the browser a new session, as after
                // output: this one is emptied instead.
                $_SESSION = [];
            }
        } else {
            $_SESSION = [];
            bms_delete_session_cookie();
            session_destroy();
        }
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['bms_active_at'] = $now;
    }
}

/**
 * Whether this session handed its sign-in to a remembered device less than
 * a minute ago (bms_end_idle_sign_in()). A request sent on it before the
 * browser had the new session, such as the autosave the editor sends while
 * the request that ended the sign-in is answered, is not signed in, and does
 * not use the device's earlier cookie: that would read as a copied cookie
 * and forget the device.
 */
function bms_session_handed_to_device(): bool
{
    $handedAt = $_SESSION['bms_handed_to_device_at'] ?? null;
    return is_int($handedAt) && time() - $handedAt <= 60;
}

/**
 * Clear what belongs to this session alone before it ends: an import
 * preview and the files it staged, and an unfinished export, which can hold
 * a private database copy. Signing out never fails; the temporary file
 * sweep removes what stays behind. What the composer keeps belongs to the
 * account: a text that is still in the session is put with it first
 * (bms_composer_take_over_session()).
 */
function bms_clear_session_work(): void
{
    bms_keep_session_texts((int)($_SESSION['bms_user_id'] ?? 0));
    if (!empty($_SESSION['bms_import_preview'])) {
        try {
            require_once __DIR__ . '/importers.php';
            bms_import_clear_preview();
        } catch (Throwable $e) {
            error_log('Bonumark Stream could not clear the import preview at sign-out: ' . $e->getMessage());
        }
    }
    if (!empty($_SESSION['bms_export_job'])) {
        try {
            require_once __DIR__ . '/export-builder.php';
            bms_export_job_clear();
        } catch (Throwable $e) {
            error_log('Bonumark Stream could not remove the unfinished export at sign-out: ' . $e->getMessage());
        }
    }
}

/** Put the texts and shares that the composer left in this session with the account $userId, whose they are. */
function bms_keep_session_texts(int $userId): void
{
    if ($userId > 0 && (!empty($_SESSION['bms_composer_recovery']) || !empty($_SESSION['bms_share_target_pending']))) {
        require_once __DIR__ . '/composer.php';
        bms_composer_take_over_session($userId);
    }
}

/**
 * Delete this browser's session cookie, as signing out does: the site's
 * cookie, by its name and path, whatever PHP's session cookie settings are
 * (bms_remove_session_cookie()).
 */
function bms_delete_session_cookie(): void
{
    bms_remove_session_cookie();
}

/** End this session's sign-in. What waits in it stays, with whose session it was, for the next sign-in (bms_bind_login_session()). */
function bms_clear_login_session(): void
{
    if ((int)($_SESSION['bms_user_id'] ?? 0) > 0) {
        $_SESSION['bms_session_was_of'] = (int)$_SESSION['bms_user_id'];
    }
    unset($_SESSION['bms_logged_in'], $_SESSION['bms_user_id'], $_SESSION['bms_session_version'], $_SESSION['bms_signed_in_at'], $_SESSION['bms_install']);
}

/**
 * This install's fingerprint, which a session signed in here carries: an
 * HMAC-SHA256 of the table prefix, keyed with a key derived from the
 * security salt (secrets.php). Two installs that share PHP's session store,
 * such as two sites on one hosting account, differ in their salt or their
 * prefix, so a session signed in on one is not signed in on the other.
 * Without a usable salt it depends on the prefix alone.
 */
function bms_session_install_fingerprint(): string
{
    return hash_hmac('sha256', bms_table_prefix(), bms_secret_key('session-install'));
}

/**
 * End this session's sign-in when it was not made on this install: it
 * carries no install fingerprint, as a session signed in before sessions
 * carried one, or another install's. Only the sign-in ends; the rest of the
 * session stays, and a remembered device can sign this browser back in.
 */
function bms_end_sign_in_of_another_install(): void
{
    if (empty($_SESSION['bms_logged_in']) && empty($_SESSION['bms_user_id'])) {
        return;
    }
    $fingerprint = $_SESSION['bms_install'] ?? null;
    if (!is_string($fingerprint) || !hash_equals(bms_session_install_fingerprint(), $fingerprint)) {
        bms_clear_login_session();
    }
}

/**
 * Give this session a new form token. Signing in and moving a session to an
 * account's new credentials do, so a token the session held before, or one
 * set in it from elsewhere, is not accepted afterwards.
 */
function bms_renew_csrf_token(): void
{
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

/**
 * The account's credential generation. It starts at 1 and changes whenever a
 * password is changed or reset, or the owner signs out other devices. Before
 * the migration that adds it, every account reads as 1.
 */
function bms_user_session_version(array $user): int
{
    return max(1, (int)($user['session_version'] ?? 1));
}

/**
 * Sign this session in as $user. $signedInAt is when the sign-in happened
 * (bms_session_signed_in_at()): now, unless a remembered device resumes the
 * sign-in it was remembered with (bms_restore_remembered_login()). A notice
 * that waits for the next page is for the account it was made for: when the
 * session was another's, it goes, and so do the names of that account's
 * editor copies. Its texts go to that account.
 */
function bms_bind_login_session(array $user, ?int $signedInAt = null): void
{
    $before = (int)($_SESSION['bms_user_id'] ?? $_SESSION['bms_session_was_of'] ?? 0);
    if ($before > 0 && $before !== (int)$user['id']) {
        bms_keep_session_texts($before);
        unset($_SESSION['flash'], $_SESSION['bms_account_notice'], $_SESSION['bms_saved_editor_copies'], $_SESSION['bms_composer_recovery'], $_SESSION['bms_share_target_pending']);
    }
    unset($_SESSION['bms_session_was_of']);
    $_SESSION['bms_logged_in'] = true;
    $_SESSION['bms_user_id'] = (int)$user['id'];
    $_SESSION['bms_session_version'] = bms_user_session_version($user);
    $_SESSION['bms_signed_in_at'] = $signedInAt ?? time();
    $_SESSION['bms_install'] = bms_session_install_fingerprint();
    $_SESSION['bms_active_at'] = time();
    bms_renew_csrf_token();
}

/**
 * When this session signed in, as a Unix time: when its account's password
 * was checked, or, for a remembered device that signed back in, when the
 * device was remembered. 0 when it is not known, as for a session that
 * signed in before sessions kept the time. A share sent while signed out
 * opens only in a session that signed in after it was sent
 * (bms_share_target_take_held()).
 */
function bms_session_signed_in_at(): int
{
    return max(0, (int)($_SESSION['bms_signed_in_at'] ?? 0));
}

/**
 * When the remembered device of $row, a remember_tokens row, signed in: when
 * it was remembered, as a Unix time. 0 when that is not known, or reads as
 * later than now, as a time an earlier version wrote in the database
 * server's own time zone can.
 */
function bms_remembered_signed_in_at(array $row): int
{
    $created = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string)($row['created_at'] ?? ''), new DateTimeZone('UTC'));
    if ($created === false) {
        return 0;
    }
    $time = $created->getTimestamp();
    return $time > time() ? 0 : $time;
}

function bms_session_version_matches(array $user): bool
{
    if (!isset($_SESSION) || !is_array($_SESSION)) {
        return false;
    }
    $expected = bms_user_session_version($user);
    if (!array_key_exists('bms_session_version', $_SESSION)) {
        // A session signed in before sessions carried a version stays valid
        // only while the account is still on its first credential generation.
        if ($expected !== 1) {
            return false;
        }
        $_SESSION['bms_session_version'] = 1;
        return true;
    }
    return (int)$_SESSION['bms_session_version'] === $expected;
}

/**
 * The signed-in account for this session, or null. A session signed in on
 * another install, or before sessions carried this install's fingerprint,
 * is signed out first, and a remembered device can sign it back in. A
 * session whose account is no longer active, or whose credentials changed
 * after it signed in, is signed out here and its remembered-device token is
 * revoked.
 */
function bms_session_user(): ?array
{
    bms_end_sign_in_of_another_install();
    bms_restore_remembered_login();
    $sessionId = $_SESSION['bms_user_id'] ?? null;
    if (empty($_SESSION['bms_logged_in']) || !is_numeric($sessionId) || (int)$sessionId < 1) {
        return null;
    }
    $user = bms_find_user_by_id((int)$sessionId);
    if ($user && bms_session_version_matches($user)) {
        return $user;
    }
    bms_clear_login_session();
    bms_revoke_current_remember_token();
    return null;
}

function bms_current_user(): array
{
    return bms_session_user() ?? bms_guest_user();
}

/**
 * Move an account to a new credential generation. Every session signed in
 * under the old generation is rejected on its next request. Returns the new
 * value, or null when the database has not been migrated yet.
 */
function bms_bump_user_session_version(int $userId, ?int $checkedVersion = null): ?int
{
    if ($userId < 1 || !bms_users_has_column('session_version')) {
        return null;
    }
    $pdo = bms_db();
    // A change this session asked for moves the account on only from the
    // generation the request was checked against: when another change has
    // moved it since, nothing changes (bms_hold_to_checked_generation()).
    $sql = 'UPDATE ' . bms_table('users') . ' SET session_version = session_version + 1 WHERE id = :id';
    $params = ['id' => $userId];
    if ($checkedVersion !== null) {
        $sql .= ' AND session_version = :checked_version';
        $params['checked_version'] = $checkedVersion;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    if ($checkedVersion !== null) {
        bms_hold_to_checked_generation($stmt->rowCount());
    }
    $stmt = $pdo->prepare('SELECT session_version FROM ' . bms_table('users') . ' WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $userId]);
    $version = $stmt->fetchColumn();
    return $version === false ? null : max(1, (int)$version);
}

/**
 * What a credential change answers when another change to the account
 * landed after this request was checked, and before it was stored.
 */
function bms_account_changed_meanwhile_message(): string
{
    return 'Your account could not be updated. Sign in again and retry.';
}

/**
 * Thrown when another change to the account landed after a credential
 * change was checked, and before it was stored: the change ends, and
 * answers bms_account_changed_meanwhile_message().
 */
final class BmsAccountChangedMeanwhile extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(bms_account_changed_meanwhile_message());
    }
}

/**
 * Go on with a credential change only when its write, held to the
 * generation the request was checked against (WHERE id = :id AND
 * session_version = :checked), changed the one row. Otherwise another
 * change came first: the change ends, its transaction rolls back, and it
 * asks to sign in again. So when two changes to an account meet, the one
 * that started first applies.
 */
function bms_hold_to_checked_generation(int $changedRows): void
{
    if ($changedRows !== 1) {
        throw new BmsAccountChangedMeanwhile();
    }
}

/**
 * The generation a credential change is checked against: the account's as
 * this request read it, or null before the session-binding migration has
 * run, when a change holds to none.
 */
function bms_checked_generation(array $user): ?int
{
    return bms_users_has_column('session_version') ? bms_user_session_version($user) : null;
}

/**
 * Keep the session that made a credential change signed in under the new
 * generation. Its session ID and its form token are replaced, so an older
 * copy of this session's cookie is signed out as well, and a form shown
 * before the change is refused. Where PHP can't give the session a new ID,
 * as after output, the change stands and the session ends instead
 * (bms_end_session_under_its_id()): this browser signs in again.
 */
function bms_rebind_current_session(int $userId, ?int $version): void
{
    if ($version === null || empty($_SESSION['bms_logged_in']) || (int)($_SESSION['bms_user_id'] ?? 0) !== $userId) {
        return;
    }
    if (!bms_regenerate_session()) {
        bms_end_session_under_its_id();
        return;
    }
    $_SESSION['bms_session_version'] = $version;
    bms_renew_csrf_token();
}

/**
 * End the active session where PHP could not give it a new ID, as after
 * output, so it keeps nothing under the ID it had: a sign-in, a remembered
 * device's return and a credential change call it in place of keeping the
 * session. What belongs to the session alone is cleared, the session is
 * destroyed, and its cookie is removed where headers can still be sent.
 * Every copy of its cookie, and an ID this browser was given by someone
 * else, then names no session, and the browser signs in again.
 */
function bms_end_session_under_its_id(): void
{
    bms_clear_session_work();
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
    bms_remove_session_cookie();
}

/**
 * Sign out every other session and remembered device of the current account,
 * stop its unused password reset links from working, and cancel an email
 * change waiting for confirmation. This browser stays signed in. When it was
 * remembered, it stays remembered under a new cookie, so a copy of its
 * earlier cookie no longer signs in.
 */
function bms_sign_out_other_devices(): void
{
    $user = bms_current_user();
    $userId = (int)($user['id'] ?? 0);
    if ($userId < 1) {
        throw new RuntimeException('Sign in before signing out other devices.');
    }
    if (!bms_users_has_column('session_version')) {
        throw new RuntimeException('Signing out other devices is available after the pending database upgrade completes.');
    }

    $pdo = bms_db();
    $startedTransaction = !$pdo->inTransaction() && $pdo->beginTransaction();
    try {
        // The account row first, as every credential change does: a sign-in
        // that would remember a device waits for it (bms_create_remember_token()).
        // It moves on only from the generation this session was read on.
        $version = bms_bump_user_session_version($userId, bms_checked_generation($user));
        $cookie = bms_remember_renew_devices($userId);
        bms_retire_password_reset_links($userId);
        bms_cancel_pending_email_change($userId);
        if ($startedTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($startedTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    bms_remember_finish_renewal($userId, $cookie);
    bms_rebind_current_session($userId, $version);
}

function bms_roles(): array
{
    return [
        'admin' => 'Admin',
        'commenter' => 'Commenter',
    ];
}

function bms_normalize_role(string $role): string
{
    $role = strtolower(trim($role));
    return $role === 'admin' ? 'admin' : 'commenter';
}

function bms_role_label(string $role): string
{
    $roles = bms_roles();
    $role = bms_normalize_role($role);
    return $roles[$role] ?? 'Commenter';
}

function bms_user_status_options(): array
{
    return [
        'active' => 'Active',
        'pending' => 'Pending',
        'inactive' => 'Inactive',
    ];
}

function bms_normalize_user_status(string $status): string
{
    $status = strtolower(trim($status));
    return array_key_exists($status, bms_user_status_options()) ? $status : 'active';
}

function bms_user_status_label(string $status): string
{
    $options = bms_user_status_options();
    $status = bms_normalize_user_status($status);
    return $options[$status] ?? 'Active';
}

/**
 * Pending accounts: those waiting for email verification, whose
 * email_verified_at is NULL, and those waiting for an admin's approval.
 * email_verified_at is a DATETIME, so it is compared only with NULL.
 */
function bms_user_pending_counts(): array
{
    try {
        $sql = "SELECT
            SUM(CASE WHEN status = 'pending' AND email_verified_at IS NULL THEN 1 ELSE 0 END) AS pending_verification,
            SUM(CASE WHEN status = 'pending' AND email_verified_at IS NOT NULL THEN 1 ELSE 0 END) AS pending_approval
            FROM " . bms_table('users');
        $stmt = bms_db()->query($sql);
        $row = $stmt->fetch();
        return [
            'pending_verification' => (int)($row['pending_verification'] ?? 0),
            'pending_approval' => (int)($row['pending_approval'] ?? 0),
        ];
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_user_pending_counts', $e);
        return ['pending_verification' => 0, 'pending_approval' => 0];
    }
}

function bms_user_pending_reason(array $user): string
{
    if ((string)($user['status'] ?? 'active') !== 'pending') {
        return '';
    }
    return trim((string)($user['email_verified_at'] ?? '')) === '' ? 'Email verification' : 'Admin approval';
}

function bms_current_user_can(string $capability, ?array $subject = null): bool
{
    $user = bms_current_user();
    if ((int)($user['id'] ?? 0) < 1 || (string)($user['status'] ?? '') !== 'active') {
        return false;
    }

    $role = bms_normalize_role((string)($user['role'] ?? 'commenter'));
    if ($role === 'admin') {
        return true;
    }

    if ($role === 'commenter') {
        return in_array($capability, ['comment', 'edit_profile'], true);
    }

    return false;
}

/**
 * What each Admin screen and action needs, by its file name in admin/: a
 * capability (bms_current_user_can()); 'signed_in' for any signed-in
 * account; or 'visitor' for a file anyone may open, which checks access
 * itself and never calls bms_require_login(). bms_require_login() refuses
 * a file this map does not list, so a new Admin file must be listed here.
 * Files whose names start with _ are parts of other screens, never opened
 * themselves, and are not listed.
 */
function bms_admin_route_capability(string $script): ?string
{
    return match ($script) {
        'login.php', 'stream-like.php', 'stream-composer.php' => 'visitor',
        'logout.php' => 'signed_in',
        'index.php', 'welcome.php', 'help.php', 'user.php' => 'view_admin',
        'content.php', 'new.php', 'edit.php', 'preview.php', 'preview-current.php', 'quick-edit.php', 'stream-quick-edit.php', 'stream-trash.php', 'delete.php', 'restore.php', 'delete-permanent.php' => 'edit_content',
        'share-target.php' => 'publish_content',
        'publish.php', 'unpublish.php', 'pin.php', 'send-to-followers.php' => 'publish_content',
        'pages.php', 'page-new.php', 'page-edit.php', 'page-delete.php', 'page-publish.php', 'page-unpublish.php', 'page-restore.php', 'page-delete-permanent.php' => 'manage_pages',
        'quick-post.php' => 'edit_content',
        'places.php', 'place-edit.php', 'place-delete.php', 'places-nearby.php', 'places-save.php' => 'edit_content',
        'scheduled-runner.php' => 'publish_content',
        'link-preview.php' => 'edit_content',
        'autosave.php' => 'edit_content',
        'media.php', 'media-upload.php', 'media-edit.php', 'media-picker.php', 'media-regenerate.php' => 'manage_media',
        'comments.php' => 'manage_comments',
        'revisions.php', 'compare-revision.php', 'restore-revision.php' => 'restore_revisions',
        'appearance.php', 'theme.php', 'theme-details.php', 'theme-settings.php', 'theme-install.php', 'theme-delete.php', 'navigation.php', 'site-identity.php' => 'manage_appearance',
        'settings-index.php', 'settings.php', 'settings-writing.php', 'settings-reading.php', 'security.php', 'registration.php', 'mail.php', 'remote-posting.php', 'scheduled-tasks.php', 'activitypub.php' => 'manage_settings',
        'users.php', 'user-new.php', 'user-edit.php' => 'manage_users',
        'tools.php', 'analytics.php', 'upgrade.php', 'export.php', 'import.php', 'import-markdown.php', 'system-check.php', 'link-recovery.php', 'editor-recovery.php' => 'view_system',
        default => null,
    };
}

/**
 * Refuse this Admin request unless bms_admin_route_capability() lets the
 * signed-in account open its file. A file the map does not list is refused.
 */
function bms_enforce_admin_route_capability(): void
{
    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $capability = bms_admin_route_capability($script);
    if ($capability === null) {
        bms_abort_request('You do not have permission to access this area.', 403);
    }
    if ($capability !== 'signed_in' && $capability !== 'visitor') {
        bms_require_capability($capability);
    }
}

function bms_filter_content_items_for_current_user(array $items): array
{
    return $items;
}

/** The Trash record $id, for an account that may restore it or delete it for good. BmsNotInTrash is thrown when it is gone. */
function bms_require_trash_item_access(int $id): array
{
    $item = bms_get_trash_item($id);
    if (!$item) {
        throw new BmsNotInTrash(bms_not_in_trash_message('post'));
    }
    $authorId = (int)($item['original_author_id'] ?? $item['author_id'] ?? $item['deleted_by'] ?? 0);
    bms_require_capability('restore_trash', ['author_id' => $authorId]);
    return $item;
}

function bms_require_revision_access(array $revision): void
{
    $authorId = bms_revision_original_author_id($revision);
    bms_require_capability('restore_revisions', ['author_id' => (int)$authorId]);
    if (bms_revision_post_type($revision) === 'page') {
        // A Page's revision is the Page's: those who manage Pages may use it.
        bms_require_capability('manage_pages');
    }
}

function bms_require_content_file_access(string $section, string $filename, string $capability = 'edit_content', array $page = []): void
{
    $subject = bms_content_subject_for_file($section, $filename, $page);
    bms_require_capability($capability, $subject);
}

function bms_require_capability(string $capability, ?array $subject = null): void
{
    if (!bms_current_user_can($capability, $subject)) {
        bms_abort_request('You do not have permission to access this area.', 403);
    }
}

function bms_is_logged_in(): bool
{
    return bms_session_user() !== null;
}

function bms_require_login(): void
{
    bms_require_installed();
    if (!bms_is_logged_in()) {
        bms_redirect(bms_login_url_for_request());
    }
    bms_refuse_page_of_another_account();
    bms_enforce_admin_route_capability();
    bms_finish_upgrade_for_owner();
    bms_install_missing_server_rules_for_owner();
    bms_finish_migration_steps_for_owner();
    bms_record_site_https_for_owner();
}

/**
 * Whether an upgrade is complete but for the step the new release's code
 * runs last: its result waits in the session of the browser that ran it, or
 * in _bonumark_stream/data/upgrade-finish.json (upgrader.php).
 */
function bms_upgrade_finish_is_waiting(): bool
{
    $path = bms_root_path('data/upgrade-finish.json');
    // A damaged record says nothing, and waits for nothing.
    $recorded = is_file($path) && is_string(json_decode((string)@file_get_contents($path), true)['to'] ?? null);
    if (!empty($_SESSION['completed_upgrade'])) {
        if ($recorded || empty($_SESSION['completed_upgrade']['recorded'])) {
            return true;
        }
        // It ran since, from another browser or a terminal.
        unset($_SESSION['completed_upgrade']);
    }
    // Nor does one this browser has finished, and could not remove.
    return $recorded && ($_SESSION['finished_upgrade'] ?? '') !== (string)@md5_file($path);
}

/**
 * When the owner opens an Admin page and an upgrade waits for its last step,
 * as after a connection that broke off or Run Upgrade pressed twice, go to
 * Admin → Upgrade, which runs it and says that the upgrade is complete. Only
 * a page the owner opens goes there, not a request a script on one makes.
 */
function bms_finish_upgrade_for_owner(): void
{
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET' || !empty($_GET['post_upgrade'])
        || !in_array($_SERVER['HTTP_SEC_FETCH_MODE'] ?? 'navigate', ['navigate', ''], true)
        || !bms_upgrade_finish_is_waiting() || !bms_current_user_can('view_system')) {
        return;
    }
    bms_redirect(bms_admin_url('upgrade.php?post_upgrade=1'));
}

/**
 * When the owner opens an Admin page, install any of the release's server
 * rules files that is missing from the site (bms_server_rules_install_missing()).
 * It costs one file check each while none is missing. Only a GET request by an
 * account that can open System Check installs them; System Check reports one
 * that could not be installed. The request that finishes an upgrade leaves
 * them to admin/upgrade.php, which installs them and reports them with the
 * rest of the upgrade.
 */
function bms_install_missing_server_rules_for_owner(): void
{
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $finishingUpgrade = !empty($_GET['post_upgrade']) && bms_upgrade_finish_is_waiting();
    if ($method !== 'GET' || $finishingUpgrade || !bms_current_user_can('view_system') || bms_server_rules_missing() === []) {
        return;
    }
    $installed = bms_server_rules_install_missing()['installed'];
    if ($installed !== []) {
        bms_flash('Installed ' . bms_server_rules_list($installed) . ' from this release. ' . (count($installed) === 1 ? 'It was' : 'They were') . ' missing from the site.', 'success');
    }
}

/**
 * When the owner opens an Admin page, finish the PHP steps an upgrade left
 * pending (bms_finish_migration_steps()), before the page reads anything.
 * An upgrade leaves them when the upgrader that ran it loaded the code of
 * the version it replaced, as every upgrader does in its own process. Only
 * a GET request by an account that can open System Check runs them. A step
 * that fails is reported, and runs again on the next page.
 */
function bms_finish_migration_steps_for_owner(): void
{
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method !== 'GET' || !bms_current_user_can('view_system')) {
        return;
    }
    $result = bms_finish_migration_steps();
    if ($result['status'] === 'failed' && $result['error'] instanceof Throwable) {
        bms_flash('The last database steps of the upgrade did not finish: '
            . bms_admin_exception_message($result['error'], 'The server error log has the detail.')
            . ' They run again when you open another Admin page, and System Check lists them until they finish.', 'warning');
    }
}

/**
 * When the owner opens an Admin page over HTTPS at the host the site's
 * address names, while that address still says http, record that HTTPS works
 * there (BMS_SITE_HTTPS_HOST_SETTING). From then on every account link the
 * site mails says https (bms_mailed_site_url()). The site's other addresses
 * stay as they are until the owner changes them in Admin → General. Only a
 * GET request signed in as the owner records it, never a visitor's, and
 * only while neither the address nor the host names a port
 * (bms_site_https_state()).
 */
function bms_record_site_https_for_owner(): void
{
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method !== 'GET' || bms_site_https_state() !== 'ready' || !bms_current_user_can('manage_settings')) {
        return;
    }
    $host = bms_portless_address_host((string)bms_setting_or_config('base_url'), 'http');
    if ((string)bms_setting_or_config(BMS_SITE_HTTPS_HOST_SETTING) === $host) {
        return;
    }
    try {
        bms_set_setting(BMS_SITE_HTTPS_HOST_SETTING, $host);
    } catch (Throwable $e) {
        // The owner's next Admin page records it.
        bms_log_admin_exception('site-https', $e);
    }
}

/**
 * Change the site's address from http to https: its scheme alone, and only
 * from an Admin page open over HTTPS at its host (bms_site_https_state()).
 * Admin → General calls it once the owner's current password is checked.
 * Returns the new address.
 */
function bms_use_https_site_address(): string
{
    if (bms_site_https_state() !== 'ready') {
        throw new RuntimeException('The site\'s address was not changed. Open Admin over HTTPS at the site\'s own host, without a port, and try again.');
    }
    $address = (string)bms_setting_or_config('base_url');
    // The record the change leaves says the address was http until then
    // (bms_site_address_was_http()).
    bms_set_setting(BMS_SITE_HTTPS_HOST_SETTING, bms_portless_address_host($address, 'http'));
    $https = 'https' . substr($address, 4);
    bms_set_setting('base_url', $https);
    return $https;
}

/**
 * Change the site's address, its host and its folder, to the one Admin is
 * open at (bms_site_move()). $confirmed is the new address as the owner saw
 * it: where Admin is open at another by now, nothing is changed. Admin →
 * General calls it once the owner's current password is checked. The browser
 * stays signed in, under a cookie for the new folder. Returns the new
 * address.
 */
function bms_use_open_site_address(string $confirmed): string
{
    $move = bms_site_move();
    if ($move === null || $move['open'] !== $confirmed) {
        throw new RuntimeException('The site\'s address was not changed. Open Admin at the address the site should use, and try again.');
    }
    $was = (string)bms_setting_or_config('base_url');
    $cookies = [bms_session_cookie_name(), bms_session_cookie_path()];
    $removal = bms_session_cookie_removal($cookies[1]);
    // A remembered device keeps its cookie's value, in the new folder.
    $remembered = [bms_remember_cookie_name(), bms_remember_cookie_path()];
    $device = explode(':', bms_cookie_text($remembered[0]), 2);
    $pdo = bms_db();
    $pdo->beginTransaction();
    try {
        // The record of an address that said http until now, as when the
        // owner changes it to https (bms_use_https_site_address()).
        $host = bms_portless_address_host($was, 'http');
        if ($host !== '' && $host === bms_portless_address_host($move['open'], 'https')) {
            bms_set_setting(BMS_SITE_HTTPS_HOST_SETTING, $host);
        }
        bms_set_setting('base_url', $move['open']);
        bms_set_setting('base_path', $move['folder']);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        // What was read in between is read again.
        $cache = &bms_setting_cache();
        $cache = [];
        throw $e;
    }
    if ([bms_session_cookie_name(), bms_session_cookie_path()] !== $cookies && bms_regenerate_session()) {
        header($removal, false);
    }
    if (count($device) === 2 && [bms_remember_cookie_name(), bms_remember_cookie_path()] !== $remembered) {
        setcookie($remembered[0], '', ['expires' => time() - 3600, 'path' => $remembered[1], 'secure' => bms_is_https(), 'httponly' => true, 'samesite' => 'Lax']);
        bms_set_remember_cookie($device[0], $device[1], time() + bms_remember_login_days() * 86400);
    }
    return $move['open'];
}

/**
 * The sign-in page, asked to return to the page this request opened. Only a
 * page that can be opened again is returned to: a GET or HEAD request for a
 * path on this site. Anything else signs in to the Dashboard. Where the
 * server runs Admin from another folder than the site's address names, as
 * after a move or behind a proxy that changes the path, its own path may not
 * be the browser's: the page is named as Admin's pages name each other.
 */
function bms_login_url_for_request(): string
{
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $requested = (string)($_SERVER['REQUEST_URI'] ?? '');
    if (!bms_request_at_base_path()) {
        $query = (string)parse_url($requested, PHP_URL_QUERY);
        $requested = bms_admin_url(basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) . ($query !== '' ? '?' . $query : ''));
    }
    $returnTo = in_array($method, ['GET', 'HEAD'], true) ? bms_stream_safe_return_url($requested, '') : '';
    $dashboard = bms_admin_url();
    if ($returnTo === '' || in_array($returnTo, [$dashboard, $dashboard . '/', bms_admin_url('index.php')], true)) {
        return bms_admin_url('login.php');
    }
    return bms_admin_url('login.php?return_to=' . rawurlencode($returnTo));
}

function bms_attempt_login(string $username, string $password, bool $remember = false, bool $signOutOthers = false): bool
{
    bms_require_installed();

    // Remembered devices are never throttled: they sign in through
    // bms_restore_remembered_login(), which does not consult this limit.
    $throttle = bms_login_throttle_reserve($username);
    if ($throttle['limited']) {
        return false;
    }

    $user = bms_find_user_by_username($username);
    $hash = $user ? (string)($user['password_hash'] ?? '') : '';
    // Checked before anything looks at whether an account matched: a username
    // no active account has is checked against the dummy hash, so an unknown,
    // pending or inactive username takes the same path, and the same time, as
    // an active one with a wrong password.
    $matches = bms_password_matches($password, $hash);

    if ($user && $matches) {
        $hash = bms_rehash_password_at_sign_in((int)$user['id'], $password, $hash);
        // Signing in is what starts a session for a visitor without one.
        bms_start_secure_session();
        if (!bms_regenerate_session()) {
            // PHP couldn't give the session a new ID, as after output: the
            // sign-in keeps nothing under the ID the browser had, and the
            // browser signs in again. The password matched, so the attempt
            // isn't counted as a failure.
            bms_end_session_under_its_id();
            bms_sign_in_could_not_finish(true);
            bms_login_throttle_finish($throttle['id'], true);
            return false;
        }
        try {
            if ($signOutOthers) {
                try {
                    $version = bms_sign_out_others_at_sign_in($user, $hash);
                } catch (BmsAccountChangedMeanwhile $e) {
                    // Another change to the account landed after its password
                    // was read: nothing is changed, and the browser signs in
                    // again.
                    bms_end_session_under_its_id();
                    bms_sign_in_could_not_finish(true);
                    bms_login_throttle_finish($throttle['id'], true);
                    return false;
                }
                if ($version !== null) {
                    $user['session_version'] = $version;
                }
            }
            bms_bind_login_session($user);
            if ($remember) {
                // Stored only while the account is still on the generation of
                // the row whose password was just checked.
                bms_create_remember_token($user);
            } else {
                bms_revoke_current_remember_token();
            }
        } catch (Throwable $e) {
            // The database refused a step: the form says that the sign-in
            // failed, so nobody is left signed in.
            bms_end_session_under_its_id();
            throw $e;
        }
        bms_login_throttle_finish($throttle['id'], true);
        return true;
    }

    bms_login_throttle_finish($throttle['id'], false);
    return false;
}

/**
 * The sign-in forms' choice to sign out every other device: every other
 * session and remembered device of the account that signs in is signed
 * out, its unused password reset links stop working and an email change
 * waiting for confirmation is cancelled, as Sign out all other devices
 * does, in the sign-in's own transaction, before this browser is signed
 * in. It goes on only while $hash, the hash of the password that signed
 * in, is still the account's, and the account is still active: a password
 * change, a reset or a change of status that landed while the password was
 * checked ends the sign-in. Sign out all other devices used elsewhere in
 * the meantime does not: this sign-in signs that session out as well.
 * Returns the new generation, or null before the session-binding migration
 * has run, when there is none to move.
 */
function bms_sign_out_others_at_sign_in(array $user, string $hash): ?int
{
    $userId = (int)($user['id'] ?? 0);
    $pdo = bms_db();
    $startedTransaction = !$pdo->inTransaction() && $pdo->beginTransaction();
    try {
        // The account's row first, by its primary key, as every credential
        // change takes it.
        $stmt = $pdo->prepare('SELECT password_hash, status FROM ' . bms_table('users') . ' WHERE id = :id FOR UPDATE');
        $stmt->execute(['id' => $userId]);
        $row = $stmt->fetch();
        if (!is_array($row) || (string)($row['status'] ?? '') !== 'active' || !hash_equals((string)($row['password_hash'] ?? ''), $hash)) {
            throw new BmsAccountChangedMeanwhile();
        }
        $version = bms_bump_user_session_version($userId);
        bms_revoke_user_remember_tokens($userId);
        bms_retire_password_reset_links($userId);
        bms_cancel_pending_email_change($userId);
        if ($startedTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($startedTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return $version;
}

/**
 * Whether this request's sign-in matched its password but could not finish,
 * because PHP could not give the session a new ID, as after output
 * (bms_attempt_login()). The sign-in forms then ask to sign in again,
 * rather than saying the password did not match. $set records it.
 */
function bms_sign_in_could_not_finish(?bool $set = null): bool
{
    static $couldNotFinish = false;
    if ($set !== null) {
        $couldNotFinish = $set;
    }
    return $couldNotFinish;
}

/** What the sign-in forms say when a sign-in could not finish (bms_sign_in_could_not_finish()). */
function bms_sign_in_again_message(): string
{
    return 'Signing in could not be finished on this page. Sign in again.';
}

/**
 * After a password signs in, store a new hash of it when PHP's default would
 * make a different one, such as after PHP 8.4 raised bcrypt's cost from 10
 * to 12. Only the hash that just matched is replaced. The password is the
 * same, so sessions, remembered devices and reset links are left as they
 * are, and a hash that cannot be stored is logged without stopping the
 * sign-in.
 */
function bms_rehash_password_at_sign_in(int $userId, string $password, string $hash): string
{
    if ($userId < 1 || $hash === '' || !password_needs_rehash($hash, PASSWORD_DEFAULT)) {
        return $hash;
    }
    try {
        $newHash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = bms_db()->prepare('UPDATE ' . bms_table('users') . ' SET password_hash = :new_hash WHERE id = :id AND password_hash = :old_hash');
        $stmt->execute(['new_hash' => $newHash, 'id' => $userId, 'old_hash' => $hash]);
        // The hash the account now holds for the password that signed in.
        return $stmt->rowCount() === 1 ? $newHash : $hash;
    } catch (Throwable $e) {
        error_log('Bonumark Stream could not store a new hash of a password at sign-in: ' . $e->getMessage());
        return $hash;
    }
}

function bms_logout(): void
{
    bms_revoke_current_remember_token();
    bms_clear_session_work();
    $_SESSION = [];
    bms_delete_session_cookie();
    session_destroy();
}
