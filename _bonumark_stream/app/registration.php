<?php
// First, so that a page waits while an upgrade puts its files in place.
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/mail.php';

function bms_registration_modes(): array
{
    return [
        'disabled' => 'Disabled',
        'open' => 'Open registration',
        'invite' => 'Invite only',
    ];
}

function bms_registration_mode(): string
{
    $mode = strtolower(trim((string)bms_setting_or_config('registration_mode')));
    return array_key_exists($mode, bms_registration_modes()) ? $mode : 'disabled';
}

function bms_public_registration_enabled(): bool
{
    return in_array(bms_registration_mode(), ['open', 'invite'], true);
}

function bms_registration_invite_required(): bool
{
    return bms_registration_mode() === 'invite';
}

function bms_registration_default_role(): string
{
    return 'commenter';
}

function bms_registration_require_email_verification(): bool
{
    return (string)bms_setting_or_config('registration_require_email_verification') === '1';
}

function bms_registration_require_admin_approval(): bool
{
    return (string)bms_setting_or_config('registration_require_admin_approval') === '1';
}

function bms_registration_account_requires_admin_approval(string $role = 'commenter'): bool
{
    return bms_registration_require_admin_approval();
}

/**
 * The one message every failed public sign-in shows. It depends only on the
 * site's registration settings, never on the account, and tells a new account
 * holder where to go: confirm the email address, or wait for approval.
 */
function bms_public_sign_in_failure_message(): string
{
    $message = 'Login failed. Check the username and password.';
    if (!bms_public_registration_enabled()) {
        return $message;
    }
    if (bms_registration_require_email_verification()) {
        $message .= ' If you created an account recently, confirm your email address first. You can request a new verification link on this page.';
    }
    if (bms_registration_require_admin_approval()) {
        $message .= ' New accounts can also need the site owner\'s approval before they can sign in.';
    }
    return $message;
}

function bms_registration_honeypot_enabled(): bool
{
    return (string)bms_setting_or_config('registration_honeypot_enabled') === '1';
}

function bms_registration_mail_ready(): bool
{
    if (!bms_registration_require_email_verification()) {
        return true;
    }

    $settings = bms_mail_settings();
    return (string)($settings['mail_transport'] ?? 'disabled') !== 'disabled'
        && trim((string)($settings['mail_from_email'] ?? '')) !== '';
}

/**
 * Registration attempts are limited per network, as bms_client_network_key()
 * names it (every IPv6 address of one /64 is one network), username and
 * email address: at most 8 failed attempts in an hour that share any of
 * them. An attempt this limit refuses counts as a failed attempt of the
 * network only. The attempts are kept in the shared rate limit store; see
 * throttle.php. When the store cannot be used, including before migration
 * 0039 has created it, registration is refused, as it was when its attempt
 * file could not be read.
 *
 * Returns the id of this attempt's hit, which counts as a failure until
 * bms_registration_throttle_finish() records a success.
 */
function bms_registration_throttle_reserve(string $username, string $email): int
{
    $email = strtolower(trim($email));
    try {
        $take = bms_throttle_take('registration', [bms_client_network_key(bms_client_address()), bms_normalize_username($username), $email !== '' ? $email : null], 8, 3600, ['failures_only' => true, 'inclusive' => true, 'keep_refused' => true, 'refused_places' => [1]]);
    } catch (BmsThrottleUnavailableException $e) {
        $take = ['allowed' => false, 'id' => 0];
    }
    if (!$take['allowed']) {
        throw new RuntimeException('Too many registration attempts. Try again later.');
    }
    return $take['id'];
}

/** Record that a registration attempt succeeded. A failure is already counted. */
function bms_registration_throttle_finish(int $id): void
{
    try {
        bms_throttle_settle($id, true);
    } catch (Throwable $e) {
        // The attempt stays counted as a failure until its hour passes.
    }
}

/**
 * Accounts created by registration are limited per network: at most 10 in
 * a day from one network, as bms_client_network_key() names it. A
 * registration takes its place just before the account is created and
 * gives it back when no account is created, so only accounts count. The
 * places are kept in the shared rate limit store; see throttle.php. When
 * the store cannot be used, registration is refused.
 *
 * Returns the id of the place taken.
 */
function bms_registration_signup_reserve(): int
{
    try {
        $take = bms_throttle_take('registration_signup', [bms_client_network_key(bms_client_address())], 10, 86400);
    } catch (BmsThrottleUnavailableException $e) {
        throw new RuntimeException('Too many registration attempts. Try again later.');
    }
    if (!$take['allowed']) {
        throw new RuntimeException('Too many accounts were created from this network in the last day. Try again later.');
    }
    return $take['id'];
}

