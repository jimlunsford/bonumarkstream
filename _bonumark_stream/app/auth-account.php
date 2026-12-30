<?php

/**
 * A member's own account: the links their profile shows, and changing
 * their username, email address and password. auth.php loads this file.
 */

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/throttle.php';

/** Failed current-password checks one account may make in BMS_CURRENT_PASSWORD_WINDOW seconds. */
const BMS_CURRENT_PASSWORD_ACCOUNT_FAILURES = 5;
/** Failed current-password checks one network may make in BMS_CURRENT_PASSWORD_WINDOW seconds. */
const BMS_CURRENT_PASSWORD_NETWORK_FAILURES = 10;
const BMS_CURRENT_PASSWORD_WINDOW = 900;

/**
 * Check $password, typed as the current password of $user, before a change
 * that asks for it: changing your username, your email address or your
 * password, the owner resetting their own password in Admin, turning on the Remote API,
 * direct publishing or remote image uploads or turning off publish
 * confirmation in Admin → Remote posting, making an API token, and saving
 * a new transport, host, port, encryption or username in Admin → Mail.
 * Throws RuntimeException with $wrong when it does not match.
 *
 * Failed checks are limited: 5 in 15 minutes for one account, and 10 in 15
 * minutes from one network, as bms_client_network_key() names it. Past
 * either, a check is refused, without the password being checked, with a
 * message that says how long to wait. A check that matches does not count.
 * The owner's account, the admin, has only its own limit: commenters on
 * the owner's network do not use up the owner's checks. The checks are
 * kept in the shared rate limit store, the network in the first place and
 * the account's id in the second; see throttle.php. When the store cannot
 * be used, as before migration 0039 has created it, the password is
 * checked without a limit, as sign-in does.
 */
