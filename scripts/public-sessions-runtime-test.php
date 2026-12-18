<?php
/**
 * Sessions start only when a visitor needs one: HTTP regression test (Work 55C).
 *
 * An anonymous GET of a public page started a PHP session: it set the
 * session cookie and wrote a session file. Now a request starts or resumes
 * a session only when the visitor already carries the session cookie or a
 * remembered-device cookie, or signs in or registers. The forms shown to a
 * visitor without a session (sign-in, registration, password recovery,
 * Admin sign-in) carry a token signed with the site secret, bound to the
 * form and to a two-hour window, and a post from another site is refused.
 * Signed-in visitors keep the session's token, as before.
 *
 * Checked on a disposable install with ActivityPub, comments, and open
 * registration on: anonymous GETs of Home, the Stream, a Stream Post, a
 * Page, search, a Profile, Following, the comments panel, Account, Admin
 * sign-in, and the installer set no cookie and write no session file;
 * registering, commenting, liking, signing in, a remembered device, and the
 * owner's Following page still work; forged posts are refused for signed-in
 * visitors; and the signed form tokens are refused when cross-site, for
 * another form, expired, or altered.
 *
 * A cookie that matches nothing (Work 71): a session cookie that names no
 * session the site has, or one PHP would never issue, and a
 * remembered-device cookie that names no device, alone or together, write
 * no session file and set no new cookie on any page. The session cookie is
 * deleted, so the browser stops sending it, and the remembered-device
 * cookie is removed, as before. Signing in with such a cookie still starts
 * a session, and a remembered device whose session the host's cleanup has
 * removed still signs the browser back in.
 *
 * The owner's Following pages (Work 62C): Following and a conversation are
 * not stored by caches, not indexed, send no referrer, and get none of the
 * search and sharing metadata public pages get; the Like and Boost forms of
 * a followed account's note send their action, which Following takes, with
 * the session's token only; a signed-in commenter gets Not found.
 *
 * BMS_PUBLIC_SESSIONS_TEST_SOURCE optionally selects the application tree
 * to test, for example a checkout of an earlier commit. Requires
 * BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_PUBLIC_SESSIONS_TEST_SOURCE') ?: dirname(__DIR__);
const PS_POST = 'session-fixture-post';
const PS_PAGE = 'session-fixture-page';
const PS_READER_PASSWORD = 'Session-Reader-Pass-55!';
const PS_ATTACKER = 'https://attacker.example';

// Mail goes to a program that keeps nothing, so password recovery is offered.
$sendmail = bts_temp_file('public-sessions-sendmail');
file_put_contents($sendmail, "#!/bin/sh\ncat > /dev/null\nexit 0\n");
chmod($sendmail, 0700);
$site = bts_site_start(['source' => $source, 'config' => [
    'activitypub_enabled' => '1', 'comments_enabled' => '1', 'registration_mode' => 'open',
    'registration_require_email_verification' => '0', 'registration_require_admin_approval' => '0',
    'remember_login_enabled' => '1', 'mail_transport' => 'sendmail', 'mail_sendmail_path' => $sendmail,
    'mail_from_email' => 'site@example.test',
]]);
bts_run($site, <<<'PHP'
    $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
    $post = $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, content_hash, created_at, updated_at, published_at) VALUES (?, ?, ?, 'published', ?, '', ?, '{}', ?, ?, ?, ?, '2026-03-01', ?, '2026-03-01 09:00:00', '2026-03-01 09:00:00', '2026-03-01 09:00:00')");
    $post->execute([$owner, 'Session fixture', $arguments['post'], 'stream', 'A post for session checks.', 'Stream', 'stream', 'content/published/' . $arguments['post'] . '.md', 'stream/' . $arguments['post'] . '/index.html', hash('sha256', 'post')]);
    $post->execute([$owner, 'Session page', $arguments['page'], 'page', 'A page for session checks.', 'Page', 'page', 'content/pages/published/' . $arguments['page'] . '.md', 'pages/' . $arguments['page'] . '/index.html', hash('sha256', 'page')]);
    PHP, ['post' => PS_POST, 'page' => PS_PAGE]);

/** The names of the cookies a response sets. */
function ps_cookie_names(array $response): array
{
    return array_map(static fn(string $line): string => trim((string)strtok(substr($line, 11), '=')), bts_set_cookies($response));
}

