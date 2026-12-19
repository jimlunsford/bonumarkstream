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
 * Each of those changes, and Sign out all other devices on the account page
 * and in Admin → Account, forgets every remembered device of the account and
 * remembers this browser again under a new cookie: a copy of its earlier
 * cookie, used from the same browser, no longer signs in. Deleting an
 * account forgets its remembered devices.
 *
 * A remembered device is bound to its browser family and platform: a
 * browser update keeps it signed in, and its cookie in another browser or on
 * another platform does not sign in. A device remembered before the upgrade,
 * stored with the hash of its whole User-Agent, still signs in from that
 * browser and is bound to the family and platform on that first use.
 *
 * The remembered-device cookie is HttpOnly and SameSite=Lax. The database
 * keeps only the hash of its validator, and each use renews the validator,
 * records the use, and retires the cookie it replaced. On a site whose
 * timezone is far from UTC, the device's expiry is stored on the UTC clock.
 * The Admin and Account sign-in forms offer "Remember this device" only
 * while remembered devices are on, and say it keeps the browser signed in
 * for the site's days after it was last used, as Settings → Reading's
 * "Remember device for" does (Work 71). Turning them off in Admin → Settings →
 * Reading forgets every remembered device, of every account, as the line by
 * the checkbox says, so turning them on again signs none of them back in. Signing out is a POST of the account
 * page's form with the session's token: the old GET address signs nobody
 * out, and no page links to it.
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

/** The attributes of a Set-Cookie value ("value; Name=value; Flag"), by lowercase name; a flag reads true. */
function rm_cookie_attributes(string $setCookie): array
{
    $attributes = [];
    foreach (array_slice(explode(';', $setCookie), 1) as $part) {
        $pair = explode('=', trim($part), 2);
        $attributes[strtolower($pair[0])] = $pair[1] ?? true;
    }
    return $attributes;
}

/** The selector and validator a response's remembered-device cookie carries, or ['', '']. */
function rm_cookie_parts(string $setCookie): array
{
    $value = rawurldecode(explode(';', $setCookie, 2)[0]);
    return str_contains($value, ':') ? explode(':', $value, 2) : ['', ''];
}

/** Seconds from the database's UTC clock to a stored UTC time; positive when it is later. */
function rm_seconds_from_now(string $stored): int
{
    $statement = bts_pdo()->prepare('SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), ?)');
    $statement->execute([$stored]);
    return (int)$statement->fetchColumn();
}

/**
 * The sign-in form of a page, as markup: the Admin sign-in form, or on the
 * account page the form whose hidden action is login.
 */
function rm_sign_in_form(string $html): string
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    foreach ($document->getElementsByTagName('form') as $form) {
        $markup = (string)$document->saveHTML($form);
        if (str_contains($markup, 'name="password"') && !str_contains($markup, 'name="confirm_password"')) {
            return $markup;
        }
    }
    return '';
}

/** The label of the form's Remember checkbox (name="remember_me"), or '' when the form has none. */
function rm_remember_label(string $form): string
{
    if ($form === '' || preg_match('/<label\b[^>]*>(?:(?!<\/label>).)*<input\b[^>]*type="checkbox"[^>]*name="remember_me"[^>]*>(.*?)<\/label>/s', $form, $match) !== 1) {
        return '';
    }
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($match[1]), ENT_QUOTES, 'UTF-8')) ?? '');
}