function bms_check_current_password(array $user, string $password, string $wrong): void
{
    $limits = [[[null, (string)(int)($user['id'] ?? 0)], BMS_CURRENT_PASSWORD_ACCOUNT_FAILURES]];
    if (bms_normalize_role((string)($user['role'] ?? 'commenter')) !== 'admin') {
        $limits[] = [[bms_client_network_key(bms_client_address()), null], BMS_CURRENT_PASSWORD_NETWORK_FAILURES];
    }
    $hits = [];
    try {
        foreach ($limits as [$values, $limit]) {
            $take = bms_throttle_take('current_password', $values, $limit, BMS_CURRENT_PASSWORD_WINDOW, ['failures_only' => true]);
            if (!$take['allowed']) {
                foreach ($hits as $hit) {
                    bms_throttle_release_quietly($hit);
                }
                $minutes = max(1, (int)ceil($take['retry_after'] / 60));
                throw new RuntimeException('Too many wrong current passwords. Try again in about ' . $minutes . ' minute' . ($minutes === 1 ? '' : 's') . '.');
            }
            $hits[] = $take['id'];
        }
    } catch (BmsThrottleUnavailableException $e) {
        foreach ($hits as $hit) {
            bms_throttle_release_quietly($hit);
        }
        $hits = [];
        if (!$e->tableMissing()) {
            bms_log_sanitized_exception('current-password-limit', $e);
        }
    }
    if (!bms_password_matches($password, (string)($user['password_hash'] ?? ''))) {
        throw new RuntimeException($wrong);
    }
    foreach ($hits as $hit) {
        try {
            bms_throttle_settle($hit, true);
        } catch (Throwable $e) {
            // The check counts as a failure until its window passes.
        }
    }
}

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
 * Changing the username, which the person signs in with, or the email address
 * needs the current password. A new address takes effect only after the person
 * opens the confirmation link sent to it; until then the account keeps its
 * current address. Removing the address, and a new username, apply at once. Either way, the current address is told
 * (bms_account_send_email_change_notice()).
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

    $renamed = $username !== bms_normalize_username((string)($current['username'] ?? ''));
    $emailChanged = $email !== bms_normalize_email((string)($current['email'] ?? ''));
    if ($renamed || $emailChanged) {
        bms_check_current_password($current, $currentPassword, 'Enter your current password to change your '
            . implode(' and your ', array_filter([$renamed ? 'username' : '', $emailChanged ? 'email address' : ''])) . '.');
    }

    $emailChange = 'none';
    $emailPlaces = [];
    if ($emailChanged) {
        if ($email !== '') {
            if (!bms_account_email_change_ready()) {
                throw new RuntimeException(bms_current_user_can('manage_users')
                    ? 'This site cannot send email yet, so a new address cannot be confirmed. Configure Mail in Settings, or change the address in Admin under Accounts.'
                    : 'This site cannot send email yet, so a new address cannot be confirmed. Ask the site admin to change your address.');
            }
            // Counted before the address is looked up, so the answer that an
            // address is in use is limited as the confirmations are.
            $emailPlaces = bms_account_email_change_take($current);
            if (bms_email_in_use($email, $currentId)) {
                throw new RuntimeException(bms_email_in_use_message());
            }
            $emailChange = 'pending';
        } else {
            $emailChange = 'removed';
        }
    }

    // Request the confirmation first: if it cannot be sent, nothing changes.
    // A change that asks for the password is stored only while the account is
    // still on the credential generation this request was checked against, so
    // a password change, a reset or Sign out all other devices that lands
    // while the password is checked ends it too
    // (bms_account_request_email_change()).
    $checkedVersion = bms_user_session_version($current);
    if ($emailChange === 'pending') {
        try {
            bms_account_request_email_change($currentId, $email, $checkedVersion);
        } catch (Throwable $e) {
            bms_account_email_change_release($emailPlaces);
            throw $e;
        }
    }

    // A name that isn't changed stays as it is stored by then: another
    // request can have changed it.
    $write = $username !== (string)($current['username'] ?? '');
    $sql = 'UPDATE ' . bms_table('users') . ' SET username = ' . ($write ? ':username' : 'username');
    $params = ($write ? ['username' => $username] : []) + ['id' => $currentId];
    $where = ' WHERE id = :id';
    if ($emailChange === 'removed') {
        $sql .= ", email = '', email_verified_at = NULL"
            . (bms_users_has_column('email_normalized') ? ', email_normalized = NULL' : '')
            . bms_users_pending_email_clear_sql();
    }
    // Removing the address, and a new username, hold to the same generation.
    if (($emailChange === 'removed' || $renamed) && bms_users_has_column('session_version')) {
        $where .= ' AND session_version = :session_version';
        $params['session_version'] = $checkedVersion;
    }
    $pdo = bms_db();
    $startedTransaction = !$pdo->inTransaction() && $pdo->beginTransaction();
    try {
        $listed = bms_sitemap_listed_profile($currentId);
        $update = $pdo->prepare($sql . ', updated_at = NOW()' . $where);
        $update->execute($params);
        if (($emailChange === 'removed' || $renamed) && $update->rowCount() < 1) {
            throw new RuntimeException('Your account could not be updated. Sign in again and retry.');
        }
        bms_sitemap_profile_changed($currentId, $listed);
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
        bms_account_send_email_change_notice($current, 'removed');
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

    bms_check_current_password($current, $currentPassword, 'Current password did not match.');

    bms_validate_password_policy($newPassword, (string)($current['username'] ?? ''), (string)($current['email'] ?? ''));

    if ($newPassword !== $confirmPassword) {
        throw new RuntimeException('New password and confirmation do not match.');
    }

    // Every remembered device and unused reset link of the account is
    // forgotten with the old password, and an email change waiting for
    // confirmation is cancelled. This session made the change, so it stays
    // signed in, and this browser stays remembered, under a new cookie, when
    // it was.
    $pdo = bms_db();
    $startedTransaction = !$pdo->inTransaction() && $pdo->beginTransaction();
    try {
        // Stored only while the account is still on the generation this
        // request was read on.
        $version = bms_store_user_password($currentId, $newPassword, bms_checked_generation($current));
        $cookie = bms_remember_renew_devices($currentId);
        bms_retire_password_reset_links($currentId);
        bms_cancel_pending_email_change($currentId);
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