/** The names of the cookies a response sets with a value, leaving out those it deletes. */
function ps_cookies_set(array $response): array
{
    $names = [];
    foreach (bts_set_cookies($response) as $line) {
        if (preg_match('/^Set-Cookie:\s*([^=;]+)=([^;]*)/i', $line, $match) === 1 && $match[2] !== '' && $match[2] !== 'deleted') {
            $names[] = trim($match[1]);
        }
    }
    return $names;
}

/** True when a response deletes the cookie $name. */
function ps_deletes_cookie(array $response, string $name): bool
{
    $value = bts_set_cookie($response, $name);
    return $value !== '' && preg_match('/^(?:deleted)?;/', $value) === 1;
}

/** The session files the site's PHP server has written. */
function ps_session_files(string $site): array
{
    clearstatcache();
    return glob(bts_site($site)['root'] . '/sessions/sess_*') ?: [];
}

function ps_comment_count(string $site): int
{
    return (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . 'comments`')->fetchColumn();
}

function ps_signed_in(string $site, array $cookies): bool
{
    $page = bts_request($site, '/account.php', $cookies);
    return str_contains($page['body'], 'Your account') && !str_contains($page['body'], '<h1>Sign in</h1>');
}

bts_section('Anonymous page views start no session', static function () use ($site): void {
    $pages = [
        'Home' => ['/', 200],
        'the Stream' => ['/stream/', 200],
        'a Stream Post' => ['/stream/' . PS_POST . '/', 200],
        'a Page' => ['/pages/' . PS_PAGE . '/', 200],
        'search' => ['/search?q=session', 200],
        'a Profile' => ['/profile/owner', 200],
        'Following' => ['/following/', 302],
        'a Following conversation' => ['/following/conversation/?object=' . rawurlencode('https://remote.example/notes/1'), 302],
        'the comments panel' => ['/comments.php?slug=' . PS_POST, 200],
        'Account' => ['/account.php', 200],
        'password recovery' => ['/account.php?action=forgot', 200],
        'Admin sign-in' => ['/admin/login.php', 200],
        'an Admin page' => ['/admin/', 302],
        'the installer' => ['/install.php', 302],
    ];
    $filesBefore = ps_session_files($site);
    foreach ($pages as $label => [$path, $status]) {
        $visitor = [];
        $response = bts_request($site, $path, $visitor);
        $cookies = bts_set_cookies($response);
        bts_check($response['status'] === $status, "An anonymous GET of {$label} answers HTTP {$status} (HTTP {$response['status']})");
        bts_check($cookies === [], "An anonymous GET of {$label} sends no Set-Cookie" . ($cookies === [] ? '' : ': ' . implode(' | ', $cookies)));
    }
    bts_check(ps_session_files($site) === $filesBefore, 'Anonymous page views write no session file');
    $visitor = [];
    $home = bts_request($site, '/', $visitor);
    bts_check(str_contains(bts_header($home, 'Cache-Control'), 'no-store'), 'An anonymous page is still not stored by caches (' . bts_header($home, 'Cache-Control') . ')');
});