/**
 * Verification emails are limited for the whole site: at most 50 in a day,
 * sent at registration and on request together. Takes the place of one
 * email and returns its id, or 0 when the day's 50 are taken. A
 * registration takes it before it creates the account and is refused
 * without one; a resend sends nothing without one. Throws
 * BmsThrottleUnavailableException when the rate limit store cannot be used.
 */
function bms_registration_verification_mail_take(): int
{
    $take = bms_throttle_take('verification_mail', ['site'], 50, 86400);
    return $take['allowed'] ? $take['id'] : 0;
}

function bms_registration_validate_honeypot(string $value): void
{
    if (bms_registration_honeypot_enabled() && trim($value) !== '') {
        throw new RuntimeException('Registration could not be completed.');
    }
}

function bms_registration_verification_token(): string
{
    return bin2hex(random_bytes(32));
}

function bms_registration_token_hash(string $token): string
{
    return hash('sha256', $token);
}

function bms_registration_verification_url(string $token): string
{
    // Emailed links must be absolute, like password reset links.
    return bms_mailed_site_url('account.php?action=verify&token=' . rawurlencode($token));
}

/**
 * Verification email requests are limited per network and per account: at
 * most 5 in an hour from one network, as bms_client_network_key() names it,
 * and at most 5 in an hour for one pending account, however the request
 * names it. A refused request is not counted. One the network limit
 * refuses is told to try again later; one the account limit refuses gets
 * the usual answer, without an email. The requests are kept in the shared
 * rate limit store, the network in the first place and the account's id in
 * the second; see throttle.php. When the store cannot be used, including
 * before migration 0039 has created it, requests are not limited.
 */
function bms_registration_resend_network_allowed(): bool
{
    try {
        return bms_throttle_take('verification_resend', [bms_client_network_key(bms_client_address()), null], 5, 3600)['allowed'];
    } catch (BmsThrottleUnavailableException $e) {
        return true;
    }
}

/** The account limit of bms_registration_resend_network_allowed(), for the pending account a request found. */
function bms_registration_resend_account_allowed(int $userId): bool
{
    try {
        return $userId > 0 && bms_throttle_take('verification_resend', [null, (string)$userId], 5, 3600)['allowed'];
    } catch (BmsThrottleUnavailableException $e) {
        return true;
    }
}

function bms_registration_resend_generic_message(): string
{
    return 'If that account is pending email verification, a fresh verification link has been sent.';
}

function bms_registration_find_user_by_verification_token(string $token): ?array
{
    $token = trim($token);
    if ($token === '' || strlen($token) < 32) {
        return null;
    }

    // Only an account still waiting for its first email verification can use
    // a verification link. An approved, active, or deactivated account never
    // changes status through one.
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('users') . " WHERE verification_token_hash = :hash AND verification_token_expires_at >= NOW() AND status = 'pending' AND email_verified_at IS NULL LIMIT 1");
    $stmt->execute(['hash' => bms_registration_token_hash($token)]);
    $user = $stmt->fetch();
    return is_array($user) ? $user : null;
}

/**
 * Store an account's verification link. With $mailedTo, the address a
 * resend mailed it to, it is stored only while the account is still the
 * one it was mailed for: waiting for verification, its address not yet
 * verified and still $mailedTo. A deactivation or a change of address that
 * landed while the email was sent keeps the link from coming back.
 */
function bms_registration_store_verification_token(int $userId, string $token, ?string $mailedTo = null): void
{
    $sql = 'UPDATE ' . bms_table('users') . ' SET verification_token_hash = :hash, verification_token_expires_at = DATE_ADD(NOW(), INTERVAL 24 HOUR), updated_at = NOW() WHERE id = :id';
    $params = [
        'hash' => bms_registration_token_hash($token),
        'id' => $userId,
    ];
    if ($mailedTo !== null) {
        $sql .= " AND status = 'pending' AND email_verified_at IS NULL AND email = :mailed_to";
        $params['mailed_to'] = $mailedTo;
    }
    bms_db()->prepare($sql)->execute($params);
}

