<?php
/**
 * Remembered devices: HTTP regression test (Work 55B).
 *
 * A Commenter and the owner sign in on two remembered devices of a
 * disposable install. Changing the password from one device, on the account
 * page, in Admin → Account, or by resetting your own password in the account
 * editor, keeps that device remembered, as each screen promises, and forgets
 * the other device. Resetting another account's password forgets every
 * device that account remembered.
 *
 * A remembered device is bound to its browser family and platform: a
 * browser update keeps it signed in, and its cookie in another browser or on
 * another platform does not sign in. A device remembered before the upgrade,
 * stored with the hash of its whole User-Agent, still signs in from that
 * browser and is bound to the family and platform on that first use.
 *
 * BMS_REMEMBER_TEST_SOURCE optionally selects the application tree to test,
 * for example a checkout of an earlier commit. Requires BMS_DB_HOST,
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

$source = (string)getenv('BMS_REMEMBER_TEST_SOURCE') ?: dirname(__DIR__);
const RM_READER_PASSWORD = 'Reader-Remember-Pass-55!';
const RM_CHROME_WINDOWS = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
const RM_FIREFOX_LINUX = 'Mozilla/5.0 (X11; Ubuntu; Linux x86_64; rv:120.0) Gecko/20100101 Firefox/120.0';

/** Sign in on the account page as a new device and return its cookies. */
function rm_account_login(string $site, string $username, string $password, string $agent): array
{
    $jar = [];
    $page = bts_request($site, '/account.php', $jar, null, ['user_agent' => $agent]);
    $response = bts_request($site, '/account.php', $jar, ['csrf_token' => bts_token($page['body']), 'action' => 'login', 'username' => $username, 'password' => $password, 'remember_me' => '1'], ['user_agent' => $agent]);
    if ($response['status'] !== 302 || (string)($jar['bms_remember'] ?? '') === '') {
        throw new RuntimeException('Could not sign in and remember ' . $username . ' (HTTP ' . $response['status'] . ').');
    }
    return $jar;
}

/** Sign in through Admin as a new device and return its cookies. */
function rm_admin_login(string $site, string $password, string $agent): array
{
    $jar = [];
    $page = bts_request($site, '/admin/login.php', $jar, null, ['user_agent' => $agent]);
    $response = bts_request($site, '/admin/login.php', $jar, ['csrf_token' => bts_token($page['body']), 'username' => 'owner', 'password' => $password, 'remember_me' => '1'], ['user_agent' => $agent]);
    if ($response['status'] !== 302 || (string)($jar['bms_remember'] ?? '') === '') {
        throw new RuntimeException('Could not sign in and remember the owner (HTTP ' . $response['status'] . ').');
    }
    return $jar;
}

/** The remembered-device cookie of a jar, without the session it signed in with. */
function rm_device(array $jar): array
{
    return ['bms_remember' => (string)($jar['bms_remember'] ?? '')];
}

/**
 * True when the remembered device alone signs in, as a browser that was
 * closed and opened again. Each use replaces its validator, so the device
 * keeps the cookie it was given.
 */
function rm_remembered_signs_in(string $site, array &$device, string $agent, bool $admin = false): bool
{
    if ((string)($device['bms_remember'] ?? '') === '') {
        return false;
    }
    $jar = $device;
    if ($admin) {
        $signedIn = bts_request($site, '/admin/index.php', $jar, null, ['user_agent' => $agent])['status'] === 200;
    } else {
        $page = bts_request($site, '/account.php', $jar, null, ['user_agent' => $agent]);
        $signedIn = str_contains($page['body'], 'Your account') && !str_contains($page['body'], '<h1>Sign in</h1>');
    }
    $device = rm_device($jar);
    return $signedIn;
}

/** The selector half of a remembered-device cookie, which PHP sends URL-encoded. */
function rm_selector(array $device): string
{
    return explode(':', rawurldecode((string)($device['bms_remember'] ?? '')), 2)[0];
}

