<?php

/**
 * A member's own account: the links their profile shows, and changing
 * their username, email address and password. auth.php loads this file.
 */

require_once __DIR__ . '/auth.php';

function bms_profile_social_links_decode(mixed $raw): array
{
    if (is_array($raw)) {
        return $raw;
    }
    $raw = trim((string)$raw);
    if ($raw === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function bms_normalize_profile_social_label(string $label, string $fallback): string
{
    $label = trim(preg_replace('/\s+/', ' ', $label) ?? '');
    if ($label === '') {
        $label = $fallback;
    }
    if (function_exists('mb_substr')) {
        $label = bms_text_substr($label, 0, 60);
    } else {
        $label = substr($label, 0, 60);
    }
    return trim($label) !== '' ? trim($label) : $fallback;
}

function bms_profile_social_links_for_user(array $user): array
{
    $links = [];
    foreach (bms_profile_social_links_decode($user['social_links'] ?? '') as $item) {
        if (!is_array($item)) {
            continue;
        }
        $label = bms_normalize_profile_social_label((string)($item['label'] ?? ''), 'Link');
        $url = trim((string)($item['url'] ?? ''));
        if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
            continue;
        }
        $scheme = strtolower((string)(parse_url($url, PHP_URL_SCHEME) ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            continue;
        }
        $links[] = [
            'label' => $label,
            'url' => $url,
        ];
    }
    return $links;
}

/**
 * Save the signed-in account's username and handle an email change.
 *
 * Changing the email address needs the current password. A new address takes
 * effect only after the person opens the confirmation link sent to it; until
 * then the account keeps its current address. Removing the address applies
 * at once.
 *
 * @return array{user:array,email_change:string,pending_email:string}
 *   email_change is 'none', 'pending', or 'removed'.
 */
function bms_update_current_user_account(string $username, string $email = '', string $currentPassword = ''): array
{
    require_once __DIR__ . '/registration.php';
    $current = bms_current_user();
    $currentId = (int)($current['id'] ?? 0);
    if ($currentId < 1) {
        throw new RuntimeException('You must be signed in to update account details.');
    }

    $username = bms_normalize_username($username);
    $email = bms_normalize_email($email);

    if (strlen($username) < 3) {
        throw new RuntimeException('Username must be at least 3 characters.');
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Enter a valid email address or leave it blank.');
    }

    $stmt = bms_db()->prepare('SELECT id FROM ' . bms_table('users') . ' WHERE username = :username AND id <> :id LIMIT 1');
    $stmt->execute(['username' => $username, 'id' => $currentId]);
    if ($stmt->fetchColumn() !== false) {
        throw new RuntimeException('That username is already taken.');
    }

    $emailChange = 'none';
    $emailPlaces = [];
    if ($email !== bms_normalize_email((string)($current['email'] ?? ''))) {
        $hash = (string)($current['password_hash'] ?? '');
        if ($hash === '' || !password_verify($currentPassword, $hash)) {
            throw new RuntimeException('Enter your current password to change your email address.');
        }
        if ($email !== '') {
            if (!bms_account_email_change_ready()) {
                throw new RuntimeException(bms_current_user_can('manage_users')
                    ? 'This site cannot send email yet, so a new address cannot be confirmed. Configure Mail in Settings, or change the address in Admin under Accounts.'
                    : 'This site cannot send email yet, so a new address cannot be confirmed. Ask the site admin to change your address.');
            }
            // Counted before the address is looked up, so the answer that an
            // address is in use is limited as the confirmations are.
            $emailPlaces = bms_account_email_change_take($currentId);
            if (bms_email_in_use($email, $currentId)) {
                throw new RuntimeException(bms_email_in_use_message());
            }
            $emailChange = 'pending';
        } else {
            $emailChange = 'removed';
        }
    }

    // Request the confirmation first: if it cannot be sent, nothing changes.
    if ($emailChange === 'pending') {
        try {
            bms_account_request_email_change($currentId, $email);
        } catch (Throwable $e) {
            bms_account_email_change_release($emailPlaces);
            throw $e;
        }
    }

    $sql = 'UPDATE ' . bms_table('users') . ' SET username = :username';
    $params = ['username' => $username, 'id' => $currentId];
    if ($emailChange === 'removed') {
        $sql .= ", email = '', email_verified_at = NULL"
            . (bms_users_has_column('email_normalized') ? ', email_normalized = NULL' : '')
            . bms_users_pending_email_clear_sql();
    }
    $pdo = bms_db();
    $startedTransaction = !$pdo->inTransaction() && $pdo->beginTransaction();
    try {
        $pdo->prepare($sql . ', updated_at = NOW() WHERE id = :id')->execute($params);
        if ($emailChange !== 'none') {
            // A reset link sent to the current address stops working once a
            // change of address is asked for or the address is removed.
            bms_retire_password_reset_links($currentId);
        }
        if ($startedTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($startedTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    if ($emailChange === 'removed') {
        bms_users_claim_unique_emails();
    }

    return [
        'user' => bms_find_user_by_id($currentId) ?? bms_current_user(),
        'email_change' => $emailChange,
        'pending_email' => $emailChange === 'pending' ? $email : '',
    ];
}

function bms_update_current_user_password(string $currentPassword, string $newPassword, string $confirmPassword): void
{
    $current = bms_current_user();
    $currentId = (int)($current['id'] ?? 0);
    $hash = (string)($current['password_hash'] ?? '');

    if ($hash === '' || !password_verify($currentPassword, $hash)) {
        throw new RuntimeException('Current password did not match.');
    }

    bms_validate_password_policy($newPassword, (string)($current['username'] ?? ''), (string)($current['email'] ?? ''));

    if ($newPassword !== $confirmPassword) {
        throw new RuntimeException('New password and confirmation do not match.');
    }

    // Every remembered device and unused reset link of the account is
    // forgotten with the old password. This session made the change, so it
    // stays signed in, and this browser stays remembered, under a new
    // cookie, when it was.
    $pdo = bms_db();
    $startedTransaction = !$pdo->inTransaction() && $pdo->beginTransaction();
    try {
        $version = bms_store_user_password($currentId, $newPassword);
        $cookie = bms_remember_renew_devices($currentId);
        bms_retire_password_reset_links($currentId);
        if ($startedTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($startedTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    bms_remember_finish_renewal($currentId, $cookie);
    bms_rebind_current_session($currentId, $version);
}