/** A disposable site with the owner and one Commenter, and the Commenter's ID. */
function rm_site(string $source, string $timezone = 'UTC'): array
{
    $site = bts_site_start(['source' => $source, 'timezone' => $timezone, 'config' => ['remember_login_enabled' => '1', 'remember_login_days' => '30']]);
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
    $thisBrowser = bts_login($site, 'reader', RM_READER_PASSWORD, ['path' => '/account.php', 'remember' => true, 'request' => ['user_agent' => $here]]);
    $otherDevice = rm_device(bts_login($site, 'reader', RM_READER_PASSWORD, ['path' => '/account.php', 'remember' => true, 'request' => ['user_agent' => $other]]));
    $copy = rm_device($thisBrowser);
    bts_check(count(rm_selectors($site, $readerId)) === 2, 'Account page: the Commenter has two remembered devices');
    $page = bts_request($site, '/account.php', $thisBrowser, null, ['user_agent' => $here]);
    $newPassword = 'Reader-Changed-Pass-55!';
    $changed = bts_request($site, '/account.php', $thisBrowser, ['csrf_token' => bts_token($page['body']), 'action' => 'password', 'current_password' => RM_READER_PASSWORD, 'new_password' => $newPassword, 'confirm_password' => $newPassword], ['user_agent' => $here]);
    bts_check(str_contains($changed['body'], 'Password updated.'), 'Account page: the password change succeeds');
    $thisDevice = ['bms_remember' => (string)($thisBrowser['bms_remember'] ?? '')];
    bts_check(rm_selectors($site, $readerId) === [rm_selector($thisDevice)], 'Account page: only this browser stays remembered (' . count(rm_selectors($site, $readerId)) . ' remembered)');
    bts_check(rm_selector($thisDevice) !== rm_selector($copy), 'Account page: this browser is remembered under a new cookie');
    bts_check(!rm_remembered_signs_in($site, $copy, $here), 'Account page: a copy of this browser\'s earlier cookie no longer signs in');
    bts_check(rm_remembered_signs_in($site, $thisDevice, $here), 'Account page: this browser is signed in again by its remembered device after the browser is closed');
    bts_check(!rm_remembered_signs_in($site, $otherDevice, $other), 'Account page: the other remembered device is signed out');

    // Admin → Account.
    $thisBrowser = bts_login($site, 'owner', BTS_OWNER_PASSWORD, ['remember' => true, 'request' => ['user_agent' => $here]]);
    $otherDevice = rm_device(bts_login($site, 'owner', BTS_OWNER_PASSWORD, ['remember' => true, 'request' => ['user_agent' => $other]]));
    $copy = rm_device($thisBrowser);
    $page = bts_request($site, '/admin/user.php', $thisBrowser, null, ['user_agent' => $here]);
    $ownerPassword = 'Owner-Changed-Pass-55!';
    bts_request($site, '/admin/user.php', $thisBrowser, ['csrf_token' => bts_token($page['body']), 'action' => 'password', 'current_password' => BTS_OWNER_PASSWORD, 'new_password' => $ownerPassword, 'confirm_password' => $ownerPassword], ['user_agent' => $here]);
    $after = bts_request($site, '/admin/user.php', $thisBrowser, null, ['user_agent' => $here]);
    bts_check(str_contains(rm_flash($after['body']), 'Password updated.'), 'Admin → Account: the password change succeeds (' . rm_flash($after['body']) . ')');
    $thisDevice = rm_device($thisBrowser);
    bts_check(rm_selectors($site, $ownerId) === [rm_selector($thisDevice)], 'Admin → Account: only this browser stays remembered (' . count(rm_selectors($site, $ownerId)) . ' remembered)');
    bts_check(rm_selector($thisDevice) !== rm_selector($copy), 'Admin → Account: this browser is remembered under a new cookie');
    bts_check(!rm_remembered_signs_in($site, $copy, $here, true), 'Admin → Account: a copy of this browser\'s earlier cookie no longer signs in');
    bts_check(rm_remembered_signs_in($site, $thisDevice, $here, true), 'Admin → Account: this browser is signed in again by its remembered device');
    bts_check(!rm_remembered_signs_in($site, $otherDevice, $other, true), 'Admin → Account: the other remembered device is signed out');

    // Resetting your own password in the account editor.
    $thisBrowser = bts_login($site, 'owner', $ownerPassword, ['remember' => true, 'request' => ['user_agent' => $here]]);
    $otherDevice = rm_device(bts_login($site, 'owner', $ownerPassword, ['remember' => true, 'request' => ['user_agent' => $other]]));
    $copy = rm_device($thisBrowser);
    $editor = '/admin/user-edit.php?id=' . $ownerId;
    $page = bts_request($site, $editor, $thisBrowser, null, ['user_agent' => $here]);
    $resetPassword = 'Owner-Reset-Pass-55!';
    bts_request($site, $editor, $thisBrowser, ['csrf_token' => bts_token($page['body']), 'action' => 'reset_password', 'user_id' => (string)$ownerId, 'new_password' => $resetPassword, 'confirm_password' => $resetPassword, 'reset_current_password' => $ownerPassword], ['user_agent' => $here]);
    $after = bts_request($site, $editor, $thisBrowser, null, ['user_agent' => $here]);
    bts_check(str_contains(rm_flash($after['body']), 'Password reset.'), 'Account editor: resetting your own password succeeds (' . rm_flash($after['body']) . ')');
    $thisDevice = rm_device($thisBrowser);
    bts_check(rm_selectors($site, $ownerId) === [rm_selector($thisDevice)], 'Account editor: only this browser stays remembered after resetting your own password (' . count(rm_selectors($site, $ownerId)) . ' remembered)');
    bts_check(rm_selector($thisDevice) !== rm_selector($copy), 'Account editor: this browser is remembered under a new cookie');
    bts_check(!rm_remembered_signs_in($site, $copy, $here, true), 'Account editor: a copy of this browser\'s earlier cookie no longer signs in');
    bts_check(rm_remembered_signs_in($site, $thisDevice, $here, true), 'Account editor: this browser is signed in again by its remembered device');
    bts_check(!rm_remembered_signs_in($site, $otherDevice, $other, true), 'Account editor: the other remembered device is signed out');

    // Resetting another account's password forgets every device it remembered.
    $readerDevice = rm_device(bts_login($site, 'reader', $newPassword, ['path' => '/account.php', 'remember' => true, 'request' => ['user_agent' => $here]]));
    $editor = '/admin/user-edit.php?id=' . $readerId;
    $page = bts_request($site, $editor, $thisBrowser, null, ['user_agent' => $here]);
    $temporary = 'Reader-Temporary-Pass-55!';
    bts_request($site, $editor, $thisBrowser, ['csrf_token' => bts_token($page['body']), 'action' => 'reset_password', 'user_id' => (string)$readerId, 'new_password' => $temporary, 'confirm_password' => $temporary], ['user_agent' => $here]);
    bts_check(rm_selectors($site, $readerId) === [] && !rm_remembered_signs_in($site, $readerDevice, $here), 'Account editor: resetting another account\'s password forgets every device it remembered');
    bts_check(rm_selectors($site, $ownerId) === [rm_selector($thisDevice)], 'Account editor: resetting another account\'s password leaves the owner\'s remembered device alone');
});