function bms_registration_verify_token(string $token): array
{
    $user = bms_registration_find_user_by_verification_token($token);
    if (!$user) {
        throw new RuntimeException('Verification link is invalid or expired.');
    }

    $requiresApproval = bms_registration_account_requires_admin_approval((string)($user['role'] ?? 'commenter'));
    $newStatus = $requiresApproval ? 'pending' : 'active';

    $stmt = bms_db()->prepare('UPDATE ' . bms_table('users') . " SET status = :status, email_verified_at = NOW(), verification_token_hash = NULL, verification_token_expires_at = NULL, updated_at = NOW() WHERE id = :id AND verification_token_hash = :hash AND status = 'pending' AND email_verified_at IS NULL");
    $stmt->execute([
        'status' => $newStatus,
        'id' => (int)$user['id'],
        'hash' => bms_registration_token_hash(trim($token)),
    ]);
    if ($stmt->rowCount() < 1) {
        throw new RuntimeException('Verification link is invalid or expired.');
    }

    return bms_find_user_by_id_any((int)$user['id']) ?? $user;
}

function bms_registration_send_verification_email(array $user, string $token): void
{
    $settings = bms_mail_settings();
    $siteName = (string)bms_setting_or_config('site_name');
    $url = bms_registration_verification_url($token);
    $body = bms_mail_greeting()
        . "Confirm your email address to continue activating your {$siteName} account.\n\n"
        . $url . "\n\n"
        . "This link expires in 24 hours. If admin approval is required, your account will still need approval after email verification. If you did not request this account, you can ignore this email.\n";

    $message = bms_mail_message_from_settings(
        $settings,
        (string)($user['email'] ?? ''),
        'Confirm your ' . $siteName . ' account',
        $body,
        'plain_text'
    );

    bms_mail_send($settings, $message);
}

function bms_registration_normalize_invite_code(string $code): string
{
    return strtolower(trim(preg_replace('/\s+/', '', $code) ?? ''));
}

function bms_registration_invite_code_hash(string $code): string
{
    return hash('sha256', bms_registration_normalize_invite_code($code));
}

function bms_registration_generate_invite_code(): string
{
    return 'bm-' . strtolower(bin2hex(random_bytes(3))) . '-' . strtolower(bin2hex(random_bytes(3))) . '-' . strtolower(bin2hex(random_bytes(3)));
}

function bms_registration_invite_hint(string $code): string
{
    $normalized = bms_registration_normalize_invite_code($code);
    if (strlen($normalized) <= 10) {
        return $normalized;
    }
    return substr($normalized, 0, 5) . '...' . substr($normalized, -5);
}

function bms_registration_invite_expiration_to_utc(string $value): string
{
    $localValue = str_replace('T', ' ', trim($value));
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(?::\d{2})?$/', $localValue)) {
        throw new RuntimeException('Invite expiration date is not valid.');
    }

    try {
        return (new DateTimeImmutable($localValue, bms_site_timezone()))
            ->setTimezone(bms_utc_timezone())
            ->format('Y-m-d H:i:s');
    } catch (Throwable $e) {
        throw new RuntimeException('Invite expiration date is not valid.');
    }
}

function bms_registration_create_invite(string $label, int $maxUses, string $expiresAt = ''): array
{
    bms_require_capability('manage_settings');

    $label = trim($label);
    $maxUses = max(0, $maxUses);
    $expiresAt = trim($expiresAt);
    $expiresSql = null;

    if ($expiresAt !== '') {
        $expiresSql = bms_registration_invite_expiration_to_utc($expiresAt);
    }

    $code = bms_registration_generate_invite_code();
    $stmt = bms_db()->prepare('INSERT INTO ' . bms_table('registration_invites') . ' (code_hash, code_hint, label, max_uses, used_count, expires_at, status, created_by, created_at, updated_at) VALUES (:code_hash, :code_hint, :label, :max_uses, 0, :expires_at, :status, :created_by, NOW(), NOW())');
    $stmt->execute([
        'code_hash' => bms_registration_invite_code_hash($code),
        'code_hint' => bms_registration_invite_hint($code),
        'label' => $label,
        'max_uses' => $maxUses,
        'expires_at' => $expiresSql,
        'status' => 'active',
        'created_by' => (int)(bms_current_user()['id'] ?? 0) ?: null,
    ]);

    return [
        'id' => (int)bms_db()->lastInsertId(),
        'code' => $code,
        'hint' => bms_registration_invite_hint($code),
    ];
}

function bms_registration_list_invites(): array
{
    try {
        $stmt = bms_db()->query('SELECT * FROM ' . bms_table('registration_invites') . ' ORDER BY status ASC, created_at DESC, id DESC');
        return $stmt->fetchAll() ?: [];
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_registration_list_invites', $e);
        return [];
    }
}