bts_section('A cookie that matches no session or remembered device leaves nothing behind', static function () use ($site): void {
    $session = 'bms_session_root';
    $cookies = [
        'a session cookie that names no session' => [$session => str_repeat('a', 26)],
        'a session cookie PHP would never issue' => [$session => 'not!a!session'],
        'a remembered-device cookie that names no device' => ['bms_remember' => str_repeat('a', 24) . ':' . str_repeat('b', 64)],
        'a remembered-device cookie of another shape' => ['bms_remember' => 'not-a-device'],
        'both, matching nothing' => [$session => str_repeat('c', 26), 'bms_remember' => str_repeat('d', 24) . ':' . str_repeat('e', 64)],
    ];
    $pages = ['Home' => ['/', 200], 'Account' => ['/account.php', 200], 'Admin sign-in' => ['/admin/login.php', 200], 'an Admin page' => ['/admin/', 302]];
    $filesBefore = ps_session_files($site);
    foreach ($cookies as $what => $sent) {
        foreach ($pages as $label => [$path, $status]) {
            $jar = $sent;
            $response = bts_request($site, $path, $jar);
            $set = ps_cookies_set($response);
            bts_check($response['status'] === $status && $set === [], "{$label} with {$what} answers HTTP {$status} and sets no new cookie (HTTP {$response['status']}" . ($set === [] ? '' : ', sets ' . implode(', ', $set)) . ')');
            if (isset($sent[$session])) {
                bts_check(ps_deletes_cookie($response, $session), "{$label} with {$what} deletes the session cookie");
            }
            if (isset($sent['bms_remember']) && $path === '/account.php') {
                bts_check(ps_deletes_cookie($response, 'bms_remember'), "{$label} with {$what} removes the remembered-device cookie, as before");
            }
        }
    }
    bts_check(ps_session_files($site) === $filesBefore, 'Cookies that match nothing write no session file');

    // Signing in with a session cookie that names no session starts a session.
    $fresh = [];
    $form = bts_request($site, '/admin/login.php', $fresh);
    $visitor = [$session => str_repeat('f', 26)];
    $signIn = bts_request($site, '/admin/login.php', $visitor, ['csrf_token' => bts_token($form['body']), 'username' => 'owner', 'password' => BTS_OWNER_PASSWORD]);
    $sessionCookies = array_values(array_filter(bts_set_cookies($signIn), static fn(string $line): bool => stripos($line, 'Set-Cookie: ' . $session . '=') === 0));
    bts_check($signIn['status'] === 302 && count($sessionCookies) === 1 && ps_cookies_set($signIn) === [$session], 'Signing in with a session cookie that names no session starts a session, with one session cookie (' . count($sessionCookies) . ')');
    bts_check(($visitor[$session] ?? '') !== str_repeat('f', 26) && ps_signed_in($site, $visitor), 'The new session is signed in');

    // A remembered device signs back in after the host's cleanup removed its session.
    $remembered = [];
    $form = bts_request($site, '/account.php', $remembered);
    bts_request($site, '/account.php', $remembered, ['csrf_token' => bts_token($form['body'], 'login'), 'action' => 'login', 'username' => 'owner', 'password' => BTS_OWNER_PASSWORD, 'remember_me' => '1']);
    $file = bts_site($site)['root'] . '/sessions/sess_' . (string)($remembered[$session] ?? '');
    bts_expect(is_file($file) && (string)($remembered['bms_remember'] ?? '') !== '', 'The owner signs in with Remember this device');
    unlink($file);
    $before = ps_session_files($site);
    $stale = $remembered[$session];
    $returning = bts_request($site, '/account.php', $remembered);
    bts_check(str_contains($returning['body'], 'Your account') && ($remembered[$session] ?? '') !== $stale && in_array($session, ps_cookies_set($returning), true), 'The remembered device signs the browser back in, with a new session cookie');
    bts_check(count(ps_session_files($site)) === count($before) + 1 && ps_signed_in($site, $remembered), 'Its new session is kept');
});

bts_section('Forms shown without a session carry a signed token', static function () use ($site): void {
    $visitor = [];
    $account = bts_request($site, '/account.php', $visitor);
    foreach (['login', 'register'] as $action) {
        $token = bts_token($account['body'], $action);
        bts_check(preg_match('/^[1-9][0-9]*\.[a-f0-9]{64}$/D', $token) === 1, "The {$action} form carries a signed token, not a session's");
    }
    $forgot = bts_request($site, '/account.php?action=forgot', $visitor);
    bts_check(preg_match('/^[1-9][0-9]*\.[a-f0-9]{64}$/D', bts_token($forgot['body'], 'forgot_password')) === 1, 'The password recovery form carries a signed token');
    $admin = bts_request($site, '/admin/login.php', $visitor);
    bts_check(preg_match('/^[1-9][0-9]*\.[a-f0-9]{64}$/D', bts_token($admin['body'])) === 1, 'The Admin sign-in form carries a signed token');

    $owner = bts_login($site);
    $signedIn = bts_request($site, '/account.php', $owner);
    bts_check(preg_match('/^[a-f0-9]{64}$/D', bts_token($signedIn['body'])) === 1, 'A signed-in visitor\'s forms carry the session\'s token, as before');
});