bts_section('Sign out all other devices remembers this browser under a new cookie', static function () use ($source): void {
    [$site, $ownerId, $readerId] = rm_site($source);
    $here = RM_CHROME_WINDOWS;
    $other = RM_FIREFOX_LINUX;
    $screens = [
        'Account page' => ['reader', RM_READER_PASSWORD, $readerId, '/account.php', false],
        'Admin → Account' => ['owner', BTS_OWNER_PASSWORD, $ownerId, '/admin/user.php', true],
    ];
    foreach ($screens as $label => [$username, $password, $userId, $path, $admin]) {
        $login = $admin ? [] : ['path' => '/account.php'];
        $thisBrowser = bts_login($site, $username, $password, $login + ['remember' => true, 'request' => ['user_agent' => $here]]);
        $otherDevice = rm_device(bts_login($site, $username, $password, $login + ['remember' => true, 'request' => ['user_agent' => $other]]));
        $copy = rm_device($thisBrowser);
        $page = bts_request($site, $path, $thisBrowser, null, ['user_agent' => $here]);
        $response = bts_request($site, $path, $thisBrowser, ['csrf_token' => bts_token($page['body']), 'action' => 'sign_out_other_devices'], ['user_agent' => $here]);
        bts_check(in_array($response['status'], [200, 302], true), "{$label}: Sign out all other devices succeeds (HTTP {$response['status']})");
        $thisDevice = rm_device($thisBrowser);
        bts_check(rm_selectors($site, $userId) === [rm_selector($thisDevice)] && rm_selector($thisDevice) !== rm_selector($copy),
            "{$label}: every remembered device is forgotten and this browser is remembered under a new cookie (" . count(rm_selectors($site, $userId)) . ' remembered)');
        bts_check(!rm_remembered_signs_in($site, $copy, $here, $admin), "{$label}: a copy of this browser's earlier cookie no longer signs in");
        bts_check(rm_remembered_signs_in($site, $thisDevice, $here, $admin), "{$label}: this browser is signed in again by its remembered device");
        bts_check(!rm_remembered_signs_in($site, $otherDevice, $other, $admin), "{$label}: the other remembered device is signed out");
    }

    // A browser that is signed in without being remembered stays that way.
    $plain = bts_login($site, 'reader', RM_READER_PASSWORD, ['path' => '/account.php', 'request' => ['user_agent' => $here]]);
    rm_device(bts_login($site, 'reader', RM_READER_PASSWORD, ['path' => '/account.php', 'remember' => true, 'request' => ['user_agent' => $other]]));
    $page = bts_request($site, '/account.php', $plain, null, ['user_agent' => $here]);
    bts_request($site, '/account.php', $plain, ['csrf_token' => bts_token($page['body']), 'action' => 'sign_out_other_devices'], ['user_agent' => $here]);
    bts_check(rm_selectors($site, $readerId) === [] && !isset($plain['bms_remember']), 'A browser that was not remembered is not remembered afterwards, and no device is');
});