/** The selectors of an account's remembered devices. */
function rm_selectors(string $site, int $userId): array
{
    $statement = bts_pdo()->prepare('SELECT selector FROM `' . bts_site($site)['prefix'] . 'remember_tokens` WHERE user_id = ? ORDER BY id');
    $statement->execute([$userId]);
    return array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
}

/** The text of the first Admin notice on a page, or ''. */
function rm_flash(string $html): string
{
    return preg_match('/<div class="flash notice (?:success|error|warning|info)"[^>]*>.*?<p>(.*?)<\/p>/s', $html, $match) === 1 ? trim(html_entity_decode(strip_tags($match[1]), ENT_QUOTES, 'UTF-8')) : '';
}

/** A disposable site with the owner and one Commenter, and the Commenter's ID. */
function rm_site(string $source): array
{
    $site = bts_site_start(['source' => $source, 'config' => ['remember_login_enabled' => '1', 'remember_login_days' => '30']]);
    $readerId = (int)bts_run($site, <<<'PHP'
        $pdo->prepare('INSERT INTO `' . $prefix . "users` (username, display_name, email, email_verified_at, password_hash, role, status, created_at, updated_at) VALUES ('reader', 'Reader', 'reader@example.test', UTC_TIMESTAMP(), ?, 'commenter', 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([password_hash((string)$arguments['password'], PASSWORD_DEFAULT)]);
        bts_out((int)$pdo->lastInsertId());
        PHP, ['password' => RM_READER_PASSWORD]);
    $ownerId = (int)(bts_row($site, 'users', 'username = ?', ['owner'])['id'] ?? 0);
    return [$site, $ownerId, $readerId];
}

bts_section('A password change keeps this browser remembered', static function () use ($source): void {
    [$site, $ownerId, $readerId] = rm_site($source);
    $other = RM_FIREFOX_LINUX;
    $here = RM_CHROME_WINDOWS;

    // The account page.
    $thisBrowser = rm_account_login($site, 'reader', RM_READER_PASSWORD, $here);
    $otherDevice = rm_device(rm_account_login($site, 'reader', RM_READER_PASSWORD, $other));
    $thisDevice = rm_device($thisBrowser);
    bts_check(count(rm_selectors($site, $readerId)) === 2, 'Account page: the Commenter has two remembered devices');
    $page = bts_request($site, '/account.php', $thisBrowser, null, ['user_agent' => $here]);
    $newPassword = 'Reader-Changed-Pass-55!';
    $changed = bts_request($site, '/account.php', $thisBrowser, ['csrf_token' => bts_token($page['body']), 'action' => 'password', 'current_password' => RM_READER_PASSWORD, 'new_password' => $newPassword, 'confirm_password' => $newPassword], ['user_agent' => $here]);
    bts_check(str_contains($changed['body'], 'Password updated.'), 'Account page: the password change succeeds');
    $thisDevice = ['bms_remember' => (string)($thisBrowser['bms_remember'] ?? '')];
    bts_check(rm_selectors($site, $readerId) === [rm_selector($thisDevice)], 'Account page: only this browser stays remembered (' . count(rm_selectors($site, $readerId)) . ' remembered)');
    bts_check(rm_remembered_signs_in($site, $thisDevice, $here), 'Account page: this browser is signed in again by its remembered device after the browser is closed');
    bts_check(!rm_remembered_signs_in($site, $otherDevice, $other), 'Account page: the other remembered device is signed out');

    // Admin → Account.
    $thisBrowser = rm_admin_login($site, BTS_OWNER_PASSWORD, $here);
    $otherDevice = rm_device(rm_admin_login($site, BTS_OWNER_PASSWORD, $other));
    $page = bts_request($site, '/admin/user.php', $thisBrowser, null, ['user_agent' => $here]);
    $ownerPassword = 'Owner-Changed-Pass-55!';
    bts_request($site, '/admin/user.php', $thisBrowser, ['csrf_token' => bts_token($page['body']), 'action' => 'password', 'current_password' => BTS_OWNER_PASSWORD, 'new_password' => $ownerPassword, 'confirm_password' => $ownerPassword], ['user_agent' => $here]);
    $after = bts_request($site, '/admin/user.php', $thisBrowser, null, ['user_agent' => $here]);
    bts_check(str_contains(rm_flash($after['body']), 'Password updated.'), 'Admin → Account: the password change succeeds (' . rm_flash($after['body']) . ')');
    $thisDevice = rm_device($thisBrowser);
    bts_check(rm_selectors($site, $ownerId) === [rm_selector($thisDevice)], 'Admin → Account: only this browser stays remembered (' . count(rm_selectors($site, $ownerId)) . ' remembered)');
    bts_check(rm_remembered_signs_in($site, $thisDevice, $here, true), 'Admin → Account: this browser is signed in again by its remembered device');
    bts_check(!rm_remembered_signs_in($site, $otherDevice, $other, true), 'Admin → Account: the other remembered device is signed out');

    // Resetting your own password in the account editor.
    $thisBrowser = rm_admin_login($site, $ownerPassword, $here);
    $otherDevice = rm_device(rm_admin_login($site, $ownerPassword, $other));
    $editor = '/admin/user-edit.php?id=' . $ownerId;
    $page = bts_request($site, $editor, $thisBrowser, null, ['user_agent' => $here]);
    $resetPassword = 'Owner-Reset-Pass-55!';
    bts_request($site, $editor, $thisBrowser, ['csrf_token' => bts_token($page['body']), 'action' => 'reset_password', 'user_id' => (string)$ownerId, 'new_password' => $resetPassword, 'confirm_password' => $resetPassword, 'reset_current_password' => $ownerPassword], ['user_agent' => $here]);
    $after = bts_request($site, $editor, $thisBrowser, null, ['user_agent' => $here]);
    bts_check(str_contains(rm_flash($after['body']), 'Password reset.'), 'Account editor: resetting your own password succeeds (' . rm_flash($after['body']) . ')');
    $thisDevice = rm_device($thisBrowser);
    bts_check(rm_selectors($site, $ownerId) === [rm_selector($thisDevice)], 'Account editor: only this browser stays remembered after resetting your own password (' . count(rm_selectors($site, $ownerId)) . ' remembered)');
    bts_check(rm_remembered_signs_in($site, $thisDevice, $here, true), 'Account editor: this browser is signed in again by its remembered device');
    bts_check(!rm_remembered_signs_in($site, $otherDevice, $other, true), 'Account editor: the other remembered device is signed out');

    // Resetting another account's password forgets every device it remembered.
    $readerDevice = rm_device(rm_account_login($site, 'reader', $newPassword, $here));
    $editor = '/admin/user-edit.php?id=' . $readerId;
    $page = bts_request($site, $editor, $thisBrowser, null, ['user_agent' => $here]);
    $temporary = 'Reader-Temporary-Pass-55!';
    bts_request($site, $editor, $thisBrowser, ['csrf_token' => bts_token($page['body']), 'action' => 'reset_password', 'user_id' => (string)$readerId, 'new_password' => $temporary, 'confirm_password' => $temporary], ['user_agent' => $here]);
    bts_check(rm_selectors($site, $readerId) === [] && !rm_remembered_signs_in($site, $readerDevice, $here), 'Account editor: resetting another account\'s password forgets every device it remembered');
    bts_check(rm_selectors($site, $ownerId) === [rm_selector($thisDevice)], 'Account editor: resetting another account\'s password leaves the owner\'s remembered device alone');
});

bts_section('A browser update keeps a device remembered; another browser does not', static function () use ($source): void {
    [$site, , $readerId] = rm_site($source);
    $chrome120 = RM_CHROME_WINDOWS;
    $chrome131 = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.6778.86 Safari/537.36';
    $chrome132 = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/132.0.0.0 Safari/537.36';

    $device = rm_device(rm_account_login($site, 'reader', RM_READER_PASSWORD, $chrome120));
    bts_check(rm_remembered_signs_in($site, $device, $chrome131), 'After Chrome updates from 120 to 131, the remembered device still signs in');
    bts_check(rm_remembered_signs_in($site, $device, $chrome132), 'After the next update, to 132, it still signs in');

    $device = rm_device(rm_account_login($site, 'reader', RM_READER_PASSWORD, $chrome120));
    $selector = rm_selector($device);
    bts_check(!rm_remembered_signs_in($site, $device, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:121.0) Gecko/20100101 Firefox/121.0'), 'Its cookie in Firefox on the same computer does not sign in');
    bts_check(!in_array($selector, rm_selectors($site, $readerId), true), 'A cookie used from another browser family is forgotten');

    $device = rm_device(rm_account_login($site, 'reader', RM_READER_PASSWORD, $chrome120));
    bts_check(!rm_remembered_signs_in($site, $device, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36 Edg/120.0.2210.91'), 'Its cookie in Edge, which also names Chrome, does not sign in');

    $device = rm_device(rm_account_login($site, 'reader', RM_READER_PASSWORD, $chrome120));
    bts_check(!rm_remembered_signs_in($site, $device, 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36'), 'Its cookie in Chrome on another platform does not sign in');

    $iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_1_2 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.1.2 Mobile/15E148 Safari/604.1';
    $device = rm_device(rm_account_login($site, 'reader', RM_READER_PASSWORD, $iphone));
    bts_check(rm_remembered_signs_in($site, $device, str_replace(['17_1_2', '17.1.2'], ['18_2', '18.2'], $iphone)), 'After an iOS update, Safari on the iPhone still signs in');
});

bts_section('A device remembered before the upgrade keeps working', static function () use ($source): void {
    [$site, , $readerId] = rm_site($source);
    // Devices remembered by earlier versions are stored with the hash of the
    // whole User-Agent.
    $store = static function (string $agent) use ($site, $readerId): array {
        $cookie = (string)bts_run($site, <<<'PHP'
            $selector = bin2hex(random_bytes(12));
            $validator = bin2hex(random_bytes(32));
            $pdo->prepare('INSERT INTO `' . $prefix . 'remember_tokens` (user_id, selector, token_hash, user_agent_hash, expires_at, created_at) VALUES (?, ?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 DAY), UTC_TIMESTAMP())')
                ->execute([(int)$arguments['user'], $selector, hash('sha256', $validator), hash('sha256', (string)$arguments['agent'] . '|' . (string)(bms_config()['security_salt'] ?? 'bonumark'))]);
            bts_out($selector . ':' . $validator);
            PHP, ['user' => $readerId, 'agent' => $agent]);
        return ['bms_remember' => rawurlencode($cookie)];
    };
    $hash = static function (string $selector) use ($site): string {
        return (string)(bts_row($site, 'remember_tokens', 'selector = ?', [$selector])['user_agent_hash'] ?? '');
    };

    $device = $store(RM_CHROME_WINDOWS);
    $selector = rm_selector($device);
    $before = $hash($selector);
    bts_check(rm_remembered_signs_in($site, $device, RM_CHROME_WINDOWS), 'A device remembered before the upgrade signs in from the same browser');
    bts_check($hash($selector) !== '' && $hash($selector) !== $before, 'Its first use binds it to the browser family and platform');
    bts_check(rm_remembered_signs_in($site, $device, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.6778.86 Safari/537.36'), 'After that, a browser update keeps it signed in');

    $device = $store(RM_CHROME_WINDOWS);
    bts_check(!rm_remembered_signs_in($site, $device, RM_FIREFOX_LINUX), 'A device remembered before the upgrade does not sign in from another browser');
});

bts_finish('Remembered devices runtime test');