bts_section('Visitors still register, comment, like, and sign in', static function () use ($site): void {
    // Registering signs the new commenter in, which starts a session.
    $reader = [];
    $account = bts_request($site, '/account.php', $reader);
    $register = bts_request($site, '/account.php', $reader, ['csrf_token' => bts_token($account['body'], 'register'), 'action' => 'register', 'company_url' => '',
        'username' => 'sessionreader', 'display_name' => 'Session Reader', 'email' => 'sessionreader@example.test', 'password' => PS_READER_PASSWORD, 'confirm_password' => PS_READER_PASSWORD]);
    bts_check($register['status'] === 302 && in_array('bms_session_root', ps_cookie_names($register), true), 'Registering signs the new account in and starts its session (HTTP ' . $register['status'] . ')');
    bts_check(ps_signed_in($site, $reader), 'The new commenter is signed in');

    // The commenter comments, with the session's token.
    $before = ps_comment_count($site);
    $panel = bts_request($site, '/comments.php?slug=' . PS_POST, $reader);
    $comment = bts_request($site, '/comments.php', $reader, ['csrf_token' => bts_token($panel['body']), 'slug' => PS_POST, 'body' => 'A comment from a signed-in commenter.']);
    bts_check($comment['status'] === 200 && preg_match('/Comment (?:posted|saved for review)\./', $comment['body']) === 1 && ps_comment_count($site) === $before + 1, 'A signed-in commenter comments (HTTP ' . $comment['status'] . ')');

    // Liking needs no session.
    $liker = [];
    $like = bts_request($site, '/stream-like.php', $liker, ['slug' => PS_POST]);
    $data = json_decode($like['body'], true);
    bts_check($like['status'] === 200 && ($data['data']['liked'] ?? null) === true, 'An anonymous visitor likes the post');
    bts_check(ps_cookie_names($like) === ['bms_stream_like_key'], 'Liking sets only the like cookie (' . implode(', ', ps_cookie_names($like)) . ')');

    // Signing in on Account and in Admin.
    $visitor = [];
    $account = bts_request($site, '/account.php', $visitor);
    $failed = bts_request($site, '/account.php', $visitor, ['csrf_token' => bts_token($account['body'], 'login'), 'action' => 'login', 'username' => 'owner', 'password' => 'Not-The-Password-55!']);
    bts_check($failed['status'] === 200 && bts_set_cookies($failed) === [], 'A failed sign-in is refused and starts no session');
    $signIn = bts_request($site, '/account.php', $visitor, ['csrf_token' => bts_token($account['body'], 'login'), 'action' => 'login', 'username' => 'owner', 'password' => BTS_OWNER_PASSWORD]);
    bts_check($signIn['status'] === 302 && ps_signed_in($site, $visitor), 'Signing in on Account works (HTTP ' . $signIn['status'] . ')');
    ['cookies' => $admin, 'response' => $adminSignIn] = bts_sign_in($site);
    $dashboard = bts_request($site, '/admin/', $admin);
    bts_check($adminSignIn['status'] === 302 && $dashboard['status'] === 200, 'Signing in to Admin works');

    // A remembered device signs back in without a session cookie.
    $remembered = [];
    $form = bts_request($site, '/account.php', $remembered);
    bts_request($site, '/account.php', $remembered, ['csrf_token' => bts_token($form['body'], 'login'), 'action' => 'login', 'username' => 'owner', 'password' => BTS_OWNER_PASSWORD, 'remember_me' => '1']);
    $returning = array_intersect_key($remembered, ['bms_remember' => true]);
    bts_check(count($returning) === 1 && ps_signed_in($site, $returning), 'A remembered device signs back in with only its remembered-device cookie');

    // The owner's Following page and its actions.
    $following = bts_request($site, '/following/', $admin);
    bts_check($following['status'] === 200, 'The owner opens Following (HTTP ' . $following['status'] . ')');
    $sessionToken = bts_token(bts_request($site, '/account.php', $admin)['body']);
    $action = bts_request($site, '/following/', $admin, ['csrf_token' => $sessionToken, 'following_action' => 'unrecognized', 'object_uri' => 'https://remote.example/notes/1']);
    $after = bts_request($site, '/following/', $admin);
    bts_check($action['status'] === 302 && str_contains($after['body'], 'The Following action was not recognized.'), 'A Following action with the session\'s token is accepted and answered (HTTP ' . $action['status'] . ')');
});