bts_section('Deleting an account forgets its remembered devices', static function () use ($source): void {
    [$site, , $readerId] = rm_site($source);
    $device = rm_device(bts_login($site, 'reader', RM_READER_PASSWORD, ['path' => '/account.php', 'remember' => true, 'request' => ['user_agent' => RM_CHROME_WINDOWS]]));
    rm_device(bts_login($site, 'reader', RM_READER_PASSWORD, ['path' => '/account.php', 'remember' => true, 'request' => ['user_agent' => RM_FIREFOX_LINUX]]));
    bts_check(count(rm_selectors($site, $readerId)) === 2, 'The Commenter has two remembered devices');
    $owner = bts_login($site);
    $editor = '/admin/user-edit.php?id=' . $readerId;
    $page = bts_request($site, $editor, $owner);
    $fields = bts_form_fields($page['body'], 'value="delete_user"');
    $deleted = bts_request($site, $editor, $owner, array_merge($fields, ['confirm_username' => 'reader']));
    bts_check(bts_row($site, 'users', 'id = ?', [$readerId]) === [], 'The owner deletes the Commenter\'s account (HTTP ' . $deleted['status'] . ')');
    bts_check(rm_selectors($site, $readerId) === [], 'Its remembered devices are forgotten with it (' . count(rm_selectors($site, $readerId)) . ' left)');
    bts_check(!rm_remembered_signs_in($site, $device, RM_CHROME_WINDOWS), 'Its remembered device does not sign in');
});