function bms_registration_revoke_invite(int $id): void
{
    bms_require_capability('manage_settings');
    if ($id < 1) {
        throw new RuntimeException('Invite code was not found.');
    }
    $stmt = bms_db()->prepare('UPDATE ' . bms_table('registration_invites') . ' SET status = :status, updated_at = NOW() WHERE id = :id');
    $stmt->execute(['status' => 'revoked', 'id' => $id]);
}

function bms_registration_find_invite_by_code(string $code): ?array
{
    $normalized = bms_registration_normalize_invite_code($code);
    if ($normalized === '') {
        return null;
    }
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('registration_invites') . ' WHERE code_hash = :hash LIMIT 1');
    $stmt->execute(['hash' => bms_registration_invite_code_hash($normalized)]);
    $invite = $stmt->fetch();
    return is_array($invite) ? $invite : null;
}

function bms_registration_invite_is_expired(array $invite): bool
{
    $expiresAt = trim((string)($invite['expires_at'] ?? ''));
    if ($expiresAt === '') {
        return false;
    }

    try {
        return (new DateTimeImmutable($expiresAt, bms_utc_timezone()))->getTimestamp() < time();
    } catch (Throwable $e) {
        return true;
    }
}

function bms_registration_format_invite_expiration(string $utc): string
{
    $utc = trim($utc);
    if ($utc === '' || $utc === '0000-00-00 00:00:00') {
        return 'Never';
    }

    return bms_format_stored_datetime($utc);
}

function bms_registration_validate_invite_code(string $code): array
{
    $invite = bms_registration_find_invite_by_code($code);
    if (!$invite) {
        throw new RuntimeException('Invite code is invalid.');
    }
    if ((string)($invite['status'] ?? 'active') !== 'active') {
        throw new RuntimeException('Invite code is no longer active.');
    }
    if (bms_registration_invite_is_expired($invite)) {
        throw new RuntimeException('Invite code has expired.');
    }
    $maxUses = (int)($invite['max_uses'] ?? 1);
    $usedCount = (int)($invite['used_count'] ?? 0);
    if ($maxUses > 0 && $usedCount >= $maxUses) {
        throw new RuntimeException('Invite code has already been used.');
    }
    return $invite;
}

/**
 * Count one use of $invite for the account the current transaction creates,
 * only while the invite is active and has a use left. The update locks the
 * invite's row until the transaction ends, so registrations sent at the same
 * moment take its uses one at a time: one that finds no use left is refused
 * with the reason, and the transaction creates no account.
 */
function bms_registration_claim_invite(array $invite): void
{
    $id = (int)($invite['id'] ?? 0);
    $stmt = bms_db()->prepare('UPDATE ' . bms_table('registration_invites') . " SET used_count = used_count + 1, last_used_at = NOW(), updated_at = NOW() WHERE id = :id AND status = 'active' AND (max_uses = 0 OR used_count < max_uses)");
    $stmt->execute(['id' => $id]);
    if ($stmt->rowCount() === 1) {
        return;
    }
    // The invite changed since it was checked: say why, as the check does.
    $current = bms_db()->prepare('SELECT * FROM ' . bms_table('registration_invites') . ' WHERE id = :id LIMIT 1');
    $current->execute(['id' => $id]);
    $row = $current->fetch();
    if (is_array($row) && (string)($row['status'] ?? 'active') !== 'active') {
        throw new RuntimeException('Invite code is no longer active.');
    }
    throw new RuntimeException(is_array($row) ? 'Invite code has already been used.' : 'Invite code is invalid.');
}

