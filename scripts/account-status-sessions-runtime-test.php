<?php
/**
 * Account status and sessions: HTTP regression test (Work 51).
 *
 * A Commenter signs in on two devices of a disposable install, one of them
 * remembered. The owner then changes the account's status through Admin →
 * Accounts (Deactivate, Approve, and the status menu) and through the
 * account editor. Every change away from active, and every reactivation,
 * moves the account to a new credential generation and forgets its
 * remembered devices, so neither device is signed in when the account is
 * active again; the Commenter signs in again with the password. Saving the
 * account without changing its status signs nobody out.
 *
 * BMS_ACCOUNT_STATUS_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit. Requires BMS_DB_HOST,
 * BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and BMS_DB_DANGER_RESET=1. Only
 * random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_ACCOUNT_STATUS_TEST_SOURCE') ?: dirname(__DIR__);
const STATUS_READER_PASSWORD = 'Reader-Status-Pass-51!';

/** Sign the Commenter in at /account.php and return the cookies. */
function status_reader_login(string $site, bool $remember): array
{
    $jar = [];
    $page = bts_request($site, '/account.php', $jar);
    $form = ['csrf_token' => bts_token($page['body']), 'action' => 'login', 'username' => 'reader', 'password' => STATUS_READER_PASSWORD];
    if ($remember) {
        $form['remember_me'] = '1';
    }
    $response = bts_request($site, '/account.php', $jar, $form);
    if ($response['status'] !== 302) {
        throw new RuntimeException('The Commenter could not sign in (HTTP ' . $response['status'] . ').');
    }
    return $jar;
}

/** Two devices: a plain session, and a remembered device that returns without its session. */
function status_reader_devices(string $site): array
{
    $session = status_reader_login($site, false);
    $remembered = status_reader_login($site, true);
    return ['session' => $session, 'remembered' => ['bms_remember' => (string)($remembered['bms_remember'] ?? '')]];
}

function status_signed_in(string $site, array &$jar): bool
{
    $page = bts_request($site, '/account.php', $jar);
    return str_contains($page['body'], 'Your account') && !str_contains($page['body'], '<h1>Sign in</h1>');
}

/**
 * True when the remembered device alone signs in. Each use replaces its
 * token, so the device keeps the new one, and never the session it got.
 */
function status_remembered_signs_in(string $site, array &$device): bool
{
    $jar = $device;
    $signedIn = status_signed_in($site, $jar);
    $device = ['bms_remember' => (string)($jar['bms_remember'] ?? '')];
    return $signedIn;
}

function status_reader(string $site): array
{
    return bts_row($site, 'users', 'username = ?', ['reader']);
}

function status_tokens(string $site, int $userId): int
{
    $stmt = bts_pdo()->prepare('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . 'remember_tokens` WHERE user_id = ?');
    $stmt->execute([$userId]);
    return (int)$stmt->fetchColumn();
}

/** An Admin → Accounts row action. */
function status_accounts_action(string $site, array &$owner, array $form): void
{
    $page = bts_request($site, '/admin/users.php', $owner);
    $result = bts_request($site, '/admin/users.php', $owner, ['csrf_token' => bts_token($page['body'])] + $form);
    if ($result['status'] !== 302) {
        throw new RuntimeException('The Accounts action answered HTTP ' . $result['status'] . '.');
    }
}

/** Save the account editor with $changes. */
function status_editor_save(string $site, array &$owner, int $userId, array $changes): void
{
    $page = bts_request($site, '/admin/user-edit.php?id=' . $userId, $owner);
    $fields = bts_form_fields($page['body'], 'value="update_account"');
    $result = bts_request($site, '/admin/user-edit.php?id=' . $userId, $owner, array_merge($fields, $changes));
    if ($result['status'] !== 302) {
        throw new RuntimeException('The account editor answered HTTP ' . $result['status'] . '.');
    }
}

bts_section('Account status changes end sessions and remembered devices', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    bts_run($site, <<<'PHP'
        $pdo->prepare('INSERT INTO `' . $prefix . "users` (username, display_name, email, email_verified_at, password_hash, role, status, created_at, updated_at) VALUES ('reader', 'Reader', 'reader@example.test', UTC_TIMESTAMP(), ?, 'commenter', 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([password_hash((string)$arguments['password'], PASSWORD_DEFAULT)]);
        bts_out(['reader' => (int)$pdo->lastInsertId()]);
        PHP, ['password' => STATUS_READER_PASSWORD]);
    $owner = bts_login($site);
    $reader = status_reader($site);
    $userId = (int)$reader['id'];

    $rounds = [
        'Admin → Accounts Deactivate, then Approve' => [['action' => 'deactivate', 'user_id' => $userId], ['action' => 'approve', 'user_id' => $userId]],
        'Admin → Accounts status menu: Pending, then Active' => [['action' => 'set_status', 'user_id' => $userId, 'status' => 'pending'], ['action' => 'set_status', 'user_id' => $userId, 'status' => 'active']],
        'the account editor: Inactive, then Active' => [['status' => 'inactive'], ['status' => 'active']],
    ];
    foreach ($rounds as $label => [$away, $back]) {
        $devices = status_reader_devices($site);
        bts_check(status_signed_in($site, $devices['session']) && status_remembered_signs_in($site, $devices['remembered']), $label . ': the Commenter is signed in on both devices');
        $before = (int)(status_reader($site)['session_version'] ?? 0);

        str_starts_with($label, 'the account editor') ? status_editor_save($site, $owner, $userId, $away) : status_accounts_action($site, $owner, $away);
        $away = status_reader($site);
        bts_check((string)$away['status'] !== 'active' && (int)$away['session_version'] > $before && status_tokens($site, $userId) === 0,
            $label . ': moving the account away from active starts a new credential generation and forgets its remembered devices (version ' . $before . ' to ' . (int)$away['session_version'] . ', ' . status_tokens($site, $userId) . ' remembered)');

        str_starts_with($label, 'the account editor') ? status_editor_save($site, $owner, $userId, $back) : status_accounts_action($site, $owner, $back);
        $active = status_reader($site);
        bts_check((string)$active['status'] === 'active' && (int)$active['session_version'] > (int)$away['session_version'], $label . ': reactivation starts another credential generation');
        bts_check(!status_signed_in($site, $devices['session']), $label . ': the earlier session is not signed in after reactivation');
        bts_check(!status_remembered_signs_in($site, $devices['remembered']), $label . ': the remembered device is not signed in after reactivation');
        $again = status_reader_login($site, false);
        bts_check(status_signed_in($site, $again), $label . ': the Commenter signs in again with the password');
    }

    // Saving the account with its status unchanged signs nobody out.
    $devices = status_reader_devices($site);
    $before = (int)(status_reader($site)['session_version'] ?? 0);
    status_editor_save($site, $owner, $userId, ['display_name' => 'Reader Renamed']);
    bts_check((int)(status_reader($site)['session_version'] ?? 0) === $before && status_signed_in($site, $devices['session']) && status_remembered_signs_in($site, $devices['remembered']),
        'Saving the account without a status change keeps both devices signed in');
    bts_site_stop($site);
});

bts_finish('Account status sessions test');