bts_section('Forged posts are refused for signed-in visitors', static function () use ($site): void {
    $reader = [];
    $account = bts_request($site, '/account.php', $reader);
    bts_request($site, '/account.php', $reader, ['csrf_token' => bts_token($account['body'], 'login'), 'action' => 'login', 'username' => 'sessionreader', 'password' => PS_READER_PASSWORD]);
    bts_check(ps_signed_in($site, $reader), 'The commenter is signed in');
    // A token anyone can get: the signed token of the public sign-in form.
    $stranger = [];
    $public = bts_request($site, '/account.php', $stranger);
    $publicToken = bts_token($public['body'], 'login');
    $crossSite = ['headers' => ['Origin: ' . PS_ATTACKER, 'Sec-Fetch-Site: cross-site']];

    $before = ps_comment_count($site);
    foreach (['no token' => '', 'the public sign-in form\'s token' => $publicToken] as $label => $token) {
        $forged = bts_request($site, '/comments.php', $reader, ['csrf_token' => $token, 'slug' => PS_POST, 'body' => 'Forged comment.'], $crossSite);
        bts_check($forged['status'] === 403, "A comment posted from another site with {$label} is refused (HTTP {$forged['status']})");
    }
    bts_check(ps_comment_count($site) === $before, 'No forged comment is saved');
    $profile = bts_request($site, '/account.php', $reader, ['csrf_token' => $publicToken, 'action' => 'profile', 'display_name' => 'Forged Name'], $crossSite);
    bts_check($profile['status'] === 403 && (string)bts_row($site, 'users', 'username = ?', ['sessionreader'])['display_name'] === 'Session Reader', 'A profile change posted from another site is refused (HTTP ' . $profile['status'] . ')');
    $password = bts_request($site, '/account.php', $reader, ['csrf_token' => $publicToken, 'action' => 'password', 'current_password' => PS_READER_PASSWORD, 'new_password' => 'Forged-Password-55!', 'confirm_password' => 'Forged-Password-55!'], $crossSite);
    bts_check($password['status'] === 403, 'A password change posted from another site is refused (HTTP ' . $password['status'] . ')');
    // Even a valid signed token from this site is not enough once signed in.
    $login = bts_request($site, '/account.php', $reader, ['csrf_token' => $publicToken, 'action' => 'login', 'username' => 'owner', 'password' => BTS_OWNER_PASSWORD]);
    bts_check($login['status'] === 403, 'A signed-in visitor\'s sign-in form needs the session\'s token, not a signed one (HTTP ' . $login['status'] . ')');
    bts_check(ps_signed_in($site, $reader) && !str_contains(bts_request($site, '/account.php', $reader)['body'], '@owner'), 'The commenter is still signed in as themselves');

    $owner = bts_login($site);
    $logout = bts_request($site, '/admin/logout.php', $owner, ['csrf_token' => $publicToken], $crossSite);
    bts_check($logout['status'] === 403 && bts_request($site, '/admin/', $owner)['status'] === 200, 'An Admin sign-out posted from another site is refused, and the owner stays signed in');
    $following = bts_request($site, '/following/', $owner, ['csrf_token' => $publicToken, 'following_action' => 'like', 'object_uri' => 'https://remote.example/notes/1'], $crossSite);
    bts_check($following['status'] === 403, 'A Following action posted from another site is refused (HTTP ' . $following['status'] . ')');
});

