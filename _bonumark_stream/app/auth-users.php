<?php

/**
 * Users: finding a user, the users table's columns, email addresses and
 * keeping them unique, and the guest user. auth.php loads this file.
 */

require_once __DIR__ . '/auth.php';

function bms_find_user_by_username(string $username): ?array
{
    bms_require_installed();
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('users') . ' WHERE username = :username AND status = :status LIMIT 1');
    $stmt->execute([
        'username' => bms_normalize_username($username),
        'status' => 'active',
    ]);
    $user = $stmt->fetch();
    return is_array($user) ? $user : null;
}

function bms_find_user_by_username_any(string $username): ?array
{
    bms_require_installed();
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('users') . ' WHERE username = :username LIMIT 1');
    $stmt->execute(['username' => bms_normalize_username($username)]);
    $user = $stmt->fetch();
    return is_array($user) ? $user : null;
}

/**
 * The account with status $status that a person names when they ask for a
 * password reset or a new verification email. Text that holds an @ names an
 * email address and is matched against addresses only; any other text names
 * a username and is matched against usernames only. When earlier versions
 * let several accounts share an address, the oldest is chosen, so the same
 * request always reaches the same account.
 */
function bms_find_user_by_username_or_email(string $text, string $status): ?array
{
    $text = trim($text);
    if ($text === '') {
        return null;
    }
    if (str_contains($text, '@')) {
        $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('users') . ' WHERE email = :email AND status = :status ORDER BY id ASC LIMIT 1');
        $stmt->execute(['email' => bms_normalize_email($text), 'status' => $status]);
    } else {
        $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('users') . ' WHERE username = :username AND status = :status ORDER BY id ASC LIMIT 1');
        $stmt->execute(['username' => bms_normalize_username($text), 'status' => $status]);
    }
    $user = $stmt->fetch();
    return is_array($user) ? $user : null;
}

function bms_find_user_by_id(int|string $id): ?array
{
    bms_require_installed();
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('users') . ' WHERE id = :id AND status = :status LIMIT 1');
    $stmt->execute(['id' => (int)$id, 'status' => 'active']);
    $user = $stmt->fetch();
    return is_array($user) ? $user : null;
}

function bms_find_user_by_id_any(int|string $id): ?array
{
    bms_require_installed();
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('users') . ' WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => (int)$id]);
    $user = $stmt->fetch();
    return is_array($user) ? $user : null;
}

/**
 * Columns of the users table, read once per request. Code that writes a column
 * added by a later migration checks here first, so sign-in and the upgrade
 * screens keep working while an interrupted upgrade waits to be resumed.
 *
 * @return array<string,true>
 */
function bms_users_columns(): array
{
    static $columns = null;
    if (is_array($columns)) {
        return $columns;
    }
    try {
        $found = [];
        foreach (bms_db()->query('SHOW COLUMNS FROM ' . bms_table('users'))->fetchAll() as $row) {
            $found[(string)($row['Field'] ?? '')] = true;
        }
        $columns = $found;
        return $columns;
    } catch (Throwable $e) {
        bms_public_route_keeps_failure($e);
        return [];
    }
}

function bms_users_has_column(string $column): bool
{
    return isset(bms_users_columns()[$column]);
}

function bms_normalize_email(string $email): string
{
    return strtolower(trim($email));
}

/**
 * True when another account already uses this address: either its unique
 * claim, or an unclaimed address that earlier versions allowed to be shared.
 */
function bms_email_in_use(string $email, int $exceptUserId = 0): bool
{
    $email = bms_normalize_email($email);
    if ($email === '') {
        return false;
    }
    $sql = 'SELECT id FROM ' . bms_table('users') . ' WHERE id <> :id AND (email = :email';
    $params = ['id' => $exceptUserId, 'email' => $email];
    if (bms_users_has_column('email_normalized')) {
        $sql .= ' OR email_normalized = :claim';
        $params['claim'] = $email;
    }
    $stmt = bms_db()->prepare($sql . ') LIMIT 1');
    $stmt->execute($params);
    return $stmt->fetchColumn() !== false;
}

function bms_email_in_use_message(): string
{
    return 'That email address is already in use by another account.';
}

function bms_is_duplicate_email_claim_error(Throwable $e): bool
{
    return $e instanceof PDOException
        && (string)$e->getCode() === '23000'
        && str_contains((string)$e->getMessage(), 'email_normalized');
}

/**
 * Claim every address that exactly one account holds and nobody has claimed
 * yet. Addresses shared by several accounts stay unclaimed until the owner
 * resolves them; System Check lists those accounts.
 */
function bms_users_claim_unique_emails(): void
{
    if (!bms_users_has_column('email_normalized')) {
        return;
    }
    $table = bms_table('users');
    try {
        bms_db()->exec('UPDATE ' . $table . ' u INNER JOIN (SELECT LOWER(TRIM(email)) AS normalized_email FROM ' . $table . " WHERE TRIM(email) <> '' GROUP BY LOWER(TRIM(email)) HAVING COUNT(*) = 1) single ON single.normalized_email = LOWER(TRIM(u.email)) LEFT JOIN (SELECT email_normalized AS claimed_email FROM " . $table . ' WHERE email_normalized IS NOT NULL GROUP BY email_normalized) claimed ON claimed.claimed_email = single.normalized_email SET u.email_normalized = single.normalized_email WHERE u.email_normalized IS NULL AND claimed.claimed_email IS NULL');
    } catch (Throwable $e) {
        // Claims are an index over the stored addresses; the next account
        // change retries. The email check above still blocks new duplicates.
        error_log('Bonumark Stream email claim refresh failed: ' . $e->getMessage());
    }
}

/**
 * Groups of accounts that share one email address, for System Check.
 *
 * @return list<list<string>> usernames per shared address
 */
function bms_users_shared_email_groups(): array
{
    $table = bms_table('users');
    $stmt = bms_db()->query('SELECT LOWER(TRIM(email)) AS normalized_email, username FROM ' . $table . " WHERE TRIM(email) <> '' AND LOWER(TRIM(email)) IN (SELECT shared.normalized_email FROM (SELECT LOWER(TRIM(email)) AS normalized_email FROM " . $table . " WHERE TRIM(email) <> '' GROUP BY LOWER(TRIM(email)) HAVING COUNT(*) > 1) shared) ORDER BY normalized_email ASC, id ASC");
    $groups = [];
    foreach ($stmt->fetchAll() ?: [] as $row) {
        $groups[(string)$row['normalized_email']][] = (string)$row['username'];
    }
    return array_values($groups);
}

/** SQL assignments that cancel a pending email change, when supported. */
function bms_users_pending_email_clear_sql(): string
{
    return bms_users_has_column('pending_email')
        ? ', pending_email = NULL, pending_email_token_hash = NULL, pending_email_expires_at = NULL'
        : '';
}

function bms_guest_user(): array
{
    return [
        'id' => 0,
        'username' => '',
        'display_name' => 'Guest',
        'email' => '',
        'role' => 'guest',
        'status' => 'guest',
    ];
}