function bms_registration_create_public_account(string $username, string $displayName, string $email, string $password, string $confirmPassword, string $honeypot = '', string $inviteCode = ''): array
{
    if (!bms_public_registration_enabled()) {
        throw new RuntimeException('Public registration is currently closed.');
    }

    bms_registration_validate_honeypot($honeypot);

    // The attempt counts as a failure unless it succeeds.
    $throttle = bms_registration_throttle_reserve($username, $email);

    if ($password !== $confirmPassword) {
        throw new RuntimeException('Password and confirmation do not match.');
    }

    $username = bms_normalize_username($username);
    $displayName = bms_display_name_from_input($displayName);
    $email = strtolower(trim($email));
    $invite = null;

    if (bms_registration_invite_required() || trim($inviteCode) !== '') {
        $invite = bms_registration_validate_invite_code($inviteCode);
    }

    $role = 'commenter';
    $requiresVerification = bms_registration_require_email_verification();
    $requiresApproval = bms_registration_account_requires_admin_approval($role);

    if ($requiresVerification && $email === '') {
        throw new RuntimeException('Email is required so the account can be verified.');
    }

    if ($requiresVerification && !bms_registration_mail_ready()) {
        throw new RuntimeException('Registration requires email verification, but mail is not configured yet.');
    }

    $status = ($requiresVerification || $requiresApproval) ? 'pending' : 'active';
    $markEmailVerified = !$requiresVerification;

    // The day's limits: an account from this network, and its verification
    // email. Both places are given back when no account is created.
    $signup = bms_registration_signup_reserve();
    $mailPlace = 0;
    try {
        if ($requiresVerification) {
            try {
                $mailPlace = bms_registration_verification_mail_take();
            } catch (BmsThrottleUnavailableException $e) {
                $mailPlace = 0;
            }
            if ($mailPlace < 1) {
                throw new RuntimeException('The site has sent as many verification emails as it can in a day. Try again later.');
            }
        }
        // The invite's use is claimed in the transaction that creates the
        // account, so the two happen together or not at all.
        $pdo = bms_db();
        $pdo->beginTransaction();
        try {
            if ($invite) {
                bms_registration_claim_invite($invite);
            }
            $user = bms_create_user($username, $displayName, $email, $role, $password, $status, $markEmailVerified);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    } catch (Throwable $e) {
        bms_throttle_release_quietly($signup);
        bms_throttle_release_quietly($mailPlace);
        throw $e;
    }
    $token = '';
    $mailError = '';

    if ($requiresVerification) {
        $token = bms_registration_verification_token();
        bms_registration_store_verification_token((int)$user['id'], $token);
        $user = bms_find_user_by_id_any((int)$user['id']) ?? $user;
        try {
            bms_registration_send_verification_email($user, $token);
        } catch (Throwable $e) {
            $mailError = $e->getMessage();
        }
    }

    bms_registration_throttle_finish($throttle);

    return [
        'user' => $user,
        'requires_verification' => $requiresVerification,
        'requires_approval' => $requiresApproval,
        'mail_error' => $mailError,
    ];
}

/**
 * Mail a fresh verification link to the pending account $usernameOrEmail
 * names. The answer is the same whether or not there is one, and where PHP
 * can, it goes out before the mail does (bms_after_answer()).
 */
function bms_registration_resend_verification(string $usernameOrEmail): string
{
    if (!bms_registration_require_email_verification()) {
        return bms_registration_resend_generic_message();
    }

    if (!bms_registration_mail_ready()) {
        throw new RuntimeException('Mail is not configured for verification emails yet.');
    }

    $needle = trim($usernameOrEmail);
    if ($needle === '') {
        throw new RuntimeException('Enter the username or email address for the pending account.');
    }

    if (!bms_registration_resend_network_allowed()) {
        throw new RuntimeException('Too many verification email requests. Try again later.');
    }

    $user = bms_find_user_by_username_or_email($needle, 'pending');

    bms_after_answer(static function () use ($user): void {
        if (!is_array($user) || trim((string)($user['email_verified_at'] ?? '')) !== '' || !bms_registration_resend_account_allowed((int)$user['id'])) {
            return;
        }
        try {
            $mailAllowed = bms_registration_verification_mail_take() > 0;
        } catch (BmsThrottleUnavailableException $e) {
            $mailAllowed = true;
        }
        if ($mailAllowed) {
            // The new link is stored once its email is sent, so a send that
            // fails leaves the link already sent working. A failed send is
            // logged and gets the usual answer, as a password reset request
            // does. It is stored only while the account is still the one it
            // was mailed for (bms_registration_store_verification_token()).
            $token = bms_registration_verification_token();
            try {
                bms_registration_send_verification_email($user, $token);
                $sent = true;
            } catch (Throwable $e) {
                bms_log_sanitized_exception('verification-resend', $e, 'mail error');
                $sent = false;
            }
            if ($sent) {
                bms_registration_store_verification_token((int)$user['id'], $token, (string)($user['email'] ?? ''));
            }
        }
    });

    return bms_registration_resend_generic_message();
}

/** Mail can deliver the confirmation link a self-service email change needs. */
function bms_account_email_change_ready(): bool
{
    $settings = bms_mail_settings();
    return (string)($settings['mail_transport'] ?? 'disabled') !== 'disabled'
        && trim((string)($settings['mail_from_email'] ?? '')) !== '';
}

function bms_account_email_change_url(string $token): string
{
    return bms_mailed_site_url('account.php?action=confirm_email&token=' . rawurlencode($token));
}

/** The pending email change of an account, or '' when none is waiting. */
function bms_account_pending_email(array $user): string
{
    $pending = trim((string)($user['pending_email'] ?? ''));
    $expires = trim((string)($user['pending_email_expires_at'] ?? ''));
    if ($pending === '' || $expires === '') {
        return '';
    }
    try {
        return (new DateTimeImmutable($expires, bms_utc_timezone()))->getTimestamp() >= time() ? $pending : '';
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * Email address changes are limited per account and per network: at most 5
 * in a day for one account, and 5 in a day from one network, as
 * bms_client_network_key() names it. The owner's account, the admin, has
 * only its own limit: commenters on the owner's network do not use up the
 * owner's changes. A change counts once its password is
 * checked, whether its new address turns out to be in use or its
 * confirmation link is sent, so an account cannot test which addresses
 * have accounts without limit. A change whose confirmation could not be
 * sent gives its places back (bms_account_email_change_release()). The
 * changes are kept in the shared rate limit store, the network in the first
 * place and the account's id in the second; see throttle.php. When the
 * store cannot be used, including before migration 0039 has created it,
 * email changes are refused.
 *
 * @return list<int> The ids of the places taken.
 */
function bms_account_email_change_take(array $user): array
{
    $owner = bms_normalize_role((string)($user['role'] ?? 'commenter')) === 'admin';
    try {
        $network = $owner ? ['allowed' => true, 'id' => 0] : bms_throttle_take('email_change', [bms_client_network_key(bms_client_address()), null], 5, 86400);
        $account = $network['allowed'] ? bms_throttle_take('email_change', [null, (string)(int)($user['id'] ?? 0)], 5, 86400) : ['allowed' => false, 'id' => 0];
    } catch (BmsThrottleUnavailableException $e) {
        throw new RuntimeException($e->tableMissing() ? 'Email changes are available after the pending database upgrade completes.' : 'Your email address cannot be changed right now. Try again later.');
    }
    if (!$account['allowed']) {
        bms_throttle_release_quietly((int)$network['id']);
        throw new RuntimeException('Too many email address changes in the last day. Try again later.');
    }
    return [(int)$network['id'], (int)$account['id']];
}

/** Give back the places bms_account_email_change_take() took, for a change that sent nothing. */
function bms_account_email_change_release(array $places): void
{
    foreach ($places as $id) {
        bms_throttle_release_quietly((int)$id);
    }
}

/**
 * Store a pending email change and send its confirmation link to the new
 * address. The account keeps its current address until the link is opened,
 * and that address is told of the change. A newer request replaces an older
 * one.
 *
 * $sessionVersion is the account's credential generation the request was
 * checked against (bms_user_session_version()). The change is stored only
 * while the account is still on it: a password change, a reset or Sign out
 * all other devices that lands while the request is checked ends the
 * change too, with the answer that the account could not be updated, and
 * no link or notice is sent. The account's unused reset links stop working
 * as the change is stored, before its mail is sent: a reset sent while the
 * mail goes out stores nothing.
 */
function bms_account_request_email_change(int $userId, string $newEmail, ?int $sessionVersion = null): void
{
    $newEmail = bms_normalize_email($newEmail);
    if ($userId < 1 || $newEmail === '' || !filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Enter a valid email address or leave it blank.');
    }
    if (!bms_users_has_column('pending_email')) {
        throw new RuntimeException('Email changes are available after the pending database upgrade completes.');
    }

    $token = bin2hex(random_bytes(32));
    $pdo = bms_db();
    $startedTransaction = !$pdo->inTransaction() && $pdo->beginTransaction();
    try {
        // The account's row first, by its id, as a change of its status
        // takes it; then, while it is held, the account must still be
        // active and on the generation the request was checked against.
        $holdsVersion = $sessionVersion !== null && bms_users_has_column('session_version');
        $account = $pdo->prepare('SELECT status' . ($holdsVersion ? ', session_version' : '') . ' FROM ' . bms_table('users') . ' WHERE id = :id FOR UPDATE');
        $account->execute(['id' => $userId]);
        $row = $account->fetch();
        if (!is_array($row) || (string)$row['status'] !== 'active' || ($holdsVersion && (int)$row['session_version'] !== $sessionVersion)) {
            throw new RuntimeException('Your account could not be updated. Sign in again and retry.');
        }
        $pdo->prepare('UPDATE ' . bms_table('users') . ' SET pending_email = :pending_email, pending_email_token_hash = :hash, pending_email_expires_at = DATE_ADD(NOW(), INTERVAL 24 HOUR), updated_at = NOW() WHERE id = :id')
            ->execute(['pending_email' => $newEmail, 'hash' => bms_registration_token_hash($token), 'id' => $userId]);
        // A reset link sent to the current address stops working once the
        // change is asked for, with the change, before any mail is sent.
        bms_retire_password_reset_links($userId);
        if ($startedTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($startedTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    $user = bms_find_user_by_id_any($userId);
    if (!$user) {
        throw new RuntimeException('Your account could not be updated. Sign in again and retry.');
    }

    try {
        bms_account_send_email_change_confirmation($user, $newEmail, $token);
    } catch (Throwable $e) {
        bms_db()->prepare('UPDATE ' . bms_table('users') . ' SET pending_email = NULL, pending_email_token_hash = NULL, pending_email_expires_at = NULL WHERE id = :id AND pending_email_token_hash = :hash')
            ->execute(['id' => $userId, 'hash' => bms_registration_token_hash($token)]);
        error_log('Bonumark Stream email change mail error: ' . $e->getMessage());
        throw new RuntimeException('The confirmation email could not be sent. Your email address was not changed. Try again later.');
    }
    bms_account_send_email_change_notice($user, 'requested');
}

/**
 * Cancel the signed-in account's email change that waits for confirmation:
 * its link stops working and the account keeps its current address. Returns
 * whether a change was waiting.
 */
function bms_account_cancel_email_change(): bool
{
    $userId = (int)(bms_current_user()['id'] ?? 0);
    if ($userId < 1) {
        throw new RuntimeException('Sign in before cancelling an email change.');
    }
    return bms_cancel_pending_email_change($userId);
}

/**
 * Tell an account's current address about a change of its email address:
 * 'requested' when a new address waits for its confirmation link, 'changed'
 * once a new address is in place, 'removed' when the address is taken off.
 * The notice says what happened and when, and what to do if the account's
 * holder did not do it. It never names the new address. Nothing is sent
 * while the site's mail is off. A notice that cannot be sent is written to
 * the error log and stops nothing: an address that no longer works is a
 * common reason to change it.
 */
function bms_account_send_email_change_notice(array $user, string $event): void
{
    $to = bms_normalize_email((string)($user['email'] ?? ''));
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return;
    }
    try {
        if (!bms_account_email_change_ready()) {
            return;
        }
        $settings = bms_mail_settings();
        $siteName = (string)bms_setting_or_config('site_name');
        $when = bms_format_stored_datetime(gmdate('Y-m-d H:i:s'));
        $accountUrl = bms_mailed_site_url('account.php');
        $owner = bms_normalize_role((string)($user['role'] ?? 'commenter')) === 'admin';
        $noSignIn = $owner ? '' : ' If you cannot sign in, contact the site admin.';
        [$subject, $body] = match ($event) {
            'requested' => [
                'A change to your ' . $siteName . ' email address',
                "On {$when}, someone signed in to your {$siteName} account asked to change its email address. The new address takes effect only when the confirmation link sent to it is opened, within 24 hours. Until then, your account keeps this address.\n\n"
                . "If this was not you, sign in at {$accountUrl}, cancel the change under Account details, and change your password. Changing your password, signing out all other devices, or resetting your password also cancels the change. If you cannot sign in, use \"Forgot your password?\" on the sign-in page.\n",
            ],
            'changed' => [
                'Your ' . $siteName . ' email address was changed',
                "On {$when}, the email address of your {$siteName} account was changed. This address no longer receives the account's email, and password reset links now go to the new address.\n\n"
                . "If this was not you, sign in at {$accountUrl}, change your password, and set your email address again.{$noSignIn}\n",
            ],
            default => [
                'Your ' . $siteName . ' email address was removed',
                "On {$when}, the email address of your {$siteName} account was removed. The account no longer has an email address, so its password cannot be reset by email.\n\n"
                . "If this was not you, sign in at {$accountUrl}, change your password, and add your email address again.{$noSignIn}\n",
            ],
        };
        bms_mail_send($settings, bms_mail_message_from_settings($settings, $to, $subject, bms_mail_greeting() . $body, 'plain_text'));
    } catch (Throwable $e) {
        bms_log_sanitized_exception('email-change-notice', $e, 'mail error');
    }
}

function bms_account_send_email_change_confirmation(array $user, string $newEmail, string $token): void
{
    $settings = bms_mail_settings();
    $siteName = (string)bms_setting_or_config('site_name');
    $url = bms_account_email_change_url($token);
    $body = bms_mail_greeting()
        . "Confirm this email address for your {$siteName} account:\n\n"
        . $url . "\n\n"
        . "This link expires in 24 hours. Your account keeps its current email address until you open it. If you did not ask for this change, ignore this email.\n";

    $message = bms_mail_message_from_settings(
        $settings,
        $newEmail,
        'Confirm your new ' . $siteName . ' email address',
        $body,
        'plain_text'
    );

    bms_mail_send($settings, $message);
}

/**
 * Apply the pending email change a confirmation link belongs to. The new
 * address becomes the account's verified address and its unique claim, and
 * the address it replaces is told. The account's unused reset links stop
 * working as the new address is stored.
 */
function bms_account_confirm_email_change(string $token): array
{
    $token = trim($token);
    // Where the accounts can't be read, the lookup below fails, and says so.
    if ($token === '' || strlen($token) < 32 || (bms_users_columns() !== [] && !bms_users_has_column('pending_email'))) {
        throw new RuntimeException('Email confirmation link is invalid or expired.');
    }

    $hash = bms_registration_token_hash($token);
    $stmt = bms_db()->prepare("SELECT * FROM " . bms_table('users') . " WHERE pending_email_token_hash = :hash AND pending_email_expires_at >= NOW() AND status = 'active' LIMIT 1");
    $stmt->execute(['hash' => $hash]);
    $user = $stmt->fetch();
    if (!is_array($user)) {
        throw new RuntimeException('Email confirmation link is invalid or expired.');
    }

    $userId = (int)$user['id'];
    $newEmail = bms_normalize_email((string)($user['pending_email'] ?? ''));
    $clearPending = static function () use ($userId, $hash): void {
        bms_db()->prepare('UPDATE ' . bms_table('users') . ' SET pending_email = NULL, pending_email_token_hash = NULL, pending_email_expires_at = NULL WHERE id = :id AND pending_email_token_hash = :hash')
            ->execute(['id' => $userId, 'hash' => $hash]);
    };
    if ($newEmail === '' || !filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
        $clearPending();
        throw new RuntimeException('Email confirmation link is invalid or expired.');
    }
    if (bms_email_in_use($newEmail, $userId)) {
        $clearPending();
        throw new RuntimeException(bms_email_in_use_message());
    }

    $pdo = bms_db();
    $startedTransaction = !$pdo->inTransaction() && $pdo->beginTransaction();
    try {
        // The account's row first, by its id, as a change of its status
        // takes it; then, while it is held, the account must still be
        // active, and the link still the one waiting for this address.
        $account = $pdo->prepare('SELECT status, pending_email, pending_email_token_hash, pending_email_expires_at >= NOW() AS waiting FROM ' . bms_table('users') . ' WHERE id = :id FOR UPDATE');
        $account->execute(['id' => $userId]);
        $row = $account->fetch();
        if (!is_array($row) || (string)$row['status'] !== 'active' || !hash_equals($hash, (string)($row['pending_email_token_hash'] ?? ''))
            || (int)($row['waiting'] ?? 0) !== 1 || bms_normalize_email((string)($row['pending_email'] ?? '')) !== $newEmail) {
            throw new RuntimeException('Email confirmation link is invalid or expired.');
        }
        $update = $pdo->prepare('UPDATE ' . bms_table('users') . ' SET email = :email, email_normalized = :email_normalized, email_verified_at = NOW(), pending_email = NULL, pending_email_token_hash = NULL, pending_email_expires_at = NULL, updated_at = NOW() WHERE id = :id');
        $update->execute(['email' => $newEmail, 'email_normalized' => $newEmail, 'id' => $userId]);
        // A reset link sent to the earlier address stops working, with the
        // change.
        bms_retire_password_reset_links($userId);
        if ($startedTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($startedTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($e instanceof PDOException && bms_is_duplicate_email_claim_error($e)) {
            $clearPending();
            throw new RuntimeException(bms_email_in_use_message());
        }
        throw $e;
    }

    // The old address may now be held by exactly one other account.
    bms_users_claim_unique_emails();
    bms_account_send_email_change_notice($user, 'changed');
    return bms_find_user_by_id_any($userId) ?? $user;
}