bts_section('A browser update keeps a device remembered; another browser does not', static function () use ($source): void {
    [$site, , $readerId] = rm_site($source);
    $chrome120 = RM_CHROME_WINDOWS;
    $chrome131 = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.6778.86 Safari/537.36';
    $chrome132 = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/132.0.0.0 Safari/537.36';

    $device = rm_device(bts_login($site, 'reader', RM_READER_PASSWORD, ['path' => '/account.php', 'remember' => true, 'request' => ['user_agent' => $chrome120]]));
    bts_check(rm_remembered_signs_in($site, $device, $chrome131), 'After Chrome updates from 120 to 131, the remembered device still signs in');
    bts_check(rm_remembered_signs_in($site, $device, $chrome132), 'After the next update, to 132, it still signs in');

    $device = rm_device(bts_login($site, 'reader', RM_READER_PASSWORD, ['path' => '/account.php', 'remember' => true, 'request' => ['user_agent' => $chrome120]]));
    $selector = rm_selector($device);
    bts_check(!rm_remembered_signs_in($site, $device, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:121.0) Gecko/20100101 Firefox/121.0'), 'Its cookie in Firefox on the same computer does not sign in');
    bts_check(!in_array($selector, rm_selectors($site, $readerId), true), 'A cookie used from another browser family is forgotten');

    $device = rm_device(bts_login($site, 'reader', RM_READER_PASSWORD, ['path' => '/account.php', 'remember' => true, 'request' => ['user_agent' => $chrome120]]));
    bts_check(!rm_remembered_signs_in($site, $device, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36 Edg/120.0.2210.91'), 'Its cookie in Edge, which also names Chrome, does not sign in');

    $device = rm_device(bts_login($site, 'reader', RM_READER_PASSWORD, ['path' => '/account.php', 'remember' => true, 'request' => ['user_agent' => $chrome120]]));
    bts_check(!rm_remembered_signs_in($site, $device, 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36'), 'Its cookie in Chrome on another platform does not sign in');

    $iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_1_2 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.1.2 Mobile/15E148 Safari/604.1';
    $device = rm_device(bts_login($site, 'reader', RM_READER_PASSWORD, ['path' => '/account.php', 'remember' => true, 'request' => ['user_agent' => $iphone]]));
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

bts_section('The remembered-device cookie, its stored validator, and its renewal', static function () use ($source): void {
    // Kiritimati keeps UTC+14 all year: an expiry written on the site's clock
    // would read 14 hours late.
    [$site, , $readerId] = rm_site($source, 'Pacific/Kiritimati');
    $signIn = bts_sign_in($site, 'reader', RM_READER_PASSWORD, ['path' => '/account.php', 'remember' => true, 'request' => ['user_agent' => RM_CHROME_WINDOWS]]);
    $issued = bts_set_cookie($signIn['response'], 'bms_remember');
    $attributes = rm_cookie_attributes($issued);
    bts_check(($attributes['httponly'] ?? false) === true && strcasecmp((string)($attributes['samesite'] ?? ''), 'Lax') === 0,
        'Signing in with Remember this device sets an HttpOnly, SameSite=Lax cookie (' . bts_show($issued) . ')');
    [$selector, $validator] = rm_cookie_parts($issued);
    $row = bts_row($site, 'remember_tokens', 'selector = ?', [$selector]);
    bts_check($validator !== '' && ($row['token_hash'] ?? '') === hash('sha256', $validator) && !in_array($validator, array_map('strval', $row), true),
        'The database keeps the SHA-256 hash of the device\'s validator, never the validator');
    $days = 30 * 86400;
    $expires = rm_seconds_from_now((string)($row['expires_at'] ?? ''));
    $cookieExpires = strtotime((string)($attributes['expires'] ?? ''));
    $storedExpires = strtotime((string)($row['expires_at'] ?? '') . ' UTC');
    bts_check($expires > $days - 120 && $expires <= $days + 5 && $cookieExpires !== false && abs($cookieExpires - (int)$storedExpires) <= 5,
        'On a site in Pacific/Kiritimati, the device\'s expiry is stored in UTC, 30 days ahead, as the cookie says (stored ' . ($row['expires_at'] ?? '') . ', cookie ' . ($attributes['expires'] ?? '') . ')');

    // The browser is closed and opened again: the device signs in alone.
    $jar = ['bms_remember' => (string)($signIn['cookies']['bms_remember'] ?? '')];
    $old = $jar;
    $page = bts_request($site, '/account.php', $jar, null, ['user_agent' => RM_CHROME_WINDOWS]);
    bts_check(str_contains($page['body'], 'Your account') && !str_contains($page['body'], '<h1>Sign in</h1>'), 'The remembered device signs the Commenter in');
    $renewed = bts_set_cookie($page, 'bms_remember');
    $renewedAttributes = rm_cookie_attributes($renewed);
    [$renewedSelector, $renewedValidator] = rm_cookie_parts($renewed);
    bts_check($renewedSelector === $selector && $renewedValidator !== '' && $renewedValidator !== $validator,
        'Each use renews the device: the same selector with a new validator');
    bts_check(($renewedAttributes['httponly'] ?? false) === true && strcasecmp((string)($renewedAttributes['samesite'] ?? ''), 'Lax') === 0,
        'The renewed cookie is HttpOnly and SameSite=Lax too (' . bts_show($renewed) . ')');
    $row = bts_row($site, 'remember_tokens', 'selector = ?', [$selector]);
    bts_check(($row['token_hash'] ?? '') === hash('sha256', $renewedValidator), 'The database keeps the hash of the new validator');
    $sinceUse = ($row['last_used_at'] ?? null) === null ? null : -rm_seconds_from_now((string)$row['last_used_at']);
    bts_check($sinceUse !== null && $sinceUse >= 0 && $sinceUse <= 120, 'The use is recorded on the UTC clock (last used ' . bts_show($row['last_used_at'] ?? null) . ')');
    $expires = rm_seconds_from_now((string)($row['expires_at'] ?? ''));
    bts_check($expires > $days - 120 && $expires <= $days + 5, 'The renewed expiry is again 30 days ahead on the UTC clock (' . ($row['expires_at'] ?? '') . ')');
    bts_check(!rm_remembered_signs_in($site, $old, RM_CHROME_WINDOWS), 'The cookie it replaced no longer signs in');
    bts_check(count(rm_selectors($site, $readerId)) === 0, 'A replaced cookie that comes back forgets the device');
});

bts_section('Sign-in forms offer Remember this device only while it is on', static function () use ($source): void {
    [$site] = rm_site($source);
    $forms = ['Admin sign-in' => ['/admin/login.php', []], 'Account sign-in' => ['/account.php', ['action' => 'login']]];
    foreach (['on' => '1', 'off' => '0'] as $state => $value) {
        bts_run($site, "bms_set_setting('remember_login_enabled', (string)\$arguments['value']);\nbts_out(true);", ['value' => $value]);
        foreach ($forms as $label => [$path, $extra]) {
            $visitor = [];
            $page = bts_request($site, $path, $visitor);
            $form = rm_sign_in_form($page['body']);
            $remember = rm_remember_label($form);
            if ($state === 'on') {
                bts_check($form !== '' && $remember === 'Remember this device', "{$label} offers Remember this device while it is on (" . bts_show($remember) . ')');
                // Each use starts the device's days again (Work 71).
                $help = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($page['body']), ENT_QUOTES, 'UTF-8')) ?? '');
                bts_check(str_contains($help, 'Keeps this browser signed in for 30 days after it was last used, unless you log out'), "{$label} says a remembered device stays signed in for 30 days after it was last used");
            } else {
                bts_check($form !== '' && !str_contains($form, 'name="remember_me"'), "{$label} offers no Remember this device while it is off");
            }
            // Ticking the box, as a browser sends it, remembers the device only while it is on.
            $fields = array_merge(bts_form_fields($page['body'], 'name="password"'), $extra, ['username' => 'owner', 'password' => BTS_OWNER_PASSWORD, 'remember_me' => '1']);
            $signIn = bts_request($site, $path, $visitor, $fields);
            $set = bts_set_cookie($signIn, 'bms_remember');
            $remembered = $set !== '' && !str_starts_with($set, ';') && !str_starts_with(strtolower($set), 'deleted');
            bts_check($signIn['status'] === 302 && $remembered === ($state === 'on'), "{$label} with the box ticked " . ($state === 'on' ? 'remembers the device' : 'remembers nothing while it is off') . ' (HTTP ' . $signIn['status'] . ')');
        }
    }
});

bts_section('Turning Remember this device off forgets every remembered device', static function () use ($source): void {
    [$site, $ownerId, $readerId] = rm_site($source);
    $reader = rm_device(bts_login($site, 'reader', RM_READER_PASSWORD, ['path' => '/account.php', 'remember' => true, 'request' => ['user_agent' => RM_CHROME_WINDOWS]]));
    $owner = rm_device(bts_login($site, 'owner', BTS_OWNER_PASSWORD, ['remember' => true, 'request' => ['user_agent' => RM_FIREFOX_LINUX]]));
    bts_check(count(rm_selectors($site, $readerId)) === 1 && count(rm_selectors($site, $ownerId)) === 1, 'The Commenter and the owner each have a remembered device');

    $admin = bts_login($site);
    $page = bts_request($site, '/admin/settings-reading.php', $admin);
    $line = preg_match('/name="remember_login_enabled"[^>]*>.*?<small>(.*?)<\/small>/s', $page['body'], $match) === 1 ? trim(html_entity_decode(strip_tags($match[1]), ENT_QUOTES, 'UTF-8')) : '';
    bts_check(str_contains($line, 'Turning this off forgets every remembered device, of every account'), 'The line by the checkbox says turning it off forgets every remembered device (' . bts_show($line) . ')');
    $days = preg_match('/<label for="remember_login_days">(.*?)<\/label>.*?<p class="field-help">(.*?)<\/p>/s', $page['body'], $match) === 1 ? [trim(strip_tags($match[1])), trim(strip_tags($match[2]))] : ['', ''];
    bts_check($days[0] === 'Remember device for' && str_starts_with($days[1], 'Days after the device was last used.'), 'Settings → Reading counts a remembered device\'s days from its last use (' . bts_show($days) . ')');
    $fields = bts_form_fields($page['body'], 'name="remember_login_enabled"');
    unset($fields['remember_login_enabled']);
    bts_request($site, '/admin/settings-reading.php', $admin, $fields);
    $saved = bts_request($site, '/admin/settings-reading.php', $admin);
    bts_check((string)(bts_row($site, 'settings', 'setting_key = ?', ['remember_login_enabled'], 'setting_key ASC')['setting_value'] ?? '') === '0', 'Remember this device is saved off');
    bts_check(str_contains(rm_flash($saved['body']), 'Remembered devices are off: 2 remembered devices are forgotten.'), 'Admin says the remembered devices are forgotten (' . rm_flash($saved['body']) . ')');
    bts_check(rm_selectors($site, $readerId) === [] && rm_selectors($site, $ownerId) === [], 'Turned off, it forgets every remembered device, of every account');

    $fields = bts_form_fields($saved['body'], 'name="remember_login_enabled"');
    $fields['remember_login_enabled'] = '1';
    bts_request($site, '/admin/settings-reading.php', $admin, $fields);
    bts_check((string)(bts_row($site, 'settings', 'setting_key = ?', ['remember_login_enabled'], 'setting_key ASC')['setting_value'] ?? '') === '1', 'Remember this device is saved on again');
    bts_check(!rm_remembered_signs_in($site, $reader, RM_CHROME_WINDOWS), 'Turned on again, the Commenter\'s earlier device does not sign in');
    bts_check(!rm_remembered_signs_in($site, $owner, RM_FIREFOX_LINUX, true), 'Turned on again, the owner\'s earlier device does not open Admin');
    $again = rm_device(bts_login($site, 'reader', RM_READER_PASSWORD, ['path' => '/account.php', 'remember' => true, 'request' => ['user_agent' => RM_CHROME_WINDOWS]]));
    bts_check(rm_remembered_signs_in($site, $again, RM_CHROME_WINDOWS), 'Turned on again, a device remembered afterwards signs in');
});

bts_section('Signing out is a POST of the account page\'s form', static function () use ($source): void {
    [$site, , $readerId] = rm_site($source);
    $reader = bts_login($site, 'reader', RM_READER_PASSWORD, ['path' => '/account.php', 'remember' => true]);
    $owner = bts_login($site);
    $signedIn = static fn(array $jar): bool => str_contains(bts_request($site, '/account.php', $jar)['body'], 'Your account');

    // The old sign-out address signs nobody out, and says where to sign out.
    $get = bts_request($site, '/account.php?action=logout', $reader);
    $notice = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($get['body']), ENT_QUOTES, 'UTF-8')) ?? '');
    bts_check($get['status'] === 200 && str_contains($notice, 'Sign out must be completed from the account page.'), 'A GET of account.php?action=logout says sign-out is completed from the account page');
    bts_check($signedIn($reader) && count(rm_selectors($site, $readerId)) === 1, 'A GET of account.php?action=logout leaves the Commenter signed in and remembered');

    // With the public menu and its account links on, no page links to a
    // sign-out address.
    bts_run($site, "bms_set_setting('primary_navigation_enabled', '1');\nbms_set_setting('public_navigation_account_links_enabled', '1');\nbts_out(true);");
    $menu = array_column(bts_links(bts_landmark(bts_request($site, '/', $reader)['body'], 'site-nav')), 'label');
    bts_check(in_array('Account', $menu, true) && in_array('My Profile', $menu, true), 'The public menu shows the Commenter\'s account links (' . implode(', ', $menu) . ')');
    $links = [];
    foreach (['/', '/stream/', '/account.php', '/account.php?section=profile', '/search.php?q=stream', '/profile/reader'] as $path) {
        foreach (['Commenter' => $reader, 'owner' => $owner] as $who => $jar) {
            foreach (bts_links(bts_request($site, $path, $jar)['body']) as $link) {
                if (preg_match('/[?&]action=logout\b/i', (string)($link['href'] ?? '')) === 1) {
                    $links[] = $who . ' ' . $path . ': ' . $link['label'] . ' ' . $link['href'];
                }
            }
        }
    }
    bts_check($links === [], 'No public page or menu links to account.php?action=logout' . ($links === [] ? '' : ': ' . implode(', ', $links)));

    // The account page signs out with a POST form that carries the session's token.
    $page = bts_request($site, '/account.php', $reader);
    $form = preg_match('/<form\b[^>]*>(?:(?!<\/form>).)*name="action" value="logout"(?:(?!<\/form>).)*<\/form>/s', $page['body'], $match) === 1 ? $match[0] : '';
    $fields = $form === '' ? [] : bts_form_fields($form, 'value="logout"');
    bts_check(preg_match('/^<form\b[^>]*\bmethod="post"/i', $form) === 1 && ($fields['action'] ?? '') === 'logout' && ($fields['csrf_token'] ?? '') !== '' && str_contains(strip_tags($form), 'Logout'),
        'The account page has a Logout button that posts action=logout with a token');
    $forged = bts_request($site, '/account.php', $reader, ['csrf_token' => 'not-the-session-token'] + $fields);
    bts_check($forged['status'] === 403 && $signedIn($reader), 'A sign-out posted with a wrong token is refused (HTTP ' . $forged['status'] . ')');
    $out = bts_request($site, '/account.php', $reader, $fields);
    bts_check($out['status'] === 302 && !$signedIn($reader), 'The account page\'s Logout button signs the Commenter out (HTTP ' . $out['status'] . ')');
    bts_check(count(rm_selectors($site, $readerId)) === 0 && !isset($reader['bms_remember']), 'Signing out forgets this remembered device');
    bts_check($signedIn($owner), 'Another account stays signed in');
});

bts_finish('Remembered devices runtime test');
