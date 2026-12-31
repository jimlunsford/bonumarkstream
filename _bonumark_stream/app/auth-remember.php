<?php

/**
 * Remembered sign-ins: the setting, the cookie and its tokens, and signing
 * a remembered device back in. auth.php loads this file.
 */

require_once __DIR__ . '/auth.php';

function bms_remember_login_enabled(): bool
{
    return (string)bms_setting_or_config('remember_login_enabled') === '1';
}

/**
 * Whether remembered devices are on, read from the database as it is now,
 * not from this request's copy of the setting.
 */
function bms_remember_login_enabled_now(): bool
{
    $cache = &bms_setting_cache();
    unset($cache['remember_login_enabled']);
    return bms_remember_login_enabled();
}

/**
 * Forget every remembered device, of every account, and this browser's
 * remembered-device cookie. Turning Remember this device off calls it, once
 * the setting is stored (admin/settings-reading.php). Returns how many
 * devices were forgotten.
 */
function bms_forget_all_remembered_devices(): int
{
    $stmt = bms_db()->prepare('DELETE FROM ' . bms_table('remember_tokens'));
    $stmt->execute();
    bms_clear_remember_cookie();
    return $stmt->rowCount();
}

function bms_remember_login_days(): int
{
    $days = (int)bms_setting_or_config('remember_login_days');
    if ($days < 1) {
        return 1;
    }
    if ($days > 90) {
        return 90;
    }
    return $days;
}

function bms_remember_cookie_path(): string
{
    return bms_cookie_path(bms_cookie_folder());
}

/**
 * What a remembered device is bound to: the browser family and the platform
 * its User-Agent names, never a version, so a browser update keeps the
 * device remembered and another browser or platform does not. A client of
 * no known family is bound to its User-Agent without version numbers.
 *
 * @return array{family:string,platform:string}
 */
function bms_remember_user_agent_binding(string $agent): array
{
    // Most specific first: Edge, Opera, and Samsung Internet also name
    // Chrome, and every Chromium browser also names Safari.
    $families = [
        'edge' => '#\b(?:Edg|EdgA|EdgiOS|Edge)/#',
        'opera' => '#\b(?:OPR|OPT|OPiOS)/|\bOpera\b#',
        'samsung-internet' => '#\bSamsungBrowser/#',
        'yandex' => '#\bYaBrowser/#',
        'uc-browser' => '#\bUCBrowser/#',
        'vivaldi' => '#\bVivaldi/#',
        'firefox' => '#\b(?:Firefox|FxiOS)/#',
        'chrome' => '#\b(?:Chrome|CriOS|Chromium)/#',
        'safari' => '#\bSafari/#',
        'internet-explorer' => '#\bMSIE\b|\bTrident/#',
    ];
    $family = '';
    foreach ($families as $name => $pattern) {
        if (preg_match($pattern, $agent) === 1) {
            $family = $name;
            break;
        }
    }
    if ($family === '') {
        $unversioned = (string)preg_replace('/[0-9]+(?:[._][0-9]+)*/', '', $agent);
        $family = 'other:' . strtolower(trim((string)preg_replace('/\s+/', ' ', $unversioned)));
    }

    // iOS before macOS, which iPhone and iPad User-Agents also name, and
    // Android and Chrome OS before Linux.
    $platforms = [
        'ios' => '#\b(?:iPhone|iPad|iPod)\b#',
        'android' => '#\bAndroid\b#',
        'windows' => '#\bWindows\b#',
        'chrome-os' => '#\bCrOS\b#',
        'macos' => '#\bMac(?:intosh|\s?OS\s?X)\b#',
        'linux' => '#\bLinux\b|\bX11\b#',
    ];
    $platform = 'other';
    foreach ($platforms as $name => $pattern) {
        if (preg_match($pattern, $agent) === 1) {
            $platform = $name;
            break;
        }
    }
    return ['family' => $family, 'platform' => $platform];
}

