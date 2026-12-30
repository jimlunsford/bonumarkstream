<?php

/**
 * Admin's changes to accounts: listing and creating users, changing a role,
 * status or account, resetting a password, storing a new password, and
 * deleting a user. auth.php loads this file.
 */

require_once __DIR__ . '/auth.php';

function bms_list_users(): array
{
    bms_require_installed();
    $stmt = bms_db()->query('SELECT id, username, display_name, email, email_verified_at, role, status, profile_visibility, avatar_path, created_at, updated_at FROM ' . bms_table('users') . ' ORDER BY display_name ASC, username ASC');
    return $stmt->fetchAll() ?: [];
}

function bms_create_user(string $username, string $displayName, string $email, string $role, string $password, string $status = 'active', bool $markEmailVerified = true): array
{
    $username = bms_normalize_username($username);
    $email = strtolower(trim($email));
    $role = bms_normalize_role($role);
    $status = bms_normalize_user_status($status);
    if ($role === 'admin') {
        throw new RuntimeException('The installer creates the only admin account. Additional accounts must be commenters.');
    }
    $role = 'commenter';
    if (strlen($username) < 3) { throw new RuntimeException('Username must be at least 3 characters.'); }
    $displayName = bms_display_name_from_input($displayName);
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) { throw new RuntimeException('Enter a valid email address or leave it blank.'); }
    bms_validate_password_policy($password, $username, $email);
    $existing = bms_find_user_by_username_any($username);
    if ($existing) { throw new RuntimeException('That username is already taken.'); }
    if (bms_email_in_use($email)) { throw new RuntimeException(bms_email_in_use_message()); }
    $claim = bms_users_has_column('email_normalized');
    $stmt = bms_db()->prepare('INSERT INTO ' . bms_table('users') . ' (username, display_name, email, ' . ($claim ? 'email_normalized, ' : '') . 'email_verified_at, password_hash, role, status, created_at, updated_at) VALUES (:username, :display_name, :email, ' . ($claim ? ':email_normalized, ' : '') . ':email_verified_at, :password_hash, :role, :status, NOW(), NOW())');
    $params = [
        'username' => $username,
        'display_name' => $displayName,
        'email' => $email,
        'email_verified_at' => $markEmailVerified ? gmdate('Y-m-d H:i:s') : null,
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        'role' => $role,
        'status' => $status,
    ];
    if ($claim) {
        $params['email_normalized'] = $email !== '' ? $email : null;
    }
    try {
        $stmt->execute($params);
    } catch (PDOException $e) {
        if (bms_is_duplicate_email_claim_error($e)) {
            throw new RuntimeException(bms_email_in_use_message());
        }
        throw $e;
    }
    return bms_find_user_by_id_any((int)bms_db()->lastInsertId()) ?? [];
}