bts_section('Signed form tokens are bound to the form, the site, and a time window', static function () use ($site): void {
    $visitor = [];
    $account = bts_request($site, '/account.php', $visitor);
    $login = bts_token($account['body'], 'login');
    $register = bts_token($account['body'], 'register');
    $adminPage = bts_request($site, '/admin/login.php', $visitor);
    $adminToken = bts_token($adminPage['body']);
    $origin = bts_site($site)['origin'];
    $attempt = static function (string $token, array $headers = []) use ($site): array {
        $jar = [];
        return bts_request($site, '/account.php', $jar, ['csrf_token' => $token, 'action' => 'login', 'username' => 'owner', 'password' => BTS_OWNER_PASSWORD], ['headers' => $headers]);
    };
    $times = (array)bts_run($site, <<<'PHP'
        require_once bms_root_path('app/auth.php');
        $key = bms_form_token_key();
        $token = static fn(int $issued): string => $issued . '.' . bms_form_token_signature('account-login', $issued, $key);
        bts_out(['hour' => $token(time() - 3600), 'expired' => $token(time() - 3 * 3600), 'future' => $token(time() + 3600)]);
        PHP);

    $cases = [
        'from this site\'s own page' => [$login, ['Origin: ' . $origin, 'Sec-Fetch-Site: same-origin'], 302],
        'with no Origin, as older browsers send' => [$login, [], 302],
        'issued an hour ago' => [(string)($times['hour'] ?? ''), [], 302],
        'from another site\'s page' => [$login, ['Origin: ' . PS_ATTACKER], 403],
        'marked cross-site without an Origin' => [$login, ['Sec-Fetch-Site: cross-site'], 403],
        'with an Origin of null' => [$login, ['Origin: null'], 403],
        'of the registration form' => [$register, [], 403],
        'of the Admin sign-in form' => [$adminToken, [], 403],
        'issued three hours ago' => [(string)($times['expired'] ?? ''), [], 403],
        'issued in the future' => [(string)($times['future'] ?? ''), [], 403],
        'altered' => [substr($login, 0, -1) . (str_ends_with($login, '0') ? '1' : '0'), [], 403],
        'with another issue time' => [((int)$login + 1) . substr($login, strpos($login, '.') ?: 0), [], 403],
        'missing' => ['', [], 403],
    ];
    foreach ($cases as $label => [$token, $headers, $status]) {
        $response = $attempt($token, $headers);
        $outcome = $status === 302 ? 'is accepted' : 'is refused';
        bts_check($response['status'] === $status, "A sign-in with a token {$label} {$outcome} (HTTP {$response['status']})");
    }
    $jar = [];
    $admin = bts_request($site, '/admin/login.php', $jar, ['csrf_token' => $adminToken, 'username' => 'owner', 'password' => BTS_OWNER_PASSWORD], ['headers' => ['Origin: ' . PS_ATTACKER]]);
    bts_check($admin['status'] === 403, 'An Admin sign-in posted from another site is refused (HTTP ' . $admin['status'] . ')');

    // Password recovery takes its own form's token, and not from another site.
    $forgot = bts_request($site, '/account.php?action=forgot', $jar);
    $recovery = ['csrf_token' => bts_token($forgot['body'], 'forgot_password'), 'action' => 'forgot_password', 'username_or_email' => 'owner'];
    $sent = bts_request($site, '/account.php', $jar, $recovery);
    bts_check($sent['status'] === 200 && str_contains($sent['body'], 'account-notice-success') && bts_set_cookies($sent) === [], 'A password recovery request with its form\'s token is accepted and starts no session');
    $forged = bts_request($site, '/account.php', $jar, $recovery, ['headers' => ['Origin: ' . PS_ATTACKER]]);
    bts_check($forged['status'] === 403, 'A password recovery request posted from another site is refused (HTTP ' . $forged['status'] . ')');
    $wrongForm = bts_request($site, '/account.php', $jar, ['csrf_token' => $login] + $recovery);
    bts_check($wrongForm['status'] === 403, 'A password recovery request with the sign-in form\'s token is refused (HTTP ' . $wrongForm['status'] . ')');
});