/** The hash a remembered device is stored with, of this request's browser family and platform. */
function bms_remember_user_agent_hash(): string
{
    $binding = bms_remember_user_agent_binding((string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
    return bms_salted_hash('remembered-device', $binding['family'] . "\0" . $binding['platform']);
}

/**
 * The hash of the whole User-Agent, which remembered devices were stored
 * with before they were bound to the browser family and platform.
 */
function bms_remember_legacy_user_agent_hash(): string
{
    return bms_salted_hash('browser', (string)($_SERVER['HTTP_USER_AGENT'] ?? 'unknown'));
}

function bms_set_remember_cookie(string $selector, string $validator, int $expires): void
{
    if (headers_sent()) {
        return;
    }
    setcookie(bms_remember_cookie_name(), $selector . ':' . $validator, [
        'expires' => $expires,
        'path' => bms_remember_cookie_path(),
        'secure' => bms_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    $_COOKIE[bms_remember_cookie_name()] = $selector . ':' . $validator;
}

function bms_clear_remember_cookie(): void
{
    if (!headers_sent()) {
        setcookie(bms_remember_cookie_name(), '', [
            'expires' => time() - 3600,
            'path' => bms_remember_cookie_path(),
            'secure' => bms_is_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    unset($_COOKIE[bms_remember_cookie_name()]);
}

function bms_delete_expired_remember_tokens(): void
{
    try {
        $stmt = bms_db()->prepare('DELETE FROM ' . bms_table('remember_tokens') . ' WHERE expires_at < NOW()');
        $stmt->execute();
    } catch (Throwable $e) {
        // Persistent-login cleanup should not block normal requests.
    }
}

/** Forget the device this browser's remembered-device cookie names, whatever else the cookie holds. */
function bms_forget_device_of_cookie(): void
{
    $selector = explode(':', bms_cookie_text(bms_remember_cookie_name()), 2)[0];
    if (!preg_match('/^[a-f0-9]{24}$/', $selector)) {
        return;
    }
    try {
        $stmt = bms_db()->prepare('DELETE FROM ' . bms_table('remember_tokens') . ' WHERE selector = :selector');
        $stmt->execute(['selector' => $selector]);
    } catch (Throwable $e) {
        // Token cleanup should not block logout.
    }
}

function bms_revoke_current_remember_token(): void
{
    bms_forget_device_of_cookie();
    bms_clear_remember_cookie();
}

/**
 * The SQL that says whether a remembered device, the row of the table alias
 * $device, was renewed within the last minute, by the database's clock. A
 * cookie that doesn't match such a device is taken for the one from before:
 * the browser sent it at the same moment as the request that renewed the
 * device, as when two pages are opened at once.
 */
function bms_remember_just_renewed_sql(string $device): string
{
    return 'ABS(TIMESTAMPDIFF(SECOND, ' . $device . '.last_used_at, NOW())) <= 60';
}

/**
 * Whether another request of this browser had the remembered device first,
 * such as that of a page opened at the same moment: it renewed the device
 * while this one still had the cookie from before. For the whole of this
 * request the device then signs nobody in, and stays as it is. The answer
 * leaves the browser's cookies alone, the session's too: the other page's
 * answer has new ones for both. $set records it.
 */
function bms_remembered_device_went_to_another(?bool $set = null): bool
{
    static $went = false;
    if ($set !== null) {
        $went = $set;
    }
    return $went;
}

/**
 * When the sign-in was made that another page of this browser has by now, and
 * that this request, sent at the same moment, came too late for: the other one
 * renewed the remembered device (bms_remembered_device_went_to_another()), or
 * ended the idle session that both were sent on (bms_session_handed_to_device()).
 * A Unix time, as bms_session_signed_in_at() gives it there, or 0 when there is
 * no such sign-in.
 */
function bms_sign_in_of_another_page_at(): int
{
    $selector = explode(':', bms_cookie_text(bms_remember_cookie_name()), 2)[0];
    if (!preg_match('/^[a-f0-9]{24}$/', $selector) || (!bms_remembered_device_went_to_another() && !bms_session_handed_to_device())) {
        return 0;
    }
    try {
        $device = bms_db()->prepare('SELECT created_at FROM ' . bms_table('remember_tokens') . ' WHERE selector = :selector AND expires_at >= NOW()');
        $device->execute(['selector' => $selector]);
        return bms_remembered_signed_in_at(['created_at' => $device->fetchColumn()]);
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_sign_in_of_another_page_at', $e);
        return 0;
    }
}

/**
 * Forget every remembered device of an account. Run it in the transaction
 * that changes the account's credentials or status: when the devices
 * cannot be removed, the error stops that change, so no change completes
 * while the devices it should end still sign in.
 */
function bms_revoke_user_remember_tokens(int $userId): void
{
    if ($userId < 1) {
        return;
    }
    $stmt = bms_db()->prepare('DELETE FROM ' . bms_table('remember_tokens') . ' WHERE user_id = :user_id');
    $stmt->execute(['user_id' => $userId]);
    if ((int)($_SESSION['bms_user_id'] ?? 0) === $userId) {
        bms_clear_remember_cookie();
    }
}

/**
 * This browser's remembered device of an account: the remember_tokens row
 * its cookie names, when this session is signed in to $userId and the
 * cookie's selector and validator match an unexpired device of that account
 * remembered for this browser. Null otherwise.
 */
function bms_remembered_device_of_this_browser(int $userId): ?array
{
    // The session's own account, read without the credential-generation
    // check: the caller may have just moved the account to a new generation.
    if ($userId < 1 || (int)($_SESSION['bms_user_id'] ?? 0) !== $userId) {
        return null;
    }
    $parts = explode(':', bms_cookie_text(bms_remember_cookie_name()), 2);
    $selector = $parts[0] ?? '';
    $validator = $parts[1] ?? '';
    if (!preg_match('/^[a-f0-9]{24}$/', $selector) || !preg_match('/^[a-f0-9]{64}$/', $validator)) {
        return null;
    }
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('remember_tokens') . ' WHERE selector = :selector AND user_id = :user_id AND expires_at >= NOW() LIMIT 1');
    $stmt->execute(['selector' => $selector, 'user_id' => $userId]);
    $row = $stmt->fetch();
    if (!is_array($row) || !hash_equals((string)($row['token_hash'] ?? ''), hash('sha256', $validator))) {
        return null;
    }
    $binding = (string)($row['user_agent_hash'] ?? '');
    if (!hash_equals($binding, bms_remember_user_agent_hash()) && !hash_equals($binding, bms_remember_legacy_user_agent_hash())) {
        return null;
    }
    return $row;
}

/**
 * Forget every remembered device of an account, this browser's included.
 * When this browser was a remembered device of that account and remembered
 * devices are on, it is remembered again under a new selector and validator,
 * keeping the time it was remembered and its expiry, so a copy of its
 * earlier cookie no longer signs in. Run it in the transaction that changes
 * the account's credentials, and pass what it returns to
 * bms_remember_finish_renewal() once that transaction is committed.
 *
 * @return array{selector:string,validator:string,expires:int}|null
 *   This browser's new cookie, or null when it is not remembered.
 */
function bms_remember_renew_devices(int $userId): ?array
{
    if ($userId < 1) {
        return null;
    }
    $row = bms_remember_login_enabled() ? bms_remembered_device_of_this_browser($userId) : null;
    $pdo = bms_db();
    $pdo->prepare('DELETE FROM ' . bms_table('remember_tokens') . ' WHERE user_id = :user_id')->execute(['user_id' => $userId]);
    if ($row === null) {
        return null;
    }

    $expiresAt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string)($row['expires_at'] ?? ''), new DateTimeZone('UTC'));
    $expires = $expiresAt === false ? time() + (bms_remember_login_days() * 86400) : $expiresAt->getTimestamp();
    $selector = bin2hex(random_bytes(12));
    $validator = bin2hex(random_bytes(32));
    $stmt = $pdo->prepare('INSERT INTO ' . bms_table('remember_tokens') . ' (user_id, selector, token_hash, user_agent_hash, expires_at, last_used_at, created_at) VALUES (:user_id, :selector, :token_hash, :user_agent_hash, :expires_at, :last_used_at, :created_at)');
    $stmt->execute([
        'user_id' => $userId,
        'selector' => $selector,
        'token_hash' => hash('sha256', $validator),
        'user_agent_hash' => bms_remember_user_agent_hash(),
        'expires_at' => bms_remember_expires_at_utc($expires),
        'last_used_at' => $row['last_used_at'] ?? null,
        'created_at' => (string)($row['created_at'] ?? gmdate('Y-m-d H:i:s')),
    ]);
    return ['selector' => $selector, 'validator' => $validator, 'expires' => $expires];
}

/**
 * Give this browser the cookie bms_remember_renew_devices() returned, or,
 * when it returned none and this browser is signed in to the account,
 * remove the cookie of the device that was forgotten.
 *
 * @param array{selector:string,validator:string,expires:int}|null $cookie
 */
function bms_remember_finish_renewal(int $userId, ?array $cookie): void
{
    if ($cookie !== null) {
        bms_set_remember_cookie($cookie['selector'], $cookie['validator'], $cookie['expires']);
        return;
    }
    if ($userId > 0 && (int)($_SESSION['bms_user_id'] ?? 0) === $userId) {
        bms_clear_remember_cookie();
    }
}

function bms_remember_expires_at_utc(int $unixTimestamp): string
{
    return gmdate('Y-m-d H:i:s', $unixTimestamp);
}

/**
 * Remember this browser as a device of $user, the account row whose
 * password this sign-in checked. The device is stored in one statement,
 * and only while the account is still active and on the credential
 * generation of that row: a password change, a reset, Sign out all other
 * devices or a change of status forgets the account's devices and moves it
 * to a new generation, so one that commits while the password is checked
 * leaves no device behind. The account row is read with a lock, so a
 * change still in progress is waited for and read as committed. The
 * cookie is set only when the device was stored. Returns whether it was.
 */
function bms_create_remember_token(array $user): bool
{
    $userId = (int)($user['id'] ?? 0);
    if ($userId < 1 || !bms_remember_login_enabled()) {
        bms_clear_remember_cookie();
        return false;
    }

    bms_delete_expired_remember_tokens();
    // This browser keeps one cookie, so the device it has one for goes.
    bms_forget_device_of_cookie();

    $selector = bin2hex(random_bytes(12));
    $validator = bin2hex(random_bytes(32));
    $expires = time() + (bms_remember_login_days() * 86400);

    $sql = 'INSERT INTO ' . bms_table('remember_tokens') . ' (user_id, selector, token_hash, user_agent_hash, expires_at, created_at)'
        . ' SELECT id, :selector, :token_hash, :user_agent_hash, :expires_at, NOW() FROM ' . bms_table('users')
        . ' WHERE id = :user_id AND status = :status';
    $parameters = [
        'selector' => $selector,
        'token_hash' => hash('sha256', $validator),
        'user_agent_hash' => bms_remember_user_agent_hash(),
        'expires_at' => bms_remember_expires_at_utc($expires),
        'user_id' => $userId,
        'status' => 'active',
    ];
    // Before the migration that adds the generation, an account has none.
    if (array_key_exists('session_version', $user)) {
        $sql .= ' AND session_version = :session_version';
        $parameters['session_version'] = (int)$user['session_version'];
    }
    try {
        $stmt = bms_db()->prepare($sql . ' FOR UPDATE');
        $stmt->execute($parameters);
        $stored = $stmt->rowCount() === 1;
    } catch (Throwable $e) {
        // The sign-in stands; this browser is just not remembered.
        bms_log_lookup_failure('bms_create_remember_token', $e);
        $stored = false;
    }
    // Turning remembered devices off stores the setting, then forgets every
    // device: one stored as they were turned off is forgotten here.
    if ($stored && !bms_remember_login_enabled_now()) {
        bms_db()->prepare('DELETE FROM ' . bms_table('remember_tokens') . ' WHERE selector = :selector')->execute(['selector' => $selector]);
        $stored = false;
    }
    if (!$stored) {
        bms_clear_remember_cookie();
        return false;
    }

    bms_set_remember_cookie($selector, $validator, $expires);
    return true;
}

/**
 * Whether this browser's remembered-device cookie names a device that can
 * sign it back in: remembered devices are on, and the cookie's selector and
 * validator match an unexpired device remembered for this browser. It reads
 * and changes nothing else: bms_resume_session() keeps a new session for
 * such a cookie, and signing in stays bms_restore_remembered_login()'s,
 * which reads the device again with its account. When the device cannot be
 * read, the answer is yes, so the session is kept, as it was before this
 * check. When another request of this browser has just renewed the device,
 * the answer is no, and that is noted
 * (bms_remembered_device_went_to_another()). $name is another name the
 * cookie can have (bms_remember_cookie_name()).
 */
function bms_remember_cookie_names_device(?string $name = null): bool
{
    if (!bms_remember_login_enabled()) {
        return false;
    }
    $parts = explode(':', bms_cookie_text($name ?? bms_remember_cookie_name()), 2);
    $selector = $parts[0] ?? '';
    $validator = $parts[1] ?? '';
    if (!preg_match('/^[a-f0-9]{24}$/', $selector) || !preg_match('/^[a-f0-9]{64}$/', $validator)) {
        return false;
    }
    try {
        $stmt = bms_db()->prepare('SELECT t.token_hash, t.user_agent_hash, ' . bms_remember_just_renewed_sql('t') . ' AS just_renewed FROM ' . bms_table('remember_tokens') . ' t WHERE t.selector = :selector AND t.expires_at >= NOW() LIMIT 1');
        $stmt->execute(['selector' => $selector]);
        $row = $stmt->fetch();
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_remember_cookie_names_device', $e);
        return true;
    }
    if (!is_array($row) || !hash_equals((string)($row['token_hash'] ?? ''), hash('sha256', $validator))) {
        if ($name === null && !empty($row['just_renewed'])) {
            bms_remembered_device_went_to_another(true);
        }
        return false;
    }
    $binding = (string)($row['user_agent_hash'] ?? '');
    return hash_equals($binding, bms_remember_user_agent_hash()) || hash_equals($binding, bms_remember_legacy_user_agent_hash());
}

/**
 * Leave the remembered device to the request that renewed it first
 * (bms_remembered_device_went_to_another()). A session that this request
 * started for the device alone goes, with its cookie: arriving after the
 * other page's, it would take the place of the session that is signed in.
 */
function bms_leave_remembered_device_to_another(): void
{
    bms_remembered_device_went_to_another(true);
    if (bms_session_started_for_device()) {
        bms_discard_new_session();
    }
}

function bms_restore_remembered_login(): bool
{
    if (!empty($_SESSION['bms_logged_in']) && !empty($_SESSION['bms_user_id'])) {
        return true;
    }
    // A request on a session that has just handed its sign-in to this device
    // after it was idle (bms_session_handed_to_device()) is not signed in.
    if (bms_session_handed_to_device()) {
        return false;
    }
    if (!bms_remember_login_enabled()) {
        bms_clear_remember_cookie();
        return false;
    }
    // Another page has the device: asked again, this request would take its
    // own cookie for a wrong one.
    if (bms_remembered_device_went_to_another()) {
        return false;
    }

    $cookie = bms_cookie_text(bms_remember_cookie_name());
    if ($cookie === '') {
        return false;
    }

    $parts = explode(':', $cookie, 2);
    $selector = $parts[0] ?? '';
    $validator = $parts[1] ?? '';
    if (!preg_match('/^[a-f0-9]{24}$/', $selector) || !preg_match('/^[a-f0-9]{64}$/', $validator)) {
        bms_clear_remember_cookie();
        return false;
    }
    if (headers_sent()) {
        // Once output has begun, PHP can't give the session a new ID, and
        // the device's new cookie can't be sent. The device is left as it
        // is, to sign this browser back in on its next request, and this
        // session keeps nothing under the ID it had.
        bms_end_session_under_its_id();
        return false;
    }

    try {
        // The device and its account are read together, in one statement, so
        // a credential change reads as done or not begun: never a device the
        // change forgot with the account's new generation.
        $stmt = bms_db()->prepare('SELECT u.*, t.token_hash AS remember_token_hash, t.user_agent_hash AS remember_user_agent_hash, t.created_at AS remember_created_at, ' . bms_remember_just_renewed_sql('t') . ' AS remember_just_renewed FROM ' . bms_table('remember_tokens') . ' t INNER JOIN ' . bms_table('users') . ' u ON u.id = t.user_id WHERE t.selector = :selector AND t.expires_at >= NOW() AND u.status = :status LIMIT 1');
        $stmt->execute(['selector' => $selector, 'status' => 'active']);
        $user = $stmt->fetch();
        $tokenHash = is_array($user) ? (string)($user['remember_token_hash'] ?? '') : '';
        if ($tokenHash === '' || !hash_equals($tokenHash, hash('sha256', $validator))) {
            // The cookie from before a renewal of the last minute is no copy
            // of it: the device stays, for the page that renewed it. A wrong
            // one later than that ends the device.
            if (!empty($user['remember_just_renewed'])) {
                bms_leave_remembered_device_to_another();
                return false;
            }
            bms_revoke_current_remember_token();
            return false;
        }
        // A device remembered before devices were bound to the browser family
        // holds the hash of its whole User-Agent. It still signs in from that
        // same browser, and is bound to the family and platform below.
        $binding = (string)($user['remember_user_agent_hash'] ?? '');
        if (!hash_equals($binding, bms_remember_user_agent_hash()) && !hash_equals($binding, bms_remember_legacy_user_agent_hash())) {
            bms_revoke_current_remember_token();
            return false;
        }

        // Only the device as it was read is renewed. When a change has
        // forgotten it since, or another request renewed it first, no row
        // changes and this request is not signed in; the cookie is left for
        // the request that renewed it, and the device isn't asked for again.
        $newValidator = bin2hex(random_bytes(32));
        $expires = time() + (bms_remember_login_days() * 86400);
        $update = bms_db()->prepare('UPDATE ' . bms_table('remember_tokens') . ' SET token_hash = :token_hash, user_agent_hash = :user_agent_hash, expires_at = :expires_at, last_used_at = NOW() WHERE selector = :selector AND token_hash = :read_token_hash');
        $update->execute([
            'token_hash' => hash('sha256', $newValidator),
            'user_agent_hash' => bms_remember_user_agent_hash(),
            'expires_at' => bms_remember_expires_at_utc($expires),
            'selector' => $selector,
            'read_token_hash' => $tokenHash,
        ]);
        if ($update->rowCount() !== 1) {
            bms_leave_remembered_device_to_another();
            return false;
        }

        if (!bms_regenerate_session()) {
            // PHP couldn't give the session a new ID: it keeps nothing under
            // the ID it had. Where the device's new cookie can still be sent,
            // the device signs this browser back in on its next request.
            bms_end_session_under_its_id();
            bms_set_remember_cookie($selector, $newValidator, $expires);
            return false;
        }
        // The device signs back in with the sign-in it was remembered with,
        // on the account's generation read with it.
        bms_bind_login_session($user, bms_remembered_signed_in_at(['created_at' => $user['remember_created_at'] ?? '']));
        bms_set_remember_cookie($selector, $newValidator, $expires);
        return true;
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_restore_remembered_login', $e);
        return false;
    }
}
