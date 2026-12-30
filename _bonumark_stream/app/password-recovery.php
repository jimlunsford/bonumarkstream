<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/mail.php';

function bms_password_recovery_mail_ready(): bool
{
    $settings = bms_mail_settings();
    return (string)($settings['mail_transport'] ?? 'disabled') !== 'disabled'
        && trim((string)($settings['mail_from_email'] ?? '')) !== '';
}

function bms_password_recovery_ip_hash(): string
{
    return bms_salted_hash('password-recovery', bms_client_address() ?: 'unknown');
}

function bms_password_recovery_public_message(): string
{
    return 'If an account matches that information, a password reset email has been sent.';
}

function bms_password_recovery_cleanup(): void
{
    try {
        bms_db()->exec('DELETE FROM ' . bms_table('password_reset_tokens') . ' WHERE (used_at IS NOT NULL AND used_at < (NOW() - INTERVAL 24 HOUR)) OR expires_at < (NOW() - INTERVAL 24 HOUR)');
    } catch (Throwable $e) {
        // Cleanup should never block account recovery.
    }
}

/**
 * Password reset requests are limited per network and per account: at most
 * 5 in an hour from one network, as bms_client_network_key() names it, and
 * at most 5 in an hour for one account, however the request names it. Every
 * request counts against its network, a refused one too. A request counts
 * against the account it finds only when the network limit lets it through
 * and the account limit takes it. A refused request gets the same answer as
 * any other, without an email. The requests are kept in the shared rate
 * limit store, the network in the first place and the account's id in the
 * second; see throttle.php. When the store cannot be used, including before
 * migration 0039 has created it, every request is refused that way.
 */
function bms_password_recovery_network_allowed(): bool
{
    try {
        return bms_throttle_take('password_reset', [bms_client_network_key(bms_client_address()), null], 5, 3600, ['keep_refused' => true])['allowed'];
    } catch (BmsThrottleUnavailableException $e) {
        return false;
    }
}

/** The account limit of bms_password_recovery_network_allowed(), for the account a request found. */
function bms_password_recovery_account_allowed(int $userId): bool
{
    try {
        return $userId > 0 && bms_throttle_take('password_reset', [null, (string)$userId], 5, 3600)['allowed'];
    } catch (BmsThrottleUnavailableException $e) {
        return false;
    }
}

function bms_password_recovery_token(): string
{
    return bin2hex(random_bytes(32));
}

function bms_password_recovery_token_hash(string $token): string
{
    return hash('sha256', trim($token));
}

function bms_password_recovery_url(string $token): string
{
    return bms_mailed_site_url('account.php?action=reset&token=' . rawurlencode($token));
}

/**
 * Store the reset link $token, to be mailed to $mailedTo, in place of the
 * account's earlier ones: only while the account is active and has that
 * address, in one statement, which waits for a change of either that is under
 * way. Returns whether it is stored. A link that isn't must not be mailed.
 */
function bms_password_recovery_store_token(int $userId, string $token, string $mailedTo): bool
{
    $pdo = bms_db();
    bms_retire_password_reset_links($userId);

    $stmt = $pdo->prepare('INSERT INTO ' . bms_table('password_reset_tokens') . ' (user_id, token_hash, requested_ip_hash, expires_at, used_at, created_at) SELECT u.id, :token_hash, :requested_ip_hash, DATE_ADD(NOW(), INTERVAL 1 HOUR), NULL, NOW() FROM '
        . bms_table('users') . " u WHERE u.id = :user_id AND u.status = 'active' AND u.email = :mailed_to LOCK IN SHARE MODE");
    $stmt->execute([
        'user_id' => $userId,
        'token_hash' => bms_password_recovery_token_hash($token),
        'requested_ip_hash' => bms_password_recovery_ip_hash(),
        'mailed_to' => $mailedTo,
    ]);
    return $stmt->rowCount() === 1;
}

function bms_password_recovery_send_email(array $user, string $token): void
{
    $settings = bms_mail_settings();
    $siteName = (string)bms_setting_or_config('site_name');
    $url = bms_password_recovery_url($token);
    $body = bms_mail_greeting()
        . "A password reset was requested for your {$siteName} account.\n\n"
        . $url . "\n\n"
        . "This link expires in 1 hour. If you did not request this reset, you can ignore this email and your password will stay the same.\n";

    $message = bms_mail_message_from_settings(
        $settings,
        (string)($user['email'] ?? ''),
        'Reset your ' . $siteName . ' password',
        $body,
        'plain_text'
    );

    bms_mail_send($settings, $message);
}

/**
 * Ask for a reset link for the account $identifier names. The answer is the
 * same whether or not there is one, and where PHP can, it goes out before
 * the link is stored and mailed (bms_after_answer()), so how long it takes
 * says nothing either.
 */