/** Every value of a response header, joined. */
function ps_header_values(array $response, string $name): string
{
    $values = [];
    foreach ($response['headers'] as $line) {
        if (stripos($line, $name . ':') === 0) {
            $values[] = trim(substr($line, strlen($name) + 1));
        }
    }
    return implode(', ', $values);
}

/** The notices a public page shows, as text. */
function ps_notices(string $html): string
{
    preg_match_all('#<(div|p)\b[^>]*class="[^"]*(?:stream-public-notice|flash|notice)[^"]*"[^>]*>(.*?)</\1>#s', $html, $matches);
    return trim((string)preg_replace('/\s+/', ' ', strip_tags(implode(' ', $matches[2]))));
}

bts_section('The owner\'s Following pages are private', static function () use ($site): void {
    // An account the owner follows, and one of its posts.
    $note = (string)bts_run($site, <<<'PHP'
        $uri = 'https://alpha.fixture.test/users/ann';
        $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_remote_actors` (actor_uri, actor_type, preferred_username, display_name, inbox_url, shared_inbox_url, public_key_id, public_key_pem, key_owner_uri, document_json, fetched_at, expires_at, created_at, updated_at) VALUES (?, 'Person', 'ann', 'Ann Remote', ?, ?, ?, 'fixture', ?, '{}', UTC_TIMESTAMP(), '2099-01-01 00:00:00', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([$uri, $uri . '/inbox', 'https://alpha.fixture.test/inbox', $uri . '#main-key', $uri]);
        $actor = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_following` (remote_actor_id, actor_uri, follow_activity_uri, state, state_changed_at, created_at, updated_at) VALUES (?, ?, ?, 'accepted', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([$actor, $uri, $uri . '#follow-back']);
        $note = $uri . '/statuses/1';
        $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_remote_objects` (remote_actor_id, actor_uri, object_uri, object_type, content_html, content_text, content_hash, metadata_json, lifecycle_state, remote_published_at, fetched_at, expires_at, created_at, updated_at) VALUES (?, ?, ?, 'Note', '<p>A note from a followed account.</p>', 'A note from a followed account.', ?, '{}', 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP(), '2099-01-01 00:00:00', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([$actor, $uri, $note, hash('sha256', 'A note from a followed account.')]);
        bts_out($note);
        PHP);
    $owner = bts_login($site);
    $following = bts_request($site, '/following/', $owner);
    $conversation = bts_request($site, '/following/conversation/?object=' . rawurlencode($note), $owner);
    bts_check($following['status'] === 200 && str_contains($following['body'], 'A note from a followed account.') && $conversation['status'] === 200 && str_contains($conversation['body'], 'A note from a followed account.'),
        'The owner reads the followed account\'s note on Following and in its conversation (HTTP ' . $following['status'] . ', ' . $conversation['status'] . ')');
    foreach (['Following' => $following, 'The conversation' => $conversation] as $label => $page) {
        $headers = ['Cache-Control' => bts_header($page, 'Cache-Control'), 'X-Robots-Tag' => bts_header($page, 'X-Robots-Tag'), 'Referrer-Policy' => bts_header($page, 'Referrer-Policy'), 'Vary' => ps_header_values($page, 'Vary')];
        bts_check($headers['Cache-Control'] === 'no-store, private, max-age=0' && $headers['X-Robots-Tag'] === 'noindex, nofollow, noarchive' && $headers['Referrer-Policy'] === 'no-referrer'
            && in_array('Cookie', array_map('trim', explode(',', $headers['Vary'])), true),
            $label . ' is not stored by caches, not indexed, and sends no referrer (' . bts_show($headers) . ')');
        bts_check(str_contains($page['body'], '<meta name="robots" content="noindex,nofollow,noarchive">') && preg_match('/<meta\b[^>]*(?:name="twitter:|name="description"|property="og:url"|property="og:description")/', $page['body']) !== 1
            && preg_match('/<link\b[^>]*rel="canonical"/', $page['body']) !== 1,
            $label . ' asks not to be indexed and gets none of the search and sharing metadata of public pages: no canonical address, description or Twitter title');
    }
    $home = bts_request($site, '/', $owner)['body'];
    bts_check(preg_match('/<meta\b[^>]*name="twitter:title"/', $home) === 1 && preg_match('/<link\b[^>]*rel="canonical"/', $home) === 1, 'A public page, for the same owner, gets that metadata (a canonical address and a Twitter title)');

    // The note's Like and Boost forms send their action to the page.
    $token = bts_token(bts_request($site, '/account.php', $owner)['body']);
    $forms = [];
    foreach (['like', 'boost'] as $action) {
        try {
            $forms[$action] = bts_form_fields($following['body'], 'name="following_action" value="' . $action . '"');
        } catch (RuntimeException) {
            $forms[$action] = [];
        }
    }
    bts_check(($forms['like'] ?? []) === ['csrf_token' => $token, 'object_uri' => $note, 'following_action' => 'like'] && ($forms['boost'] ?? []) === ['csrf_token' => $token, 'object_uri' => $note, 'following_action' => 'boost'],
        'The note has a Like and a Boost form, each naming the note and carrying the session\'s token (' . bts_show($forms) . ')');
    foreach (['like' => 'Like', 'boost' => 'Boost'] as $action => $name) {
        $sent = bts_request($site, '/following/', $owner, $forms[$action]);
        $notice = ps_notices(bts_request($site, '/following/', $owner)['body']);
        bts_check($sent['status'] === 302 && $notice === 'The remote host could not be resolved.',
            'Following takes the ' . $name . ' form\'s action and tries to send it, which here stops at the remote host\'s name (HTTP ' . $sent['status'] . ': ' . $notice . ')');
    }

    // The session's token is required, from the site itself too.
    $refused = bts_request($site, '/following/', $owner, ['csrf_token' => str_repeat('0', 64)] + $forms['like']);
    $notice = ps_notices(bts_request($site, '/following/', $owner)['body']);
    bts_check($refused['status'] === 403 && $notice === '', 'A Following action with another token is refused before it is tried (HTTP ' . $refused['status'] . ($notice === '' ? '' : ': ' . $notice) . ')');

    // A commenter: Not found, from the Following pages themselves.
    $reader = bts_login($site, 'sessionreader', PS_READER_PASSWORD, ['path' => '/account.php']);
    $readerToken = bts_token(bts_request($site, '/account.php', $reader)['body']);
    $answers = [
        'Following' => bts_request($site, '/following/', $reader),
        'the conversation' => bts_request($site, '/following/conversation/?object=' . rawurlencode($note), $reader),
        'a Following action' => bts_request($site, '/following/', $reader, ['csrf_token' => $readerToken, 'following_action' => 'like', 'object_uri' => $note]),
    ];
    foreach ($answers as $label => $answer) {
        bts_check($answer['status'] === 404 && trim($answer['body']) === 'Not found.', 'A signed-in commenter gets Not found for ' . $label . ' (HTTP ' . $answer['status'] . ')');
    }
});

bts_section('The server log shows no PHP warning', static function () use ($site): void {
    $log = (string)@file_get_contents(bts_site($site)['root'] . '/http.log');
    preg_match_all('/^.*\b(?:Warning|Notice|Deprecated|Fatal error)\b.*$/mi', $log, $warnings);
    bts_check($warnings[0] === [], 'No PHP warning, notice, or error was logged' . ($warnings[0] === [] ? '' : ': ' . implode(' | ', array_slice($warnings[0], 0, 3))));
});

bts_finish('Public sessions test');