function bms_update_user_role_status(int $id, string $role, string $status): void
{
    $currentId = (int)(bms_current_user()['id'] ?? 0);
    $existing = bms_find_user_by_id_any($id);
    if (!$existing) {
        throw new RuntimeException('Account was not found.');
    }

    $existingRole = bms_normalize_role((string)($existing['role'] ?? 'commenter'));
    $role = $existingRole === 'admin' ? 'admin' : 'commenter';
    $status = bms_normalize_user_status($status);

    if ($id === $currentId && ($role !== 'admin' || $status !== 'active')) {
        throw new RuntimeException('You cannot remove your own active admin access.');
    }
    if ($existingRole === 'admin' && $status !== 'active' && bms_active_admin_count($id) < 1) {
        throw new RuntimeException('The site must keep one active admin account.');
    }

    $emailVerifiedSql = '';
    if ($status === 'active') {
        $emailVerifiedSql = ', email_verified_at = COALESCE(email_verified_at, NOW()), verification_token_hash = NULL, verification_token_expires_at = NULL';
    } elseif ($status === 'inactive') {
        // A deactivated account keeps no live verification or email-change link.
        $emailVerifiedSql = ', verification_token_hash = NULL, verification_token_expires_at = NULL' . bms_users_pending_email_clear_sql();
    }
    $pdo = bms_db();
    $startedTransaction = !$pdo->inTransaction() && $pdo->beginTransaction();
    try {
        $listed = bms_sitemap_listed_profile($id);
        $stmt = $pdo->prepare('UPDATE ' . bms_table('users') . ' SET role = :role, status = :status' . $emailVerifiedSql . ', updated_at = NOW() WHERE id = :id');
        $stmt->execute(['role' => $role, 'status' => $status, 'id' => $id]);
        bms_sitemap_profile_changed($id, $listed);
        bms_end_user_sessions_on_status_change($id, (string)($existing['status'] ?? ''), $status);
        if ($startedTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($startedTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Sign an account out everywhere when its status changes: every session
 * moves to a stale credential generation, every remembered device is
 * forgotten, its unused password reset links stop working, and an email
 * change waiting for confirmation is cancelled. Sessions, devices and
 * emailed links from before an account was deactivated or moved to Pending
 * must not come back when it is activated again.
 */
function bms_end_user_sessions_on_status_change(int $userId, string $previousStatus, string $newStatus): void
{
    if (bms_normalize_user_status($previousStatus) === bms_normalize_user_status($newStatus)) {
        return;
    }
    bms_bump_user_session_version($userId);
    bms_revoke_user_remember_tokens($userId);
    bms_retire_password_reset_links($userId);
    bms_cancel_pending_email_change($userId);
}

function bms_active_admin_count(?int $excludeUserId = null): int
{
    $sql = 'SELECT COUNT(*) FROM ' . bms_table('users') . " WHERE role = 'admin' AND status = 'active'";
    $params = [];
    if ($excludeUserId !== null && $excludeUserId > 0) {
        $sql .= ' AND id <> :exclude_id';
        $params['exclude_id'] = $excludeUserId;
    }
    $stmt = bms_db()->prepare($sql);
    $stmt->execute($params);
    return (int)$stmt->fetchColumn();
}

function bms_user_delete_reassign_targets(int $excludeUserId): array
{
    bms_require_installed();
    $stmt = bms_db()->prepare('SELECT id, username, display_name, role, status FROM ' . bms_table('users') . ' WHERE id <> :id AND status = :status ORDER BY display_name ASC, username ASC');
    $stmt->execute(['id' => $excludeUserId, 'status' => 'active']);
    return $stmt->fetchAll() ?: [];
}

function bms_admin_update_user_account(int $id, string $username, string $displayName, string $email, string $role, string $status, string $profileVisibility, bool $emailVerified, string $currentPassword = ''): array
{
    bms_require_capability('manage_users');
    $existing = bms_find_user_by_id_any($id);
    if (!$existing) {
        throw new RuntimeException('User was not found.');
    }

    $current = bms_current_user();
    $currentId = (int)($current['id'] ?? 0);
    if ($currentId < 1) {
        // This session was signed out after the permission check, as by Sign
        // out all other devices elsewhere.
        throw new RuntimeException('The account could not be updated. Sign in again and retry.');
    }
    $username = bms_normalize_username($username);
    $email = strtolower(trim($email));
    $existingRole = bms_normalize_role((string)($existing['role'] ?? 'commenter'));
    $role = $existingRole === 'admin' ? 'admin' : 'commenter';
    $status = bms_normalize_user_status($status);
    $profileVisibility = $profileVisibility === 'private' ? 'private' : 'public';

    if (strlen($username) < 3) {
        throw new RuntimeException('Username must be at least 3 characters.');
    }
    $displayName = bms_display_name_from_input($displayName);
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Enter a valid email address or leave it blank.');
    }

    $stmt = bms_db()->prepare('SELECT id FROM ' . bms_table('users') . ' WHERE username = :username AND id <> :id LIMIT 1');
    $stmt->execute(['username' => $username, 'id' => $id]);
    if ($stmt->fetchColumn() !== false) {
        throw new RuntimeException('That username is already taken.');
    }

    $wasActiveAdmin = $existingRole === 'admin' && (string)($existing['status'] ?? '') === 'active';
    $willRemainActiveAdmin = $role === 'admin' && $status === 'active';
    if ($wasActiveAdmin && !$willRemainActiveAdmin && bms_active_admin_count($id) < 1) {
        throw new RuntimeException('The site must keep one active admin account.');
    }
    if ($id === $currentId && ($role !== 'admin' || $status !== 'active')) {
        throw new RuntimeException('You cannot remove your own active admin access.');
    }

    $emailChanged = bms_normalize_email((string)($existing['email'] ?? '')) !== $email;
    $renamed = $username !== bms_normalize_username((string)($existing['username'] ?? ''));
    $ownAccount = $id === $currentId;
    if ($ownAccount && ($emailChanged || $renamed)) {
        // Changing your own recovery address, or the name you sign in with,
        // needs your password, wherever the change is made.
        bms_check_current_password($existing, $currentPassword, 'Enter your current password to change your own '
            . implode(' and ', array_filter([$renamed ? 'username' : '', $emailChanged ? 'email address' : ''])) . '.');
    }
    if ($emailChanged && bms_email_in_use($email, $id)) {
        throw new RuntimeException(bms_email_in_use_message());
    }

    $claimSql = '';
    $params = [
        'username' => $username,
        'display_name' => $displayName,
        'email' => $email,
        'role' => $role,
        'status' => $status,
        'profile_visibility' => $profileVisibility,
        'email_verified_at' => $emailVerified ? gmdate('Y-m-d H:i:s') : null,
        'id' => $id,
    ];
    if ($emailChanged && bms_users_has_column('email_normalized')) {
        $claimSql = ', email_normalized = :email_normalized' . bms_users_pending_email_clear_sql();
        $params['email_normalized'] = $email !== '' ? $email : null;
    }
    // Your own address or username changes only while your account is still
    // on the credential generation this request was checked against, as on Account
    // (bms_account_request_email_change()): a password change, a reset or
    // Sign out all other devices that lands while the password is checked
    // leaves the account as it was.
    $ownAddress = $emailChanged && $ownAccount;
    $versionSql = '';
    if ($ownAccount && ($emailChanged || $renamed) && bms_users_has_column('session_version')) {
        $versionSql = ' AND session_version = :session_version';
        $params['session_version'] = bms_user_session_version($current);
    }
    $nameSql = ':username';
    if ($ownAccount && $username === (string)($existing['username'] ?? '')) {
        // As it is stored by then: another request can have changed it.
        $nameSql = 'username';
        unset($params['username']);
    }
    $pdo = bms_db();
    $stmt = $pdo->prepare('UPDATE ' . bms_table('users') . ' SET username = ' . $nameSql . ', display_name = :display_name, email = :email' . $claimSql . ', role = :role, status = :status, profile_visibility = :profile_visibility, email_verified_at = :email_verified_at, verification_token_hash = NULL, verification_token_expires_at = NULL, updated_at = NOW() WHERE id = :id' . $versionSql);
    $startedTransaction = !$pdo->inTransaction() && $pdo->beginTransaction();
    try {
        $listed = bms_sitemap_listed_profile($id);
        $stmt->execute($params);
        if ($versionSql !== '' && $stmt->rowCount() < 1) {
            throw new RuntimeException('Your account could not be updated. Sign in again and retry.');
        }
        bms_sitemap_profile_changed($id, $listed);
        bms_end_user_sessions_on_status_change($id, (string)($existing['status'] ?? ''), $status);
        if ($emailChanged) {
            // A reset link sent to the earlier address stops working.
            bms_retire_password_reset_links($id);
        }
        if ($startedTransaction) {
            $pdo->commit();
        }
    } catch (PDOException $e) {
        if ($startedTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (bms_is_duplicate_email_claim_error($e)) {
            throw new RuntimeException(bms_email_in_use_message());
        }
        throw $e;
    } catch (Throwable $e) {
        if ($startedTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    if ($emailChanged) {
        bms_users_claim_unique_emails();
    }
    if ($ownAddress) {
        // Your own address changed here at once: the address it had is told,
        // as when a change made on Account is applied.
        require_once __DIR__ . '/registration.php';
        bms_account_send_email_change_notice($existing, $email !== '' ? 'changed' : 'removed');
    }

    $current = bms_current_user();
    if ($id === (int)($current['id'] ?? 0) && $role === 'admin') {
        bms_set_setting('author_name', $displayName);
    }

    return bms_find_user_by_id_any($id) ?? [];
}

function bms_admin_reset_user_password(int $id, string $password, string $confirmPassword, string $currentPassword = ''): void
{
    bms_require_capability('manage_users');
    // The session's account is read once: whether the reset is your own, the
    // current password it needs and the generation it holds to all come from
    // this read. A session signed out after the permission check, as by Sign
    // out all other devices elsewhere, resets nothing.
    $current = bms_current_user();
    $currentId = (int)($current['id'] ?? 0);
    if ($currentId < 1) {
        throw new RuntimeException('The account could not be updated. Sign in again and retry.');
    }
    $user = bms_find_user_by_id_any($id);
    if (!$user) {
        throw new RuntimeException('User was not found.');
    }
    // Resetting your own password needs your current password, as changing
    // it from Account does. Resetting another account's password does not.
    $resettingOwnPassword = $id === $currentId;
    if ($resettingOwnPassword) {
        $user = $current;
        bms_check_current_password($current, $currentPassword, 'Enter your current password to reset your own password.');
    }
    if ($password !== $confirmPassword) {
        throw new RuntimeException('Password and confirmation do not match.');
    }
    bms_validate_password_policy($password, (string)($user['username'] ?? ''), (string)($user['email'] ?? ''));

    // Every remembered device and unused reset link of the account is
    // forgotten, and an email change waiting for confirmation is cancelled.
    // Your own reset keeps this browser remembered, under a new cookie, as
    // the screen says.
    $pdo = bms_db();
    $startedTransaction = !$pdo->inTransaction() && $pdo->beginTransaction();
    try {
        $checked = bms_checked_generation($user);
        if (!$resettingOwnPassword && bms_users_has_column('session_version')) {
            // Another account's reset holds to this session's generation as
            // well: the two rows are locked in the order of their ids, and a
            // change of yours that landed since ends the reset. The account
            // it resets is held as it stands under the lock, so a change
            // that account made since it was read is reset over, as a reset
            // means to.
            $locked = $pdo->prepare('SELECT id, session_version FROM ' . bms_table('users') . ' WHERE id IN (:first, :second) ORDER BY id FOR UPDATE');
            $locked->execute(['first' => min($id, $currentId), 'second' => max($id, $currentId)]);
            $versions = [];
            foreach ($locked->fetchAll() ?: [] as $row) {
                $versions[(int)$row['id']] = max(1, (int)$row['session_version']);
            }
            bms_hold_to_checked_generation(($versions[$currentId] ?? null) === bms_user_session_version($current) ? 1 : 0);
            $checked = $versions[$id] ?? $checked;
        }
        $version = bms_store_user_password($id, $password, $checked);
        $cookie = bms_remember_renew_devices($id);
        bms_retire_password_reset_links($id);
        bms_cancel_pending_email_change($id);
        if ($startedTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($startedTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (!$resettingOwnPassword && $e instanceof BmsAccountChangedMeanwhile) {
            // Only a change of yours ends another account's reset. It says
            // so as the account editor's other answers do.
            throw new RuntimeException('The account could not be updated. Sign in again and retry.', 0, $e);
        }
        throw $e;
    }
    bms_remember_finish_renewal($id, $cookie);

    // Resetting your own password from Admin keeps this session signed in.
    bms_rebind_current_session($id, $version);
}

/**
 * Mark every password reset link of an account that has not been used as
 * used, so none of them sets a password any more. Each credential change
 * calls it: a new password, Sign out all other devices, a change of the
 * account's status, and a change of the account's email address.
 */
function bms_retire_password_reset_links(int $userId): void
{
    if ($userId < 1) {
        return;
    }
    bms_db()->prepare('UPDATE ' . bms_table('password_reset_tokens') . ' SET used_at = NOW() WHERE user_id = :user_id AND used_at IS NULL')
        ->execute(['user_id' => $userId]);
}

/**
 * Cancel an account's email change that waits for confirmation, so its link
 * no longer changes the address. A new password, Sign out all other
 * devices, a reset, a change of the account's status and the Cancel control
 * on Account and Admin → Account call it. Returns whether a change was
 * waiting.
 */
function bms_cancel_pending_email_change(int $userId): bool
{
    if ($userId < 1 || !bms_users_has_column('pending_email')) {
        return false;
    }
    $stmt = bms_db()->prepare('UPDATE ' . bms_table('users') . ' SET pending_email = NULL, pending_email_token_hash = NULL, pending_email_expires_at = NULL WHERE id = :id AND (pending_email IS NOT NULL OR pending_email_token_hash IS NOT NULL OR pending_email_expires_at IS NOT NULL)');
    $stmt->execute(['id' => $userId]);
    return $stmt->rowCount() > 0;
}

/**
 * Store a new password and move the account to a new credential generation
 * in one transaction, so every other session signed in with the old password
 * is signed out on its next request. Returns the new generation, or null
 * before the session-binding migration has run.
 *
 * With $checkedVersion, the generation the request was checked against, the
 * password is stored only while the account is still on it: when another
 * change has moved it since, nothing is stored and the change asks to sign
 * in again (bms_hold_to_checked_generation()).
 */
function bms_store_user_password(int $userId, string $password, ?int $checkedVersion = null): ?int
{
    $pdo = bms_db();
    $startedTransaction = !$pdo->inTransaction() && $pdo->beginTransaction();
    try {
        $sql = 'UPDATE ' . bms_table('users') . ' SET password_hash = :password_hash, updated_at = NOW() WHERE id = :id';
        $params = [
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'id' => $userId,
        ];
        if ($checkedVersion !== null) {
            $sql .= ' AND session_version = :checked_version';
            $params['checked_version'] = $checkedVersion;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        if ($checkedVersion !== null) {
            bms_hold_to_checked_generation($stmt->rowCount());
        }
        $version = bms_bump_user_session_version($userId, $checkedVersion);
        if ($startedTransaction) {
            $pdo->commit();
        }
        return $version;
    } catch (Throwable $e) {
        if ($startedTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Delete the account $id, once $confirmation is its username. What it owns
 * goes to the active account $reassignToUserId, or, for 0, to the one signed
 * in. With $trashComments, its comments move to Trash, kept under that
 * account; otherwise they stay as they are, under its name. The account's
 * pictures are deleted with it.
 *
 * @return array{comments:int,name:string} How many comments moved to Trash,
 *     or, without $trashComments, to the other account, without those in
 *     Trash before, and that account's name.
 */
function bms_admin_delete_user(int $id, int $reassignToUserId, string $confirmation, bool $trashComments = false): array
{
    bms_require_capability('manage_users');
    $user = bms_find_user_by_id_any($id);
    if (!$user) {
        throw new RuntimeException('User was not found.');
    }

    $currentId = (int)(bms_current_user()['id'] ?? 0);
    if ($id === $currentId) {
        throw new RuntimeException('You cannot delete your own account while signed in.');
    }

    $username = (string)($user['username'] ?? '');
    if (bms_normalize_username($confirmation) !== bms_normalize_username($username)) {
        throw new RuntimeException('Type the username exactly to confirm account deletion.');
    }

    $isActiveAdmin = bms_normalize_role((string)($user['role'] ?? 'commenter')) === 'admin' && (string)($user['status'] ?? '') === 'active';
    if ($isActiveAdmin && bms_active_admin_count($id) < 1) {
        throw new RuntimeException('The site must keep one active admin account.');
    }

    $reassignToUserId = max(0, $reassignToUserId);
    if ($reassignToUserId === $id) {
        throw new RuntimeException('Choose a different account for reassigned content.');
    }
    $reassignTargetId = $currentId > 0 ? $currentId : null;
    $target = bms_current_user();
    if ($reassignToUserId > 0) {
        $target = bms_find_user_by_id_any($reassignToUserId);
        if (!$target || (string)($target['status'] ?? '') !== 'active') {
            throw new RuntimeException('Choose an active account for reassigned content.');
        }
        $reassignTargetId = (int)$target['id'];
    }

    $pdo = bms_db();
    $profileCoverPath = '';
    $profilePhotoPaths = [];
    try {
        $profileStmt = $pdo->prepare('SELECT cover_image_path, profile_photos_json FROM ' . bms_table('user_profiles') . ' WHERE user_id = :id LIMIT 1');
        $profileStmt->execute(['id' => $id]);
        $profileRow = $profileStmt->fetch();
        if (is_array($profileRow)) {
            $profileCoverPath = (string)($profileRow['cover_image_path'] ?? '');
            $profilePhotos = json_decode((string)($profileRow['profile_photos_json'] ?? '[]'), true);
            if (is_array($profilePhotos)) {
                foreach ($profilePhotos as $photo) {
                    if (is_array($photo) && trim((string)($photo['path'] ?? '')) !== '') {
                        $profilePhotoPaths[] = (string)$photo['path'];
                    }
                }
            }
        }
    } catch (Throwable $e) {
        $profilePhotoPaths = [];
        try {
            $profileStmt = $pdo->prepare('SELECT cover_image_path FROM ' . bms_table('user_profiles') . ' WHERE user_id = :id LIMIT 1');
            $profileStmt->execute(['id' => $id]);
            $profileCoverPath = (string)($profileStmt->fetchColumn() ?: '');
        } catch (Throwable $fallbackError) {
            $profileCoverPath = '';
        }
    }

    $pdo->beginTransaction();
    try {
        $updates = [
            ['posts', 'author_id'],
            ['revisions', 'author_id'],
            ['media', 'uploaded_by'],
            ['trash', 'original_author_id'],
            ['trash', 'deleted_by'],
        ];
        foreach ($updates as [$table, $column]) {
            try {
                $stmt = $pdo->prepare('UPDATE ' . bms_table($table) . ' SET ' . $column . ' = :target WHERE ' . $column . ' = :id');
                $stmt->execute(['target' => $reassignTargetId, 'id' => $id]);
            } catch (Throwable $e) {
                // Optional/legacy tables or columns should not block deletion cleanup.
            }
        }

        // An account that goes leaves no comment without one.
        $held = $pdo->prepare('SELECT COUNT(*) FROM ' . bms_table('comments') . " WHERE user_id = :id AND status <> 'trash'");
        $held->execute(['id' => $id]);
        $comments = (int)$held->fetchColumn();
        $stmt = $pdo->prepare('UPDATE ' . bms_table('comments') . ' SET ' . ($trashComments ? "updated_at = IF(status = 'trash', updated_at, NOW()), status = 'trash', " : '') . 'user_id = :target WHERE user_id = :id');
        $stmt->execute(['target' => $reassignTargetId, 'id' => $id]);

        // What the account's composer kept goes with it (bms_composer_kept()).
        require_once __DIR__ . '/composer.php';
        $stmt = $pdo->prepare('DELETE FROM ' . bms_table('autosaves') . ' WHERE user_id = ? AND draft_key = ?');
        $stmt->execute([$id, BMS_COMPOSER_RECORD]);

        $nullUpdates = [
            ['autosaves', 'user_id'],
            ['registration_invites', 'created_by'],
            ['password_reset_tokens', 'user_id'],
            ['api_tokens', 'created_by'],
        ];
        foreach ($nullUpdates as [$table, $column]) {
            try {
                $stmt = $pdo->prepare('UPDATE ' . bms_table($table) . ' SET ' . $column . ' = NULL WHERE ' . $column . ' = :id');
                $stmt->execute(['id' => $id]);
            } catch (Throwable $e) {
                // Optional/legacy tables or NOT NULL columns should not block core account deletion.
            }
        }

        try {
            $stmt = $pdo->prepare('DELETE FROM ' . bms_table('password_reset_tokens') . ' WHERE user_id = :id');
            $stmt->execute(['id' => $id]);
        } catch (Throwable $e) {
            // Cleanup-only.
        }

        try {
            $stmt = $pdo->prepare('DELETE FROM ' . bms_table('user_profiles') . ' WHERE user_id = :id');
            $stmt->execute(['id' => $id]);
        } catch (Throwable $e) {
            // Profile identity table is optional on pre-migration installs.
        }

        $listed = bms_sitemap_listed_profile($id);
        $stmt = $pdo->prepare('DELETE FROM ' . bms_table('users') . ' WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        bms_sitemap_profile_changed($id, $listed);

        // The account's remembered devices go with it. The account row goes
        // first, so a sign-in that would remember a device waits for this
        // and then finds no account (bms_create_remember_token()).
        $stmt = $pdo->prepare('DELETE FROM ' . bms_table('remember_tokens') . ' WHERE user_id = :id');
        $stmt->execute(['id' => $id]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    // An address the deleted account shared may now belong to one account.
    bms_users_claim_unique_emails();

    if (function_exists('bms_profile_image_delete_file')) {
        bms_profile_image_delete_file((string)($user['avatar_path'] ?? ''), 'avatar');
        if ($profileCoverPath !== '') {
            bms_profile_image_delete_file($profileCoverPath, 'cover');
        }
        foreach ($profilePhotoPaths as $profilePhotoPath) {
            bms_profile_image_delete_file((string)$profilePhotoPath, 'photo', $id);
        }
        bms_profile_image_empty_folders($id);
    }
    return ['comments' => $comments, 'name' => trim((string)($target['display_name'] ?? '')) ?: (string)($target['username'] ?? '')];
}