function bms_password_recovery_request_reset(string $identifier): string
{
    $identifier = trim($identifier);
    if ($identifier === '') {
        throw new RuntimeException('Enter your username or email address.');
    }

    if (!bms_password_recovery_mail_ready()) {
        throw new RuntimeException('Password recovery is not configured because mail is disabled. Contact the site admin.');
    }

    bms_password_recovery_cleanup();

    if (!bms_password_recovery_network_allowed()) {
        return bms_password_recovery_public_message();
    }

    bms_after_answer(static function () use ($identifier): void {
        try {
            $user = bms_find_user_by_username_or_email($identifier, 'active');
            $email = is_array($user) ? trim((string)($user['email'] ?? '')) : '';
            if ($user && $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) && bms_password_recovery_account_allowed((int)$user['id'])) {
                $token = bms_password_recovery_token();
                if (bms_password_recovery_store_token((int)$user['id'], $token, (string)$user['email'])) {
                    bms_password_recovery_send_email($user, $token);
                }
            }
        } catch (Throwable $e) {
            // The answer is the same whether or not an email was sent.
        }
    });

    return bms_password_recovery_public_message();
}

/**
 * The reset link $token with its account, or null when it is no link that
 * still works. Throws when that can't be read: the link may work.
 */
function bms_password_recovery_find_token(string $token): ?array
{
    $token = trim($token);
    if ($token === '' || strlen($token) < 32) {
        return null;
    }

    try {
        $stmt = bms_db()->prepare('SELECT t.*, u.username, u.display_name, u.email, u.status, u.password_hash FROM ' . bms_table('password_reset_tokens') . ' t INNER JOIN ' . bms_table('users') . ' u ON u.id = t.user_id WHERE t.token_hash = :token_hash AND t.used_at IS NULL AND t.expires_at >= NOW() AND u.status = :status LIMIT 1');
        $stmt->execute([
            'token_hash' => bms_password_recovery_token_hash($token),
            'status' => 'active',
        ]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    } catch (PDOException $e) {
        if (bms_pending_migration_adds_what_is_missing($e)) {
            bms_log_lookup_failure('bms_password_recovery_find_token', $e);
            return null;
        }
        throw $e;
    }
}

function bms_password_recovery_token_is_valid(string $token): bool
{
    return bms_password_recovery_find_token($token) !== null;
}

/**
 * Set a new password with the reset link $token. The link is checked as
 * the form arrives, then again as the password is written, in one
 * transaction: the account's row first, by its id, as every credential
 * change and a change of the account's status take it; then, while that
 * row is held, the account must still be active, and the new password is
 * written; then the link itself, marked used only while it is unused and
 * unexpired. A remedy
 * that stopped the link while the reset was checked, such as Sign out all
 * other devices, a new password, an email change asked for, a new reset
 * link or a change of the account's status, ends the reset: nothing is
 * stored, and it answers that the link is invalid or expired.
 */
function bms_password_recovery_reset_password(string $token, string $newPassword, string $confirmPassword): void
{
    $row = bms_password_recovery_find_token($token);
    if (!$row) {
        throw new RuntimeException('Password reset link is invalid or expired.');
    }

    if ($newPassword !== $confirmPassword) {
        throw new RuntimeException('New password and confirmation do not match.');
    }

    bms_validate_password_policy($newPassword, (string)($row['username'] ?? ''), (string)($row['email'] ?? ''));

    $userId = (int)$row['user_id'];
    $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);
    $pdo = bms_db();
    $startedTransaction = false;
    if (!$pdo->inTransaction()) {
        $pdo->beginTransaction();
        $startedTransaction = true;
    }

    try {
        // The row by its id alone, so the reset and a change of status wait
        // for each other in the same order: a lookup through the status
        // would take the status first, and the two could each hold what
        // the other needs.
        $account = $pdo->prepare('SELECT status FROM ' . bms_table('users') . ' WHERE id = :id FOR UPDATE');
        $account->execute(['id' => $userId]);
        if ((string)$account->fetchColumn() !== 'active') {
            throw new RuntimeException('Password reset link is invalid or expired.');
        }
        $stmt = $pdo->prepare('UPDATE ' . bms_table('users') . ' SET password_hash = :password_hash, updated_at = NOW() WHERE id = :id');
        $stmt->execute([
            'password_hash' => $passwordHash,
            'id' => $userId,
        ]);
        $link = $pdo->prepare('UPDATE ' . bms_table('password_reset_tokens') . ' SET used_at = NOW() WHERE token_hash = :token_hash AND user_id = :user_id AND used_at IS NULL AND expires_at >= NOW()');
        if ($stmt->rowCount() !== 1 || !$link->execute(['token_hash' => bms_password_recovery_token_hash($token), 'user_id' => $userId]) || $link->rowCount() !== 1) {
            throw new RuntimeException('Password reset link is invalid or expired.');
        }

        bms_retire_password_reset_links($userId);
        // An email change waiting for confirmation is cancelled, and every
        // session signed in with the old password is signed out.
        bms_cancel_pending_email_change($userId);
        $version = bms_bump_user_session_version($userId);
        bms_revoke_user_remember_tokens($userId);

        if ($startedTransaction && $pdo->inTransaction()) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($startedTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    // If this browser is signed in to the same account, it stays signed in.
    bms_rebind_current_session($userId, $version);
}
