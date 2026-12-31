<?php
/**
 * A share sent while signed out reaches the composer after sign-in (Work 64B).
 *
 * The mobile share target starts no session for a sender who is signed
 * out. Their share waits in pending_shares (migration 0040) behind a
 * one-time token, which the sign-in page carries back to the share target.
 * Over HTTP, on a disposable site, the test checks:
 *
 * - that a signed-out share leads to sign-in and sets no cookie; that the
 *   share is kept, cleaned, under the hash of its token, for 15 minutes;
 *   that the sign-in page says a share is waiting; and that once the owner
 *   has signed in, the share fills the composer once, under a notice that
 *   says it was sent while signed out, and its record is gone;
 * - that a share opens only in a session that signed in after it was sent:
 *   an owner who was already signed in, and a remembered device that signs
 *   back in, get nothing from it and are told why, and it is gone; and that
 *   a remembered device's own share still reaches the composer;
 * - that at most 200 shares wait at once: with 200 waiting, a signed-out
 *   share is not kept and its sender is asked to sign in first, a share past
 *   its time does not count, and a signed-in owner's share is not held;
 * - that a share waits 15 minutes and is taken once: a share past its time,
 *   a used token and a token of another form fill nothing and say why,
 *   shares past their time are deleted by the next share, of two takes of
 *   one token only the first gets the share, and a commenter who signs in
 *   takes nothing;
 * - what a share keeps: a title, text and web address of at most 300,
 *   10,000 and 2,048 characters, a web address only when it is http or
 *   https, and text without control characters; and that it fills the
 *   composer after sign-in as it does when sent signed in;
 * - that a signed-out sender who is refused sees why, on a page that sets no
 *   cookie: a share with nothing in it, the share target turned off, too
 *   many shares from one client, and a share that cannot be kept; that a
 *   share that cannot be read after sign-in says so; and that a share from
 *   another site is refused as before;
 * - that a signed-in owner's share reaches the composer as before, with no
 *   record kept, and that no share is published or saved as a post;
 * - that a share waits while the composer holds a text that was not posted,
 *   and comes once that text is posted, however long that takes once the
 *   composer has said so, or in a composer that does not hold it; that a
 *   blank one gives way to the share; and that a reply's composer takes none;
 * - that a share the composer has shown stays until it is posted or
 *   discarded, in each of the Stream's composers, with the notice that it was
 *   sent while signed out, and is posted once from two of them; and that
 *   Discard forgets the text it stands beside and no other, one whose save
 *   was never confirmed included, without JavaScript, and asks first in
 *   Chrome;
 * - that several shares wait their turn, at most 20 of them, none dropped,
 *   one a session of an earlier version holds included;
 * - that two texts that were not posted are both kept, and that another text
 *   under a key that has saved is not called saved;
 * - that such a text, and the shares behind it, follow the account: they are in
 *   the composer of another browser, after signing out and in again, and after
 *   the idle time, never in another account's, and go with the account; that
 *   two browsers post one once, also at the same moment, that one changed on
 *   two pages is two texts, and that an older page doesn't bring back one that
 *   was posted or discarded, and keeps its words; that one whose save was never
 *   confirmed says so in each; that nothing is lost while the database can't be
 *   asked; and that what a session held before an upgrade is taken over
 *   (Work 94);
 * - that a share sent at the moment another page of its browser signs it back
 *   in, as the open app does, reaches the composer (Work 94);
 * - that a page no one sees, as Load More, a form's new token and a HEAD
 *   ask for, takes neither a notice nor a share;
 * - that the composer asked for its form token (renew=1) takes neither a
 *   waiting share nor a notice, and gives a token and a request key that a
 *   Post accepts, while a composer a page loads takes and shows both, and
 *   that a HEAD of Home takes neither;
 * - that a share no website started, sent with Origin: null and
 *   Sec-Fetch-Site: none, is taken as any other, signed in or out (Work 76);
 *   that Origin: null with any other Sec-Fetch-Site, or without one, and
 *   another site's Origin with Sec-Fetch-Site: none, are refused; and that
 *   sign-in and Likes still refuse Origin: null.
 *
 * Runs against a disposable install (scripts/fixtures/disposable-site.php).
 * BMS_SHARE_TARGET_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit.
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and
 * removed. Application files and the loopback HTTP server are temporary.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

/** Rewrite the data of the session that the browser holding $cookies is signed in by. */
function share_session_edit(string $site, array $cookies, Closure $edit): void
{
    foreach ($cookies as $value) {
        $session = bts_site($site)['root'] . '/sessions/sess_' . (is_string($value) ? $value : '');
        if (preg_match('/^[A-Za-z0-9,-]+$/D', (string)$value) === 1 && is_file($session)) {
            file_put_contents($session, $edit((string)file_get_contents($session)));
            return;
        }
    }
    throw new RuntimeException('The browser has no session.');
}

/** What the composer keeps for the owner, with their account (bms_composer_kept()), changed by $edit when there is one. */
function share_kept(string $site, ?Closure $edit = null): array
{
    $row = bts_row($site, 'autosaves', "draft_key = 'composer'");
    $kept = (array)json_decode((string)($row['fields_json'] ?? ''), true) + ['texts' => [], 'shares' => [], 'gone' => []];
    if ($edit !== null) {
        $kept = $edit($kept);
        bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . 'autosaves` SET fields_json = ? WHERE id = ?')->execute([json_encode($kept), $row['id']]);
    }
    return $kept;
}

/** Empty the owner's composer, as before anything was kept in it. */
function share_clear(string $site): void
{
    bts_pdo()->exec('DELETE FROM `' . bts_site($site)['prefix'] . "autosaves` WHERE draft_key = 'composer'");
}

/** The owner, signed in by a new browser, with an empty composer. */
function share_owner(string $site): array
{
    share_clear($site);
    return bts_login($site);
}

/** Make every share that waits to be shown $seconds older. */
function share_age(string $site, int $seconds): void
{
    share_kept($site, static fn(array $kept): array => ['shares' => array_map(static fn(array $share): array => ['created_at' => $share['created_at'] - $seconds] + $share, $kept['shares'])] + $kept);
}

$pdo = bts_pdo();
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

$site = bts_site_start([
    'source' => rtrim((string)getenv('BMS_SHARE_TARGET_TEST_SOURCE') ?: dirname(__DIR__), '/'),
    'config' => ['site_name' => 'Pending Share Fixture', 'site_tagline' => 'Shares', 'pwa_enabled' => '1', 'pwa_share_target_enabled' => '1'],
    'accounts' => ['reader' => 'commenter'],
    // A case changes a file the site runs.
    'php_ini' => ['opcache.enable=0'],
]);
$prefix = bts_site($site)['prefix'];
$table = $prefix . 'pending_shares';
$shared = ['title' => 'Field notes', 'text' => 'Low tide at dawn.', 'url' => 'https://example.com/tide'];

$context = [
    'site' => $site,
    'pdo' => $pdo,
    'prefix' => $prefix,
    'table' => $table,
    'shared' => $shared,
    /** Share $form to the share target as a phone's share sheet sends it: a POST with no token. */
    'share' => static function (array &$cookies, array $form, array $headers = [], array $options = []) use ($site): array {
        return bts_request($site, '/admin/share-target.php', $cookies, $form, ['headers' => $headers] + $options);
    },
    /** The shares that wait, with their lifetime and how far their time of making is from now, in seconds. */
    'rows' => static function () use ($pdo, $table): array {
        return $pdo->query('SELECT *, TIMESTAMPDIFF(SECOND, created_at, expires_at) AS lifetime, TIMESTAMPDIFF(SECOND, created_at, UTC_TIMESTAMP()) AS age, CHAR_LENGTH(title) AS title_chars, CHAR_LENGTH(body_text) AS text_chars, CHAR_LENGTH(url) AS url_chars FROM `' . $table . '` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    },
    /**
     * The token in the way back from sign-in that $response leads to,
     * /admin/login.php?return_to=/admin/share-target.php?pending=<token>, or
     * '' when it leads anywhere else or carries anything more.
     */
    'token' => static function (array $response): string {
        if ($response['status'] !== 302 || parse_url($response['location'], PHP_URL_PATH) !== '/admin/login.php') {
            return '';
        }
        parse_str((string)parse_url($response['location'], PHP_URL_QUERY), $query);
        $back = is_string($query['return_to'] ?? null) ? $query['return_to'] : '';
        parse_str((string)parse_url($back, PHP_URL_QUERY), $inner);
        $token = is_string($inner['pending'] ?? null) ? $inner['pending'] : '';
        return array_keys($query) === ['return_to'] && parse_url($back, PHP_URL_PATH) === '/admin/share-target.php' && array_keys($inner) === ['pending'] && preg_match('/^[a-f0-9]{64}$/D', $token) === 1 ? $token : '';
    },
    /** Sign in as $username, with an empty composer, through the sign-in page that returns to $token's share. */
    'signIn' => static function (string $token, string $username = 'owner') use ($site): array {
        share_clear($site);
        return bts_sign_in($site, $username, BTS_OWNER_PASSWORD, ['path' => '/admin/login.php?return_to=' . rawurlencode('/admin/share-target.php?pending=' . $token)]);
    },
    /**
     * What the Stream composer on $html holds, decoded; whether it says the
     * shared content is ready; and whether it says, above the composer's form
     * and to the text box, that its text came from a share sent while signed
     * out.
     */
    'composer' => static function (string $html): array {
        $body = preg_match('#<textarea[^>]*\bname="stream_body"[^>]*>(.*?)</textarea>#s', $html, $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : null;
        $notice = '<p id="stream-compose-shared-notice" class="stream-compose-notice is-warning stream-notice stream-notice-info">This text came from a share sent while signed out. Check it before you post.</p>';
        $above = preg_match('#<section id="stream-composer"[^>]*>\s*' . preg_quote($notice, '#') . '\s*<form id="stream-composer-form"#', $html) === 1
            && preg_match('#<textarea[^>]*\baria-describedby="stream-compose-shared-notice #', $html) === 1;
        return ['body' => $body, 'ready' => str_contains($html, 'Shared content is ready. Edit it, then hit Post.'), 'notice' => $above, 'any_notice' => str_contains($html, 'came from a share sent while signed out')];
    },
    /** The notices a public page shows, as text. */
    'flash' => static function (string $html): string {
        preg_match_all('#<(?:div|p)\b[^>]*class="[^"]*(?:flash|notice)[^"]*"[^>]*>(.*?)</(?:div|p)>#s', $html, $matches);
        return trim(preg_replace('/\s+/', ' ', strip_tags(implode(' ', $matches[1]))) ?? '');
    },
    /** Whether $response is the page that refuses a signed-out share with $message and HTTP $status, setting no cookie. */
    'refused' => static function (array $response, int $status, string $message): bool {
        return $response['status'] === $status
            && str_contains($response['body'], '<title>Share not received</title>')
            && str_contains($response['body'], '<div class="flash error" role="alert">' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</div>')
            && bts_set_cookies($response) === [];
    },
    'posts' => static function () use ($pdo, $prefix): int {
        return (int)$pdo->query('SELECT COUNT(*) FROM `' . $prefix . 'posts`')->fetchColumn();
    },
    /** Press Discard beside the text the composer at $path brings back, as a browser without JavaScript does. */
    'discard' => static function (array &$cookies, string $path = '/') use ($site): array {
        $fields = bts_form_fields(bts_request($site, $path, $cookies)['body'], 'name="composer_discard"');
        return bts_request($site, '/admin/quick-post.php', $cookies, $fields);
    },
];
$postsBefore = $context['posts']();
$noLonger = 'What was shared is no longer waiting: a share waits 15 minutes for sign-in, and reaches the composer once. Share it again.';

bts_section('A share sent while signed out waits for sign-in', static function () use ($context, $noLonger): void {
    ['site' => $site, 'shared' => $shared, 'share' => $share, 'rows' => $rows, 'token' => $tokenOf, 'signIn' => $signIn, 'composer' => $composer, 'flash' => $flash] = $context;
    $phone = [];
    $sent = $share($phone, $shared);
    $token = $tokenOf($sent);
    bts_check($token !== '', 'A signed-out share leads to sign-in, with a one-time token in the way back (' . $sent['location'] . ')');
    $location = urldecode(urldecode($sent['location']));
    bts_check(!str_contains($location, 'Field notes') && !str_contains($location, 'Low tide') && !str_contains($location, 'example.com'), 'The way back carries nothing that was shared');
    bts_check(bts_set_cookies($sent) === [] && $phone === [], 'The share sets no cookie, so no session is started');

    $held = $rows();
    bts_check(count($held) === 1 && hash_equals($held[0]['token_hash'], hash('sha256', $token)) && $held[0]['title'] === 'Field notes' && $held[0]['body_text'] === 'Low tide at dawn.' && $held[0]['url'] === 'https://example.com/tide',
        'The share is kept, under the hash of its token');
    bts_check(!str_contains((string)json_encode($held), $token), 'The token itself is stored nowhere');
    bts_check((int)($held[0]['lifetime'] ?? 0) === 900 && abs((int)($held[0]['age'] ?? 999)) <= 60, 'It is kept for 15 minutes from when it was sent (' . ($held[0]['lifetime'] ?? '?') . ' seconds)');

    $login = bts_request($site, '/admin/login.php?return_to=' . rawurlencode('/admin/share-target.php?pending=' . $token), $phone);
    bts_check($login['status'] === 200 && str_contains($login['body'], '<div class="flash" role="status">Sign in to finish sharing.') && bts_set_cookies($login) === [],
        'The sign-in page says a share is waiting, and sets no cookie');
    $plain = bts_request($site, '/admin/login.php', $phone);
    $other = bts_request($site, '/admin/login.php?return_to=' . rawurlencode('/admin/share-target.php?pending=1'), $phone);
    bts_check($plain['status'] === 200 && !str_contains($plain['body'], 'Sign in to finish sharing.') && !str_contains($other['body'], 'Sign in to finish sharing.'), 'Without a share to return to, it says nothing of one');

    $signedIn = $signIn($token);
    $owner = $signedIn['cookies'];
    bts_check($signedIn['response']['status'] === 302 && $signedIn['response']['location'] === '/admin/share-target.php?pending=' . $token, 'Signing in returns to the share (' . $signedIn['response']['location'] . ')');
    $back = bts_request($site, $signedIn['response']['location'], $owner);
    bts_check($back['status'] === 302 && str_ends_with($back['location'], '/?bms-shared=1') && $rows() === [], 'The share target takes the share, deletes it, and opens the composer (' . $back['location'] . ')');
    $filled = $composer(bts_request($site, '/?bms-shared=1', $owner)['body']);
    bts_check($filled['body'] === "Field notes\n\nLow tide at dawn.\n\nhttps://example.com/tide" && $filled['ready'], 'The composer holds what was shared, and says it is ready');
    bts_check($filled['notice'], 'Above the composer, a notice says the text came from a share sent while signed out, and the text box refers to it');
    $after = $composer(bts_request($site, '/', $owner)['body']);
    bts_check($after['body'] === $filled['body'] && $after['notice'] && !$after['ready'], 'It is there when Home is opened again, not posted yet, and the notice with it');
    $context['discard']($owner);
    $after = $composer(bts_request($site, '/?bms-shared=1', $owner)['body']);
    bts_check($after['body'] === '' && !$after['any_notice'], 'Discarded, it is gone, and the notice with it');
    $again = bts_request($site, '/admin/share-target.php?pending=' . $token, $owner);
    $home = bts_request($site, '/', $owner);
    bts_check($again['status'] === 302 && !str_contains($again['location'], 'bms-shared') && str_contains($flash($home['body']), $noLonger), 'The token cannot be used again, and the owner is told why');
    bts_check($composer(bts_request($site, '/?bms-shared=1', $owner)['body'])['body'] === '', 'Nothing reaches the composer from a used token');
});

bts_section('A share waits 15 minutes and is taken once', static function () use ($context, $noLonger): void {
    ['site' => $site, 'pdo' => $pdo, 'table' => $table, 'shared' => $shared, 'share' => $share, 'rows' => $rows, 'token' => $tokenOf, 'signIn' => $signIn, 'composer' => $composer, 'flash' => $flash] = $context;
    $owner = share_owner($site);
    $phone = [];

    $token = $tokenOf($share($phone, $shared));
    $pdo->exec('UPDATE `' . $table . '` SET created_at = UTC_TIMESTAMP() - INTERVAL 901 SECOND, expires_at = UTC_TIMESTAMP() - INTERVAL 1 SECOND');
    $late = bts_request($site, '/admin/share-target.php?pending=' . $token, $owner);
    $home = bts_request($site, '/', $owner);
    bts_check($token !== '' && $late['status'] === 302 && !str_contains($late['location'], 'bms-shared') && str_contains($flash($home['body']), $noLonger) && $rows() === [],
        'A share past its 15 minutes fills nothing, the owner is told why, and it is deleted');

    $insert = $pdo->prepare('INSERT INTO `' . $table . '` (token_hash, title, body_text, url, created_at, expires_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP() - INTERVAL 1000 SECOND, UTC_TIMESTAMP() - INTERVAL 100 SECOND)');
    for ($index = 0; $index < 3; $index++) {
        $insert->execute([hash('sha256', 'expired-' . $index), 'Old', 'Past its time.', '']);
    }
    $token = $tokenOf($share($phone, $shared));
    $left = $rows();
    bts_check(count($left) === 1 && hash_equals($left[0]['token_hash'], hash('sha256', $token)), 'The next share deletes the shares past their time (' . count($left) . ' left)');

    foreach (['1', strtoupper($token), substr($token, 0, 63), $token . '0', $token . "\n"] as $wrong) {
        $refused = bts_request($site, '/admin/share-target.php?pending=' . rawurlencode($wrong), $owner);
        bts_request($site, '/', $owner);
        bts_check($refused['status'] === 302 && !str_contains($refused['location'], 'bms-shared') && count($rows()) === 1, 'A token of another form (' . bts_show(strlen($wrong) > 12 ? substr($wrong, 0, 6) . '…' . strlen($wrong) : $wrong) . ') takes nothing');
    }

    $reader = $signIn($token, 'reader')['cookies'];
    $commenter = bts_request($site, '/admin/share-target.php?pending=' . $token, $reader);
    bts_check($commenter['status'] === 403 && count($rows()) === 1, 'A commenter who signs in with the token is refused and takes nothing (HTTP ' . $commenter['status'] . ')');
    $signedIn = $signIn($token);
    $taken = bts_request($site, $signedIn['response']['location'], $signedIn['cookies']);
    bts_check(str_ends_with($taken['location'], '/?bms-shared=1') && $composer(bts_request($site, '/?bms-shared=1', $signedIn['cookies'])['body'])['ready'] && $rows() === [], 'The owner then signs in and takes it');

    $twice = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/pwa.php';
        $token = bms_share_target_hold(['title' => 'Twice', 'text' => 'Taken once.', 'url' => '']);
        bts_out([bms_share_target_take_held($token, time()), bms_share_target_take_held($token, time())]);
        PHP);
    bts_check($twice === [['share' => ['title' => 'Twice', 'text' => 'Taken once.', 'url' => ''], 'signed_in_before' => false], ['share' => [], 'signed_in_before' => false]] && $rows() === [],
        'Of two takes of one token, the first gets the share and the second nothing');
});

bts_section('A share opens only in a session that signed in after it was sent', static function () use ($context, $noLonger): void {
    ['site' => $site, 'pdo' => $pdo, 'prefix' => $prefix, 'shared' => $shared, 'share' => $share, 'rows' => $rows, 'token' => $tokenOf, 'signIn' => $signIn, 'composer' => $composer, 'flash' => $flash] = $context;
    $pdo->exec('DELETE FROM `' . $prefix . "throttle_hits` WHERE bucket = 'share_target'");
    $notOpened = 'What was shared was not opened: it was sent while signed out, after this browser signed in. Share it again.';

    // Signed in a second or more before the share is sent.
    $owner = share_owner($site);
    $remembered = bts_login($site, 'owner', BTS_OWNER_PASSWORD, ['remember' => true]);
    sleep(1);
    $phone = [];
    $token = $tokenOf($share($phone, $shared));
    $opened = bts_request($site, '/admin/share-target.php?pending=' . $token, $owner);
    $home = bts_request($site, '/', $owner);
    bts_check($token !== '' && $opened['status'] === 302 && !str_contains($opened['location'], 'bms-shared') && $composer($home['body'])['body'] === '' && str_contains($flash($home['body']), $notOpened),
        'An owner who was already signed in when the share was sent gets nothing from it, and is told why (' . $flash($home['body']) . ')');
    bts_check($rows() === [], 'The share is gone, taken once all the same');
    $later = $signIn($token);
    bts_request($site, $later['response']['location'], $later['cookies']);
    bts_check(str_contains($flash(bts_request($site, '/', $later['cookies'])['body']), $noLonger), 'Signing in again afterwards finds nothing waiting');

    // A remembered device whose session has ended signs back in on its own.
    $device = ['bms_remember' => (string)($remembered['bms_remember'] ?? '')];
    $token = $tokenOf($share($phone, $shared));
    $back = bts_request($site, '/admin/share-target.php?pending=' . $token, $device);
    $home = bts_request($site, '/', $device);
    bts_check($token !== '' && $back['status'] === 302 && !str_contains($back['location'], 'bms-shared') && str_contains($flash($home['body']), $notOpened) && $composer($home['body'])['body'] === '' && $rows() === [],
        'A remembered device that signs back in with the link counts from when it was remembered: it gets nothing, and is told why');

    share_clear($site);
    $device = ['bms_remember' => (string)($device['bms_remember'] ?? '')];
    $own = $share($device, $shared);
    $filled = $composer(bts_request($site, '/?bms-shared=1', $device)['body']);
    bts_check(str_ends_with($own['location'], '/?bms-shared=1') && $filled['ready'] && !$filled['any_notice'] && $rows() === [], 'A remembered device\'s own share signs it back in and reaches the composer, with no record kept');

    $unknown = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/pwa.php';
        $token = bms_share_target_hold(['title' => 'Unknown', 'text' => 'No sign-in time.', 'url' => '']);
        bts_out(bms_share_target_take_held($token, 0));
        PHP);
    bts_check($unknown === ['share' => [], 'signed_in_before' => true] && $rows() === [], 'A session whose sign-in time is not known, as one from before the upgrade, gets nothing from a share');
});

bts_section('At most 200 shares wait at once', static function () use ($context): void {
    ['site' => $site, 'pdo' => $pdo, 'prefix' => $prefix, 'table' => $table, 'shared' => $shared, 'share' => $share, 'rows' => $rows, 'token' => $tokenOf, 'signIn' => $signIn, 'composer' => $composer, 'refused' => $refused] = $context;
    $pdo->exec('DELETE FROM `' . $prefix . "throttle_hits` WHERE bucket = 'share_target'");
    $pdo->exec('DELETE FROM `' . $table . '`');
    $waiting = static fn(): int => (int)$pdo->query('SELECT COUNT(*) FROM `' . $table . '` WHERE expires_at > UTC_TIMESTAMP()')->fetchColumn();
    $insert = $pdo->prepare('INSERT INTO `' . $table . '` (token_hash, title, body_text, url, created_at, expires_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL 600 SECOND)');
    for ($index = 1; $index <= 199; $index++) {
        $insert->execute([hash('sha256', 'waiting-' . $index), 'Waiting', 'Share ' . $index . '.', '']);
    }
    $phone = [];
    $token = $tokenOf($share($phone, $shared));
    bts_check($token !== '' && $waiting() === 200, 'With 199 shares waiting, a share is kept, the 200th (' . $waiting() . ' waiting)');

    $log = bts_site($site)['root'] . '/http.log';
    $logBefore = strlen((string)@file_get_contents($log));
    $full = $share($phone, $shared);
    bts_check($refused($full, 503, 'What you shared could not be kept while you sign in. Sign in first, then share it again.') && $waiting() === 200 && count($rows()) === 200,
        'With 200 waiting, the next share is not kept, and its sender is asked to sign in first (HTTP ' . $full['status'] . ', ' . count($rows()) . ' kept)');
    bts_check(!str_contains(substr((string)@file_get_contents($log), $logBefore), 'error [share-target]'), 'A share refused at the limit is not logged as an error');

    $pdo->exec('UPDATE `' . $table . "` SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE token_hash = '" . hash('sha256', 'waiting-1') . "'");
    $next = $tokenOf($share($phone, $shared));
    bts_check($next !== '' && $waiting() === 200 && count($rows()) === 200, 'A share past its time does not count: the next share takes its place, and it is deleted (' . $waiting() . ' waiting)');
    bts_check($refused($share($phone, $shared), 503, 'What you shared could not be kept while you sign in. Sign in first, then share it again.') && $waiting() === 200, 'Full again, the next is not kept');

    $owner = share_owner($site);
    $sent = $share($owner, $shared);
    bts_check(str_ends_with($sent['location'], '/?bms-shared=1') && $composer(bts_request($site, '/?bms-shared=1', $owner)['body'])['ready'] && $waiting() === 200,
        'A signed-in owner\'s share is not held, so it reaches the composer all the same');

    $signedIn = $signIn($next);
    bts_request($site, $signedIn['response']['location'], $signedIn['cookies']);
    $filled = $composer(bts_request($site, '/?bms-shared=1', $signedIn['cookies'])['body']);
    bts_check($filled['ready'] && $filled['notice'] && $waiting() === 199, 'A share kept at the limit is taken after sign-in like any other, which frees its place');
    bts_check($tokenOf($share($phone, $shared)) !== '' && $waiting() === 200, 'The place it freed takes the next share');
    $pdo->exec('DELETE FROM `' . $table . '`');
});

bts_section('What a share keeps', static function () use ($context): void {
    ['site' => $site, 'share' => $share, 'rows' => $rows, 'token' => $tokenOf, 'signIn' => $signIn, 'composer' => $composer] = $context;
    $phone = [];
    $long = ['title' => str_repeat('🌊', 400), 'text' => str_repeat('😀', 12000), 'url' => 'https://example.com/' . str_repeat('a', 3000)];
    $token = $tokenOf($share($phone, $long));
    $held = $rows()[0] ?? [];
    $title = str_repeat('🌊', 300);
    $text = str_repeat('😀', 10000);
    $url = 'https://example.com/' . str_repeat('a', 2028);
    bts_check($token !== '' && ($held['title'] ?? '') === $title && ($held['body_text'] ?? '') === $text && ($held['url'] ?? '') === $url,
        'A long share keeps 300 characters of title, 10,000 of text and 2,048 of web address (' . ($held['title_chars'] ?? '?') . ', ' . ($held['text_chars'] ?? '?') . ', ' . ($held['url_chars'] ?? '?') . ')');
    // A web address is ASCII, one byte a character: FILTER_VALIDATE_URL
    // takes no other.
    bts_check(strlen((string)($held['title'] ?? '')) + strlen((string)($held['body_text'] ?? '')) + strlen((string)($held['url'] ?? '')) === 1200 + 40000 + 2048, 'Its record holds 43,248 bytes of shared text, the most a share can hold');
    $signedIn = $signIn($token);
    $owner = $signedIn['cookies'];
    bts_request($site, $signedIn['response']['location'], $owner);
    bts_check($composer(bts_request($site, '/?bms-shared=1', $owner)['body'])['body'] === $title . "\n\n" . $text . "\n\n" . $url, 'It reaches the composer as it was kept');

    $phone = [];
    $token = $tokenOf($share($phone, ['title' => 'Fish &amp; chips', 'text' => "Low tide\x07 at dawn.\r\nSecond line.", 'url' => 'ftp://example.com/tide']));
    $held = $rows()[0] ?? [];
    bts_check($token !== '' && ($held['title'] ?? '') === 'Fish &amp; chips' && ($held['body_text'] ?? '') === "Low tide at dawn.\nSecond line." && ($held['url'] ?? null) === '',
        'Text is kept as it was shared, without control characters, and a web address only when it is http or https');
    $signedIn = $signIn($token);
    bts_request($site, $signedIn['response']['location'], $signedIn['cookies']);
    bts_check($rows() === [], 'Taking it deletes it');

    // What is shared is cleaned once on its way in and once on its way to
    // the composer, as a signed-in owner's share is, so a share that names
    // an entity in its text reaches the composer the same either way.
    $named = ['title' => 'Fish &amp;amp;amp; chips', 'text' => 'Tide tables use &amp;lt;br&amp;gt; and &amp;amp;nbsp;.', 'url' => ''];
    $phone = [];
    $signedIn = $signIn($tokenOf($share($phone, $named)));
    bts_request($site, $signedIn['response']['location'], $signedIn['cookies']);
    $afterSignIn = $composer(bts_request($site, '/?bms-shared=1', $signedIn['cookies'])['body'])['body'];
    $owner = share_owner($site);
    $share($owner, $named);
    $whileSignedIn = $composer(bts_request($site, '/?bms-shared=1', $owner)['body'])['body'];
    bts_check($afterSignIn === "Fish &amp;amp;amp; chips\n\nTide tables use &amp;lt;br&amp;gt; and &amp;amp;nbsp;." && $afterSignIn === $whileSignedIn,
        'A share fills the composer after sign-in as it does when sent signed in (' . bts_show($afterSignIn) . ', ' . bts_show($whileSignedIn) . ')');

    $phone = [];
    $address = '/admin/share-target.php?' . http_build_query(['title' => 'From the address', 'text' => 'Not a share.']);
    $fromAddress = bts_request($site, $address, $phone, ['url' => 'https://example.com/only']);
    $held = $rows()[0] ?? [];
    bts_check($tokenOf($fromAddress) !== '' && ($held['title'] ?? null) === '' && ($held['body_text'] ?? null) === '' && ($held['url'] ?? '') === 'https://example.com/only', 'Only the POST body is read, never the address');
    $signedIn = $signIn($tokenOf($fromAddress));
    bts_request($site, $signedIn['response']['location'], $signedIn['cookies']);
});

bts_section('A share waits while the composer holds a text that was not posted', static function () use ($context): void {
    ['site' => $site, 'pdo' => $pdo, 'prefix' => $prefix, 'share' => $share, 'composer' => $composer] = $context;
    $pdo->exec('DELETE FROM `' . $prefix . "throttle_hits` WHERE bucket = 'share_target'");
    // The first of them was shared too, and refused with other words.
    $waits = 'What you shared earlier was not posted yet. Post it or discard it, and what you just shared comes next.';
    $owner = share_owner($site);
    $send = static function (string $words) use ($share, &$owner): void {
        $share($owner, ['title' => '', 'text' => $words, 'url' => '']);
    };
    $open = static function (string $path = '/?bms-shared=1') use ($site, &$owner, $composer, $waits): array {
        $html = bts_request($site, $path, $owner)['body'];
        return $composer($html) + ['waits' => str_contains($html, $waits), 'html' => $html];
    };
    /** Post $html's composer with $text while the posts can't be written, so it keeps the text. */
    $fail = static function (string $html, string $text) use ($site, &$owner, $pdo, $prefix): void {
        $fields = bts_form_fields($html, 'name="stream_body"');
        $pdo->exec("RENAME TABLE `{$prefix}posts` TO `{$prefix}posts_away`");
        try {
            bts_request($site, '/admin/quick-post.php', $owner, ['stream_body' => $text, 'stream_submit_action' => 'publish'] + $fields);
        } finally {
            $pdo->exec("RENAME TABLE `{$prefix}posts_away` TO `{$prefix}posts`");
        }
    };
    $post = static function (string $html) use ($site, &$owner): void {
        bts_request($site, '/admin/quick-post.php', $owner, ['stream_submit_action' => 'publish'] + bts_form_fields($html, 'name="stream_body"'));
    };

    $send('Kowalski first share');
    $fail($open()['html'], 'Kowalski first share, edited');
    $send('Kowalski second share');
    $kept = $open();
    bts_check($kept['body'] === 'Kowalski first share, edited' && !$kept['ready'] && $kept['waits'],
        'The composer shows the text that was not posted, says what was shared comes after it, and not that it is ready (' . bts_show($kept['body']) . ')');
    bts_check($open()['waits'], 'The share is still waiting when the page is opened again');

    // A reply's composer takes nothing.
    bts_run($site, "bms_set_setting('activitypub_enabled', '1');\nbts_out(true);");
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
    $reply = $open('/following/conversation/?object=' . rawurlencode($note));
    bts_check($reply['body'] === '' && !$reply['ready'] && !$reply['waits'], 'A reply\'s composer takes nothing that was shared (' . bts_show($reply['body']) . ')');
    bts_run($site, "bms_set_setting('activitypub_enabled', '0');\nbts_out(true);");

    $home = $open('/');
    bts_check($home['body'] === 'Kowalski first share, edited' && $home['waits'], 'Home at its own address has what was shared first too, and the other still waits (' . bts_show($home['body']) . ')');

    $post($open()['html']);
    bts_check(trim((string)(bts_row($site, 'posts', '1=1', [], 'id DESC')['content_body'] ?? '')) === 'Kowalski first share, edited', 'The older text is posted');
    $next = $open();
    bts_check($next['body'] === 'Kowalski second share' && $next['ready'] && !$next['waits'], 'Then the composer has the share (' . bts_show($next['body']) . ')');
    // A text that was typed and refused is its own composer's: another one has the share.
    $post($next['html']);
    $fail($open()['html'], 'Kowalski typed here');
    $send('Kowalski third share');
    $typed = $open();
    bts_check($typed['body'] === 'Kowalski typed here' && str_contains($typed['html'], 'This text was not posted yet. Post it or discard it, and what you just shared comes next.'), 'A text that was typed is said to be a text, and the share waits behind it');
    $home = $open('/');
    bts_check($home['body'] === 'Kowalski third share' && $home['ready'], 'A composer without that text, as Home at its own address, has the share (' . bts_show($home['body']) . ')');
    $still = $open();
    bts_check($still['body'] === 'Kowalski typed here' && str_contains($still['html'], 'This text was not posted yet. Post it or discard it, and the next one comes up.'), 'Once the share is in a composer, the older text stays, and is said to come before it');
    $post($still['html']);
    $next = $open();
    bts_check($next['body'] === 'Kowalski third share', 'Posted, it leaves the composer to the share (' . bts_show($next['body']) . ')');

    // The composer that Admin opens is for a new post: it hasn't what was refused on Home, nor has Home what was refused there.
    $post($next['html']);
    $fail($open('/')['html'], 'Kowalski at home');
    $there = array_map($open, ['/', '/?compose=1', '/?bms-shared=1']);
    bts_check_same(array_column($there, 'body'), ['Kowalski at home', '', ''], 'A refused text is in the composer where it was sent, and in no other of that sign-in:');
    $fail($there[1]['html'], 'Kowalski in Admin');
    bts_check_same(array_column(array_map($open, ['/', '/?compose=1', '/?bms-shared=1']), 'body'), ['Kowalski at home', 'Kowalski in Admin', ''], 'so another text sent there takes the place of none:');
    // Another sign-in finds both where they were sent, and on Home what is left elsewhere, after what was shared.
    [$owner, $desk] = [bts_login($site), $owner];
    bts_check_same(array_column(array_map($open, ['/', '/?compose=1', '/?bms-shared=1']), 'body'), ['Kowalski at home', 'Kowalski in Admin', ''], 'Another sign-in has each where it was sent:');
    $post($open('/')['html']);
    $next = $open('/');
    bts_check($next['body'] === 'Kowalski in Admin' && str_contains($next['html'], 'This text was not posted yet. Post it or discard it.'), 'and once Home has none of its own, the other one is there too (' . bts_show($next['body']) . ')');
    $send('Kowalski over the text');
    $over = array_map($open, ['/?bms-shared=1', '/', '/?compose=1']);
    bts_check($over[0]['body'] === 'Kowalski over the text' && $over[0]['ready'] && $over[1]['body'] === 'Kowalski over the text' && str_contains($over[1]['html'], 'What you shared earlier was not posted yet. Post it or discard it, and the next one comes up.'), 'What was just shared comes before it, on its own page and on Home (' . bts_show(array_column($over, 'body')) . ')');
    $post($over[1]['html']);
    $next = $open('/');
    bts_check($next['body'] === 'Kowalski in Admin', 'Posted, the share leaves Home to it (' . bts_show($next['body']) . ')');
    $owner = $desk;
    bts_check_same(array_column(array_map($open, ['/', '/?compose=1']), 'body'), ['', 'Kowalski in Admin'], 'The sign-in that sent it has it where it was:');
    $next = $open('/?compose=1');

    // A refused Post whose text is blank is no text to post: the share fills the composer.
    bts_request($site, '/admin/quick-post.php', $owner, ['stream_body' => '', 'stream_submit_action' => 'publish'] + bts_form_fields($next['html'], 'name="stream_body"'));
    $send('Kowalski fourth share');
    $empty = $open();
    bts_check($empty['body'] === 'Kowalski fourth share' && $empty['ready'] && !$empty['waits'], 'After a refused Post without text, the composer has the share (' . bts_show($empty['body']) . ')');

    // A blank Post without a share leaves nothing to say.
    $post($empty['html']);
    // A form opened before an upgrade says 0 for no place.
    foreach ([[], ['location_place_id' => '0']] as $sent) {
        $asPicker = $open();
        bts_request($site, '/admin/quick-post.php', $owner, ['stream_body' => '', 'stream_submit_action' => 'publish'] + $sent + bts_form_fields($asPicker['html'], 'name="stream_body"'));
        $blank = $open();
        bts_check($blank['body'] === '' && !str_contains($blank['html'], 'not posted yet'), 'A blank Post is refused, and the composer opened again says nothing of it' . ($sent !== [] ? ', also of one from a form opened before an upgrade' : ''));
    }
    // A refused Post with a place has it back by its name.
    $place = (int)bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/places.php'; bts_out((int)bms_place_save(['name' => 'Kowalski Mill', 'category' => 'store', 'locality' => 'Lebanon', 'region' => 'Indiana', 'latitude' => '40.1', 'longitude' => '-86.1'])['id']);");
    $picker = static function () use ($open): array {
        $html = $open()['html'];
        preg_match_all('#<(?:strong|span) data-place-selected-(?:primary|secondary)>(.*?)</#', $html, $labels);
        $form = bts_form_fields($html, 'name="stream_body"');
        return [html_entity_decode(implode(' / ', $labels[1])), $form['location_place_id'], $form['location_display_mode']];
    };
    bts_request($site, '/admin/quick-post.php', $owner, ['stream_body' => 'Kowalski at the mill', 'stream_schedule_enabled' => '1', 'stream_submit_action' => 'schedule', 'stream_scheduled_at' => '', 'location_place_id' => (string)$place, 'location_place_picked' => '1', 'location_display_mode' => 'city'] + bts_form_fields($blank['html'], 'name="stream_body"'));
    $shown = $picker();
    bts_run($site, 'bts_out($pdo->exec("DELETE FROM `{$prefix}places` WHERE id = " . (int)$arguments[0]));', [$place]);
    bts_check_same([$shown, $picker()], [['Lebanon / Indiana', (string)$place, 'city'], [' / ', '', 'exact']], 'A refused Post with a place has it back as the post would show it, and without it once the place is deleted:');
    $post($open()['html']);

    // Ten refused texts, each of a composer of its own, and what was shared are all kept.
    $owner = share_owner($site);
    $words = static fn(int $number): string => 'Kowalski kept ' . $number;
    foreach (range(1, 10) as $number) {
        $fail($open('/?kept=' . $number)['html'], $words($number));
    }
    $send('Kowalski beside ten');
    $beside = $open();
    $texts = array_map(static fn(int $number): string => $open('/?kept=' . $number)['body'], range(1, 10));
    bts_check($beside['body'] === 'Kowalski beside ten' && $texts === array_map($words, range(1, 10)), 'With ten refused texts kept, a share shown in a composer takes the place of none (' . bts_show([$beside['body'], $texts]) . ')');
    // So are ten of one address, each of a page of its own.
    $owner = share_owner($site);
    $pages = array_map(static fn(int $number): string => $open('/')['html'], range(1, 11));
    $send('Kowalski beside ten');
    $open();
    foreach (range(1, 10) as $number) {
        $fail($pages[$number - 1], $words($number));
    }
    $texts = static fn(): array => array_column(share_kept($site)['texts'], 'stream_body');
    $ten = $texts();
    $fail($pages[10], $words(11));
    bts_check_same([$ten, $texts()], [['Kowalski beside ten', ...array_map($words, range(1, 10))], ['Kowalski beside ten', ...array_map($words, range(2, 11))]], 'Ten refused texts are kept beside a share, and an eleventh takes the place of the oldest text:');

    // Promised to come next, a share waits for it past its 15 minutes.
    $owner = share_owner($site);
    $send('Kowalski promised one');
    $fail($open()['html'], 'Kowalski promised one, edited');
    $send('Kowalski promised two');
    bts_check($open()['waits'], 'The composer says the second share comes next');
    share_age($site, 1200);
    $post($open()['html']);
    $next = $open();
    bts_check($next['body'] === 'Kowalski promised two', 'Posted twenty minutes later, the share it promised is there (' . bts_show($next['body']) . ')');
    $post($next['html']);
    // One no one was told about waits its 15 minutes and no longer.
    $send('Kowalski unannounced');
    share_age($site, 1200);
    bts_check($open()['body'] === '', 'A share no one was told about is gone after 15 minutes');
    // Nor is one that only a page no one sees said would come next.
    $owner = share_owner($site);
    $send('Kowalski unseen one');
    $fail($open()['html'], 'Kowalski unseen one, edited');
    $send('Kowalski unseen two');
    bts_request($site, '/', $owner, null, ['method' => 'HEAD']);
    share_age($site, 1200);
    bts_check(!$open()['waits'], 'A HEAD promises nothing: the share that waited past its time is gone');
    $post($open()['html']);
    $owner = share_owner($site);

    // A text kept from a form the session no longer knows is cleared once
    // it is posted, and the share comes then.
    $owner = share_owner($site);
    $post($open()['html']);
    bts_request($site, '/admin/quick-post.php', $owner, ['stream_body' => 'Kowalski old form', 'stream_submit_action' => 'publish', 'composer_request_key' => str_repeat('a', 32)] + bts_form_fields($open()['html'], 'name="stream_body"'));
    $send('Kowalski fifth share');
    $post($open()['html']);
    $next = $open();
    bts_check($next['body'] === 'Kowalski fifth share' && !$next['waits'], 'Text kept from an expired form is posted once, and the share comes next (' . bts_show($next['body']) . ')');
    $post($next['html']);
    $next = $open();

    // A save that was never confirmed can't be sent again from there.
    $file = bts_site($site)['root'] . '/admin/quick-post.php';
    $code = (string)file_get_contents($file);
    $fields = bts_form_fields($next['html'], 'name="stream_body"');
    file_put_contents($file, str_replace('$requestStarted = true;', '$requestStarted = true; exit;', $code));
    try {
        bts_request($site, '/admin/quick-post.php', $owner, ['stream_body' => 'Kowalski unconfirmed', 'stream_submit_action' => 'publish'] + $fields);
    } finally {
        file_put_contents($file, $code);
    }
    bts_request($site, '/admin/quick-post.php', $owner, ['stream_body' => 'Kowalski unconfirmed', 'stream_submit_action' => 'publish', 'return_to' => '/?bms-shared=1'] + $fields);
    $send('Kowalski sixth share');
    $unconfirmed = $open();
    bts_check($unconfirmed['body'] === 'Kowalski unconfirmed' && !$unconfirmed['waits'] && str_contains($unconfirmed['html'], 'This text may not have been posted. Check your Stream and Drafts first. If it isn&#039;t there, copy it before you discard it. What you just shared comes next.'),
        'After a save that was not confirmed, the composer does not say to post it (' . bts_show($unconfirmed['body']) . ')');
    $refused = bts_request($site, '/admin/quick-post.php', $owner, ['stream_submit_action' => 'publish'] + bts_form_fields($unconfirmed['html'], 'name="stream_body"'), ['headers' => ['Accept: application/json']]);
    bts_check(str_contains($refused['body'], 'The previous save could not be confirmed.'), 'It can\'t be posted from there (HTTP ' . $refused['status'] . ')');
    $context['discard']($owner, '/?bms-shared=1');
    $next = $open();
    bts_check($next['body'] === 'Kowalski sixth share' && $next['ready'], 'Discarded, it leaves the composer to the share (' . bts_show($next['body']) . ')');
    // The file ends by checking that no share was published.
    $pdo->exec('DELETE FROM `' . $prefix . "posts` WHERE content_body LIKE '%Kowalski %'");
});

bts_section('Several shares wait their turn', static function () use ($context): void {
    ['site' => $site, 'pdo' => $pdo, 'prefix' => $prefix, 'share' => $share, 'composer' => $composer, 'rows' => $rows, 'token' => $tokenOf, 'table' => $table] = $context;
    $calm = static fn() => $pdo->exec('DELETE FROM `' . $prefix . "throttle_hits` WHERE bucket = 'share_target'");
    $owner = share_owner($site);
    $send = static function (string $words) use ($share, &$owner, $calm): array {
        $calm();
        return $share($owner, ['title' => '', 'text' => $words, 'url' => '']);
    };
    $open = static function () use ($site, &$owner, $composer): array {
        $html = bts_request($site, '/', $owner)['body'];
        return $composer($html) + ['html' => $html];
    };
    $post = static function (string $html) use ($site, &$owner): void {
        bts_request($site, '/admin/quick-post.php', $owner, ['stream_submit_action' => 'publish'] + bts_form_fields($html, 'name="stream_body"'));
    };
    foreach (['Kowalski turn one', 'Kowalski turn two', 'Kowalski turn two', 'Kowalski turn three'] as $words) {
        $send($words);
    }
    $got = [];
    $said = [];
    for ($turn = 0; $turn < 4; $turn++) {
        $page = $open();
        $got[] = $page['body'];
        $said[] = preg_match('/Shared content is ready\.[^<]*/', $page['html'], $match) === 1 ? trim($match[0]) : '';
        if ($page['body'] !== '') {
            $post($page['html']);
        }
    }
    bts_check_same($got, ['Kowalski turn one', 'Kowalski turn two', 'Kowalski turn three', ''], 'Three shares, one sent twice, each posted in turn');
    bts_check_same($said, ['Shared content is ready. Edit it, then hit Post. 2 more shares are waiting, and come next.', 'Shared content is ready. Edit it, then hit Post. Another share is waiting, and comes next.', 'Shared content is ready. Edit it, then hit Post.', ''], 'What the composer says of the ones that wait');

    // One a page gives back goes before those that came since.
    $send('Kowalski given back');
    bts_request($site, '/', $owner, null, ['method' => 'HEAD']);
    $send('Kowalski came since');
    $first = $open();
    $post($first['html']);
    $second = $open();
    $post($second['html']);
    bts_check_same([$first['body'], $second['body']], ['Kowalski given back', 'Kowalski came since'], 'A share given back comes first');

    // Shared again, the same words wait from then.
    $send('Kowalski shared twice');
    share_age($site, 890);
    $send('Kowalski shared twice');
    share_age($site, 20);
    $page = $open();
    bts_check_same($page['body'], 'Kowalski shared twice', 'Shared again before its time ran out, a share waits from then');
    $post($page['html']);

    // A session an earlier version left holds one share, not a list.
    share_session_edit($site, $owner, static fn(string $data): string => $data . 'bms_share_target_pending|' . serialize(['title' => '', 'text' => 'Kowalski old form', 'url' => '', 'created_at' => time(), 'sent_signed_out' => false]));
    bts_check_same($open()['body'], 'Kowalski old form', 'A share an earlier version kept still arrives');

    // At most 20 wait.
    $owner = share_owner($site);
    for ($number = 1; $number <= 20; $number++) {
        $send('Kowalski queued ' . $number);
    }
    $refused = $send('Kowalski queued 21');
    $home = bts_request($site, '/', $owner)['body'];
    bts_check($refused['status'] === 302 && str_contains($home, 'This one was not kept: 20 shares are waiting already.'), 'The 21st share is refused, and the owner is told');
    bts_check(str_contains($home, '19 more shares are waiting') && $composer($home)['body'] === 'Kowalski queued 1', 'None of the 20 is dropped');

    // With 20 waiting, a share held for sign-in is not taken from where it is held.
    $calm();
    $phone = [];
    $token = $tokenOf($share($phone, ['title' => '', 'text' => 'Kowalski held one', 'url' => '']));
    $owner = $context['signIn']($token)['cookies'];
    for ($number = 1; $number <= 20; $number++) {
        $send('Kowalski waiting ' . $number);
    }
    $back = bts_request($site, '/admin/share-target.php?pending=' . $token, $owner);
    bts_check($back['status'] === 429 && str_contains($back['body'], 'This one is not opened yet: 20 shares are waiting already.') && count($rows()) === 1, 'A held share is not opened, and stays held (HTTP ' . $back['status'] . ')');
    $post($open()['html']);
    $again = bts_request($site, '/admin/share-target.php?pending=' . $token, $owner);
    bts_check(str_ends_with($again['location'], '/?bms-shared=1') && $rows() === [], 'With room, the same address opens it (HTTP ' . $again['status'] . ')');
    $pdo->exec('DELETE FROM `' . $table . '`');
    $pdo->exec('DELETE FROM `' . $prefix . "posts` WHERE content_body LIKE '%Kowalski %'");
});

bts_section('A share stays until it is posted or discarded', static function () use ($context): void {
    ['site' => $site, 'pdo' => $pdo, 'prefix' => $prefix, 'share' => $share, 'composer' => $composer, 'signIn' => $signIn, 'token' => $tokenOf, 'discard' => $discard] = $context;
    $send = static function (array &$cookies, string $words) use ($share, $pdo, $prefix): array {
        $pdo->exec('DELETE FROM `' . $prefix . "throttle_hits` WHERE bucket = 'share_target'");
        return $share($cookies, ['title' => '', 'text' => $words, 'url' => '']);
    };
    $open = static function (array &$cookies, string $path = '/') use ($site, $composer): array {
        $html = bts_request($site, $path, $cookies)['body'];
        return $composer($html) + ['html' => $html, 'discard' => str_contains($html, 'name="composer_discard"')];
    };
    $post = static function (array &$cookies, string $html, array $with = []) use ($site): array {
        return (array)json_decode(bts_request($site, '/admin/quick-post.php', $cookies, $with + ['stream_submit_action' => 'publish'] + bts_form_fields($html, 'name="stream_body"'), ['headers' => ['Accept: application/json']])['body'], true);
    };
    $posted = static fn(string $text): int => count(array_keys(array_map('trim', $pdo->query('SELECT content_body FROM `' . $prefix . 'posts`')->fetchAll(PDO::FETCH_COLUMN)), $text, true));

    $owner = share_owner($site);
    bts_check(!$open($owner)['discard'], 'An empty composer has no Discard button');
    $send($owner, 'Kowalski stays');
    $shown = $open($owner, '/?bms-shared=1');
    share_age($site, 1200);
    $again = [$open($owner), $open($owner, '/?bms-shared=1'), $open($owner, '/admin/stream-composer.php?return_to=%2Fstream%2F')];
    bts_check($shown['body'] === 'Kowalski stays' && $shown['ready'] && $shown['discard'], 'A share is shown with a Discard button beside it');
    bts_check(array_column($again, 'body') === array_fill(0, 3, 'Kowalski stays') && !in_array(false, array_column($again, 'discard'), true) && str_contains($again[0]['html'], 'What you shared earlier was not posted yet. Post it or discard it.'),
        'Twenty minutes later it is in Home, in the page of the share and in a composer for another page (' . bts_show(array_column($again, 'body')) . ')');
    $first = $post($owner, $shown['html']);
    $second = $post($owner, $again[0]['html']);
    bts_check(($first['ok'] ?? null) === true && ($second['ok'] ?? null) === true && $posted('Kowalski stays') === 1, 'Posted from two of them, it is one post (' . $posted('Kowalski stays') . ')');
    bts_check($open($owner)['body'] === '' && !$open($owner)['discard'], 'and it is gone from the composer');

    // Edited in one composer and not posted, the next has it as it was shared. Refused, it is kept as it was sent, in each.
    $send($owner, 'Kowalski edited');
    $page = $open($owner);
    $post($owner, $page['html'], ['stream_body' => 'Kowalski edited, and refused', 'stream_slug' => 'stream']);
    $home = $open($owner, '/?page=1');
    bts_check($home['body'] === 'Kowalski edited, and refused', 'A share that was refused is kept as it was sent, for each composer (' . bts_show($home['body']) . ')');
    // Shared again: the same words have their place already, others wait.
    $discard($owner);
    $send($owner, 'Kowalski once');
    $open($owner);
    $repeated = $send($owner, 'Kowalski once');
    $send($owner, 'Kowalski next');
    $page = $open($owner);
    bts_check(str_ends_with($repeated['location'], '/?bms-shared=1') && $page['body'] === 'Kowalski once' && str_contains($page['html'], 'What you shared earlier was not posted yet. Post it or discard it, and what you just shared comes next.'), 'A second share waits behind it, and is said to come next');
    $post($owner, $page['html']);
    $next = $open($owner);
    bts_check($next['body'] === 'Kowalski next' && $next['ready'], 'Shared twice while the composer held it, it came once (' . bts_show($next['body']) . ')');

    // Discard needs the form token, and forgets the one text it stands beside.
    $third = $open($owner);
    $fields = bts_form_fields($third['html'], 'name="composer_discard"');
    $forged = bts_request($site, '/admin/quick-post.php', $owner, ['csrf_token' => 'x'] + $fields);
    bts_check($forged['status'] !== 302 && $open($owner)['body'] === 'Kowalski next', 'Discard without the form token discards nothing (HTTP ' . $forged['status'] . ')');
    $send($owner, 'Kowalski last');
    $discarded = bts_request($site, '/admin/quick-post.php', $owner, $fields);
    $after = $open($owner);
    bts_check($discarded['status'] === 302 && $after['body'] === 'Kowalski last' && $after['ready'] && str_contains($after['html'], 'The text was discarded.'), 'Discard forgets the text beside it, says so, and the next share comes (' . bts_show($after['body']) . ')');
    bts_request($site, '/admin/quick-post.php', $owner, $fields);
    $after = $open($owner);
    bts_check($after['body'] === 'Kowalski last' && str_contains($after['html'], 'There was nothing left to discard: that text was posted or discarded already.'), 'Pressed again, it leaves the next one alone');
    bts_check($posted('Kowalski next') === 0, 'What was discarded is not posted');
    // A Post with the box emptied lets go of the text. Discard still stands there, and says that it is gone.
    $emptied = (array)json_decode(bts_request($site, '/admin/quick-post.php', $owner, ['stream_body' => '', 'stream_submit_action' => 'publish'] + bts_form_fields($after['html'], 'name="stream_body"'), ['headers' => ['Accept: application/json']])['body'], true);
    bts_request($site, '/admin/quick-post.php', $owner, ['composer_discard' => (string)($emptied['request_key'] ?? '')] + bts_form_fields($after['html'], 'name="composer_discard"'));
    $after = $open($owner);
    bts_check(($emptied['ok'] ?? null) === false && $after['body'] === '' && str_contains($after['html'], 'The text was discarded.') && $posted('Kowalski last') === 0, 'After a Post with the box emptied, Discard says that the text is gone (' . bts_show([$emptied['message'] ?? null, $after['body']]) . ')');

    // Where it came from is said each time.
    $phone = [];
    $token = $tokenOf($send($phone, 'Kowalski signed out'));
    $browser = $signIn($token)['cookies'];
    bts_request($site, '/admin/share-target.php?pending=' . $token, $browser);
    $pages = [$open($browser, '/?bms-shared=1'), $open($browser), $open($browser)];
    $post($browser, $pages[2]['html'], ['stream_slug' => 'stream']);
    $pages[] = $open($browser);
    bts_check(array_column($pages, 'notice') === [true, true, true, true] && array_unique(array_column($pages, 'body')) === ['Kowalski signed out'], 'The notice that a share was sent while signed out comes with it each time, after a refused Post too');
    // A reply's composer has neither the share nor its button.
    bts_run($site, "bms_set_setting('activitypub_enabled', '1');\nbts_out(true);");
    $reply = $open($browser, '/following/conversation/?object=' . rawurlencode('https://alpha.fixture.test/users/ann/statuses/1'));
    bts_run($site, "bms_set_setting('activitypub_enabled', '0');\nbts_out(true);");
    bts_check($reply['body'] === '' && !$reply['discard'], 'A reply\'s composer does not take a share the Stream\'s composer keeps (' . bts_show($reply['body']) . ')');
    $pdo->exec('DELETE FROM `' . $prefix . "posts` WHERE content_body LIKE '%Kowalski %'");
});

bts_section('Texts that were not posted are kept until they are', static function () use ($context): void {
    ['site' => $site, 'pdo' => $pdo, 'prefix' => $prefix] = $context;
    $owner = share_owner($site);
    $home = static function () use ($site, &$owner): string {
        return bts_request($site, '/', $owner)['body'];
    };
    $held = static fn(string $html): string => preg_match('#<textarea[^>]*\bname="stream_body"[^>]*>(.*?)</textarea>#s', $html, $match) === 1 ? trim(html_entity_decode($match[1], ENT_QUOTES, 'UTF-8')) : '';
    $send = static function (string $html, string $text, array $with = []) use ($site, &$owner): array {
        $answer = bts_request($site, '/admin/quick-post.php', $owner, array_merge(bts_form_fields($html, 'name="stream_body"'), ['stream_submit_action' => 'publish', 'stream_body' => $text], $with), ['headers' => ['Accept: application/json']]);
        return (array)json_decode($answer['body'], true);
    };
    $posted = static fn(string $text): int => count(array_keys(array_map('trim', $pdo->query('SELECT content_body FROM `' . $prefix . 'posts`')->fetchAll(PDO::FETCH_COLUMN)), $text, true));
    // Refused by an address no post may have.
    $bad = ['stream_slug' => str_repeat('x', 200)];

    $one = $home();
    $two = $home();
    $send($one, 'Kowalski refused first', $bad);
    $send($two, 'Kowalski refused second', $bad);
    $shown = [];
    for ($turn = 0; $turn < 3; $turn++) {
        $page = $home();
        $shown[] = $held($page);
        if ($held($page) !== '') {
            $send($page, $held($page), ['stream_slug' => '']);
        }
    }
    bts_check_same($shown, ['Kowalski refused first', 'Kowalski refused second', ''], 'Two refused texts are both kept, and each comes once the one before is posted');

    // While a text is kept, each composer of the address has its key.
    $send($home(), 'Kowalski refused once', $bad);
    $one = $home();
    $two = $home();
    $send($one, 'Kowalski told in one tab', ['stream_slug' => '']);
    $answer = $send($two, 'Kowalski told in another tab', ['stream_slug' => '']);
    bts_check(($answer['ok'] ?? null) === false && str_contains((string)($answer['message'] ?? ''), 'Another text was already saved from this form, and this one was not.') && $posted('Kowalski told in another tab') === 0,
        'Another text under a key that has saved is not called saved (' . bts_show($answer['message'] ?? '') . ')');
    bts_check_same($held($home()), 'Kowalski told in another tab', 'It stays in the composer');
    $send($two, 'Kowalski told in another tab', ['stream_slug' => '']);
    bts_check_same($posted('Kowalski told in another tab'), 1, 'Sent again, it is saved, once');
    $page = $home();
    $send($page, 'Kowalski pressed twice');
    $again = $send($page, 'Kowalski pressed twice', ['link_preview_title' => 'Filled in by the page']);
    bts_check(($again['ok'] ?? null) === true && $posted('Kowalski pressed twice') === 1, 'One form sent twice is still one post');
    $pdo->exec('DELETE FROM `' . $prefix . "posts` WHERE content_body LIKE '%Kowalski %'");

    // The form of a day ago, sent again: what it saved isn't saved again.
    $age = static fn(int $seconds) => share_session_edit($site, $owner, static fn(string $data): string => (string)preg_replace_callback('/s:7:"created";i:(\d+)/', static fn(array $time): string => 's:7:"created";i:' . ((int)$time[1] - $seconds), $data));
    $page = $home();
    $send($page, 'Kowalski sent yesterday');
    $unsent = $home();
    $age(90000);
    $home();
    $again = $send($page, 'Kowalski sent yesterday');
    bts_check(($again['ok'] ?? null) === true && ($again['message'] ?? '') === 'This submission was already saved.' && $held($home()) === '' && $posted('Kowalski sent yesterday') === 1,
        'A form that has saved is known a day later, and saves nothing again (' . bts_show($again['message'] ?? '') . ')');
    $answer = $send($unsent, 'Kowalski from an old form');
    bts_check(($answer['ok'] ?? null) === false && str_contains((string)($answer['message'] ?? ''), 'This composer has expired.') && $held($home()) === 'Kowalski from an old form', 'One of a day ago that nothing was saved from has expired, and its text is kept');
    $age(90000);
    $answer = $send($home(), 'Kowalski from an old form');
    bts_check(($answer['ok'] ?? null) === true && $posted('Kowalski from an old form') === 1, 'A text that was kept for a day can still be posted');
    $saved = 0;
    share_session_edit($site, $owner, static function (string $data) use (&$saved): string {
        return (string)preg_replace_callback('/(bms_composer_requests\|a:)(\d+)(:\{)/', static function (array $match) use (&$saved): string {
            $more = '';
            for ($number = 0; $number < 120; $number++) {
                $more .= 's:32:"' . md5('kowalski' . $number) . '";a:4:{s:5:"state";s:8:"complete";s:7:"user_id";i:1;s:7:"created";i:' . time() . ';s:9:"return_to";s:1:"/";}';
            }
            $saved = (int)$match[2] + 120;
            return $match[1] . $saved . $match[3] . $more;
        }, $data);
    });
    $home();
    $left = 0;
    share_session_edit($site, $owner, static function (string $data) use (&$left): string {
        $left = substr_count($data, 's:8:"complete"');
        return $data;
    });
    bts_check($saved > 120 && $left === 100, 'The newest 100 that saved are known, and no more (' . $left . ')');

    // The save guard is stored, and then the session can't be started again:
    // PHP leaves it empty, as when it can't read it.
    $file = bts_site($site)['root'] . '/_bonumark_stream/app/functions-requests.php';
    $code = (string)file_get_contents($file);
    $broken = static fn(string $which): string => str_replace("\n    session_start();\n", "\n    if (!in_array(\$GLOBALS['bts_starts'] = (\$GLOBALS['bts_starts'] ?? 0) + 1, " . $which . ", true)) { session_start(); } else { \$_SESSION = []; }\n", $code);
    bts_check($broken('[2]') !== $code, 'The fixture stands in for a session store that fails');
    $page = $home();
    try {
        file_put_contents($file, $broken('range(2, 99)'));
        $answer = $send($page, 'Kowalski without a session');
        $plain = bts_request($site, '/admin/quick-post.php', $owner, ['stream_submit_action' => 'publish', 'stream_body' => 'Kowalski without a session or a script'] + bts_form_fields($home(), 'name="stream_body"'));
        file_put_contents($file, $broken('[2]'));
        $other = $send($home(), 'Kowalski with a session after all');
    } finally {
        file_put_contents($file, $code);
    }
    bts_check(($answer['ok'] ?? null) === false && str_contains((string)($answer['message'] ?? ''), 'Your post has not been submitted.') && $posted('Kowalski without a session') === 0, 'A post whose session can\'t be read again is not stored without its author, and the answer says so (' . bts_show($answer['message'] ?? '') . ')');
    bts_check($plain['status'] === 503 && str_ends_with($plain['body'], "Your text, to copy:\n\nKowalski without a session or a script") && $posted('Kowalski without a session or a script') === 0, 'Nor is one sent without JavaScript, whose text the answer gives back (HTTP ' . $plain['status'] . ')');
    bts_check(($other['ok'] ?? null) === true && (int)(bts_row($site, 'posts', 'content_body LIKE ?', ['%with a session after all%'])['author_id'] ?? 0) > 0, 'Where the session is read the second time, the post is stored with its author');
    $pdo->exec('DELETE FROM `' . $prefix . "posts` WHERE content_body LIKE '%Kowalski %'");
    $owner = share_owner($site);

    // A save that was never confirmed, and a text refused before or after it.
    /** Refuse two texts from two composers, the save of $unconfirmed one (0 or 1, or none) left unconfirmed, then share. */
    $pair = static function (string $name, ?int $unconfirmed) use ($site, &$owner, $pdo, $prefix, $home, $send, $bad, $context): void {
        $owner = share_owner($site);
        $composers = [$home(), $home()];
        foreach ($composers as $number => $composer) {
            $send($composer, 'Kowalski ' . $name . ' ' . ($number + 1), $bad);
            if ($unconfirmed === $number) {
                $key = (string)(bts_form_fields($composer, 'name="stream_body"')['composer_request_key'] ?? '');
                share_kept($site, static fn(array $kept): array => ['texts' => array_map(static fn(array $text): array => ['unconfirmed' => $text['composer_request_key'] === $key] + $text, $kept['texts'])] + $kept);
            }
        }
        $pdo->exec('DELETE FROM `' . $prefix . "throttle_hits` WHERE bucket = 'share_target'");
        $context['share']($owner, ['title' => '', 'text' => 'Kowalski shared, ' . $name, 'url' => '']);
    };
    /** Post the composer as Home shows it, and give what the next one holds. */
    $next = static function () use ($home, $held, $send): string {
        $page = $home();
        $send($page, $held($page), ['stream_slug' => '']);
        return $held($home());
    };

    $pair('two refused', null);
    bts_check(str_contains($home(), 'Post it or discard it, and the next one comes up. What you just shared comes after them.'), 'With two texts kept, the composer does not say the share is next');
    bts_check_same([$next(), $next()], ['Kowalski two refused 2', 'Kowalski shared, two refused'], 'Each is posted, then the share arrives');

    $pair('unconfirmed first', 0);
    bts_check_same($held($home()), 'Kowalski unconfirmed first 2', 'A text refused after an unconfirmed one is shown');
    $unsure = $next();
    $page = $home();
    bts_check($unsure === 'Kowalski unconfirmed first 1' && str_contains($page, 'This text may not have been posted.') && str_contains($page, 'What you just shared comes next.'), 'Posted, it leaves the composer to the unconfirmed one, which stays, to be checked (' . bts_show($unsure) . ')');
    bts_request($site, '/admin/quick-post.php', $owner, bts_form_fields($page, 'name="composer_discard"'));
    bts_check_same($held($home()), 'Kowalski shared, unconfirmed first', 'and, once that is discarded, to the share');

    $pair('unconfirmed second', 1);
    $page = $home();
    bts_check($held($page) === 'Kowalski unconfirmed second 1' && str_contains($page, 'This text was not posted yet. Post it or discard it. What you just shared is still waiting.'), 'A text refused before an unconfirmed one is shown, and nothing is promised');
    bts_check_same([$next(), $held($home())], ['Kowalski unconfirmed second 2', 'Kowalski unconfirmed second 2'], 'Then the unconfirmed one stays, to be checked');
    $pdo->exec('DELETE FROM `' . $prefix . "posts` WHERE content_body LIKE '%Kowalski %'");
});

/** What a browser of the owner's does with the composer, for the sections below. */
$browser = static function (array $cookies, string $path = '/') use ($site, $context): object {
    return new class($site, $cookies, $path, $context['composer']) {
        /** @param Closure $composer */
        public function __construct(public string $site, public array $cookies, public string $path, private Closure $composer, public array $form = [])
        {
        }
        /** Open the page: what its composer holds, and what stands beside it. The form stays open until the next time. */
        public function open(): array
        {
            $answer = bts_request($this->site, $this->path, $this->cookies);
            $this->form = bts_form_fields($answer['body'], 'name="stream_body"');
            preg_match('#<span class="stream-compose-kept-message">(.*?)</span>#s', $answer['body'], $kept);
            return ($this->composer)($answer['body']) + ['kept' => html_entity_decode($kept[1] ?? '', ENT_QUOTES), 'says' => html_entity_decode(strip_tags($answer['body']), ENT_QUOTES), 'status' => $answer['status']];
        }
        /** Send the form that is open, with other words when given: what the composer's script is answered. */
        public function send(?string $words = null, array $with = []): array
        {
            $sent = array_merge($this->form, ['stream_submit_action' => 'publish'], $words === null ? [] : ['stream_body' => $words], $with);
            $answer = bts_request($this->site, '/admin/quick-post.php', $this->cookies, $sent, ['headers' => ['Accept: application/json']]);
            return (array)json_decode($answer['body'], true) + ['status' => $answer['status']];
        }
        /** The key and the words the answer names are the page's from here on, as its script has it. */
        public function takeKey(array $answer): void
        {
            $this->form['composer_request_key'] = $answer['request_key'] ?? $this->form['composer_request_key'];
            $this->form['composer_from'] = $answer['from'] ?? $this->form['composer_from'];
        }
        /** The token and the key that the composer gives this form once the browser is signed in again, as its script takes them (renewComposer()). */
        public function renew(): void
        {
            $fields = bts_form_fields(bts_request($this->site, '/admin/stream-composer.php?renew=1&key=' . $this->form['composer_request_key'] . '&return_to=' . rawurlencode($this->path), $this->cookies)['body'], 'name="stream_body"');
            $this->form = array_intersect_key($fields, ['csrf_token' => 1, 'composer_request_key' => 1]) + $this->form;
        }
        public function discard(): array
        {
            return bts_request($this->site, '/admin/quick-post.php', $this->cookies, ['composer_discard' => $this->form['composer_request_key'], 'return_to' => $this->path] + array_intersect_key($this->form, ['csrf_token' => 1, 'composer_page' => 1, 'composer_from' => 1]));
        }
    };
};
/** How many posts have the text $words. */
$context['posted'] = static fn(string $words): int => count(array_keys(array_map('trim', $pdo->query('SELECT content_body FROM `' . $prefix . 'posts`')->fetchAll(PDO::FETCH_COLUMN)), $words, true));
// Refused by an address no post may have.
$refusal = ['stream_slug' => str_repeat('x', 200)];

bts_section('What was not posted follows the account', static function () use ($context, $browser, $refusal): void {
    ['site' => $site, 'pdo' => $pdo, 'prefix' => $prefix, 'share' => $share] = $context;
    $pdo->exec('DELETE FROM `' . $prefix . "throttle_hits` WHERE bucket = 'share_target'");
    $desk = $browser(share_owner($site));
    $phone = $browser(bts_login($site, 'owner', BTS_OWNER_PASSWORD, ['remember' => true]));
    bts_run($site, "bms_set_setting('autosave_enabled', '0');\nbts_out(true);");
    $desk->open();
    $desk->send('Kowalski from the desk', $refusal + ['stream_title' => 'A title of it']);
    $here = $phone->open();
    bts_check($here['body'] === 'Kowalski from the desk' && $here['kept'] === 'This text was not posted yet. Post it or discard it.' && $phone->form['stream_title'] === 'A title of it',
        'A text that was refused is in the composer of another browser too, with its title, also with Autosave off (' . bts_show([$here['body'], $here['kept']]) . ')');
    // Two are shared behind it, one each from the phone and the desk.
    $share($phone->cookies, ['title' => '', 'text' => 'Kowalski shared from the phone', 'url' => '']);
    $said = $phone->open()['kept'];
    $share($desk->cookies, ['title' => '', 'text' => 'Kowalski shared from the desk', 'url' => '']);
    bts_check_same([$said, $desk->open()['kept']], array_fill(0, 2, 'This text was not posted yet. Post it or discard it, and what you just shared comes next.'), 'What is shared from either waits behind it, and each says so:');

    // The desk signs out, and in again.
    bts_request($site, '/admin/logout.php', $desk->cookies, ['csrf_token' => $desk->form['csrf_token']]);
    $again = $browser(bts_login($site));
    $back = $again->open();
    bts_check($back['body'] === 'Kowalski from the desk', 'It is there after signing out and in again (' . bts_show($back['body']) . ')');
    // The phone's sign-in ends by itself, and its remembered device signs it in again.
    $session = $phone->cookies;
    share_session_edit($site, $phone->cookies, static fn(string $data): string => (string)preg_replace('/bms_active_at\|i:\d+/', 'bms_active_at|i:' . (time() - 90000), $data));
    $back = $phone->open();
    bts_check($back['body'] === 'Kowalski from the desk' && array_diff_assoc($session, $phone->cookies) !== [], 'and after the idle time, once a remembered device has signed the browser in again (' . bts_show($back['body']) . ')');
    // Hours later, what waits behind it is still there, in the order it came.
    share_age($site, 90000);
    $phone->send(null, ['stream_slug' => '']);
    $first = $again->open();
    $again->discard();
    $second = $phone->open();
    $phone->discard();
    bts_check($first['body'] === 'Kowalski shared from the phone' && $first['ready'] && $second['body'] === 'Kowalski shared from the desk' && $context['posted']('Kowalski from the desk') === 1,
        'Posted hours later from the phone, it is one post, and what was shared behind it comes, in its order (' . bts_show([$first['body'], $second['body']]) . ')');
    bts_check_same([$again->open()['body'], $phone->open()['body'], share_kept($site)['texts'], share_kept($site)['shares']], ['', '', [], []], 'Nothing is left then, in either browser:');
    bts_run($site, "bms_set_setting('autosave_enabled', '1');\nbts_out(true);");

    // Another account of the site that can post has a composer of its own.
    $pdo->exec("UPDATE `{$prefix}users` SET role = 'admin' WHERE username = 'reader'");
    $other = $browser(bts_login($site, 'reader'));
    $again->send('Kowalski of the owner', $refusal);
    $share($again->cookies, ['title' => '', 'text' => 'Kowalski shared by the owner', 'url' => '']);
    $alone = $other->open();
    $other->send('Kowalski of the other', $refusal);
    bts_check_same([$alone['body'], $other->open()['body'], $again->open()['body']], ['', 'Kowalski of the other', 'Kowalski of the owner'], 'What one account keeps is never in another\'s composer:');
    $discarded = $other->form;
    $other->form['composer_request_key'] = $again->form['composer_request_key'];
    $says = $other->discard();
    $sent = $other->send('Kowalski under the owner\'s key');
    $other->form = $discarded;
    bts_check(str_contains($other->open()['says'], 'There was nothing left to discard') && $again->open()['body'] === 'Kowalski of the owner' && ($sent['ok'] ?? null) === false && str_contains((string)($sent['message'] ?? ''), 'This composer has expired.'), 'Its key opens nothing there (HTTP ' . $says['status'] . ', ' . bts_show($sent['message'] ?? '') . ')');
    // The account goes, and what its composer kept with it.
    $id = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username = 'reader'")->fetchColumn();
    $owner = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username = 'owner'")->fetchColumn();
    $rows = static fn(): array => array_map('intval', $pdo->query("SELECT IFNULL(user_id, 0) FROM `{$prefix}autosaves` WHERE draft_key = 'composer' ORDER BY user_id")->fetchAll(PDO::FETCH_COLUMN));
    $before = $rows();
    bts_run($site, 'require_once __DIR__ . "/_bonumark_stream/app/auth.php"; $_SESSION["bms_logged_in"] = true; $_SESSION["bms_user_id"] = $arguments[1]; $_SESSION["bms_install"] = bms_session_install_fingerprint(); $pdo->exec("UPDATE `{$prefix}users` SET role = \'commenter\' WHERE id = " . (int)$arguments[0]); bts_out(bms_admin_delete_user($arguments[0], $arguments[1], "reader"));', [$id, $owner]);
    bts_check_same([$before, $rows()], [[$owner, $id], [$owner]], 'A deleted account leaves nothing of its composer, and the owner\'s stays:');
    $pdo->exec('DELETE FROM `' . $prefix . "posts` WHERE content_body LIKE '%Kowalski %'");
});

bts_section('A kept text is saved once, whichever browser sends it', static function () use ($context, $browser, $refusal): void {
    ['site' => $site, 'pdo' => $pdo, 'prefix' => $prefix, 'posted' => $posted] = $context;
    $elsewhere = 'This text was saved already, from another tab or browser. What you sent now was not. It is still here. Send it again to save it too.';
    $thrown = 'This text was discarded in another tab or browser, so it was not posted. It is still here. Send it again to post it.';
    $desk = $browser(share_owner($site));
    $phone = $browser(bts_login($site));
    /** Refuse $words at the desk, and open them in both. */
    $keep = static function (string $words) use ($desk, $phone, $refusal): void {
        $desk->open();
        $desk->send($words, $refusal);
        $desk->open();
        $phone->open();
        $desk->form['stream_slug'] = $phone->form['stream_slug'] = '';
    };

    $keep('Kowalski in both');
    $first = $desk->send();
    $second = $phone->send();
    bts_check(($first['ok'] ?? null) === true && ($second['ok'] ?? null) === true && ($second['redirect'] ?? '') === '/' && $posted('Kowalski in both') === 1 && str_contains($phone->open()['says'], 'This text was saved already, from another tab or browser.'),
        'Posted from both, it is one post, and the second is told (' . bts_show([$second, $posted('Kowalski in both')]) . ')');

    // Both at the same moment, ten times.
    $times = [];
    for ($turn = 1; $turn <= 10; $turn++) {
        $keep('Kowalski at once ' . $turn);
        $fields = static fn(object $of): array => ['stream_submit_action' => 'publish'] + $of->form;
        $sockets = [bts_send($site, '/admin/quick-post.php', $desk->cookies, $fields($desk)), bts_send($site, '/admin/quick-post.php', $phone->cookies, $fields($phone))];
        array_map('bts_answer', $sockets);
        $times[] = [$posted('Kowalski at once ' . $turn), $desk->open()['body'], $phone->open()['body']];
    }
    bts_check_same($times, array_fill(0, 10, [1, '', '']), 'Sent from both at the same moment, it is one post each time, and nothing comes back:');

    // Edited at the desk and posted. The phone has the older words.
    $keep('Kowalski older words');
    $desk->send('Kowalski older words, edited');
    $told = $phone->send();
    bts_check(($told['ok'] ?? null) === false && ($told['message'] ?? '') === $elsewhere && $posted('Kowalski older words') === 0 && $desk->open()['body'] === '' && share_kept($site)['texts'] === [],
        'Posted with other words elsewhere, an older page\'s are not posted, the page is told, and the text doesn\'t come back (' . bts_show($told['message'] ?? '') . ')');
    $phone->takeKey($told);
    $sent = $phone->send();
    bts_check(($sent['ok'] ?? null) === true && $posted('Kowalski older words') === 1 && $posted('Kowalski older words, edited') === 1, 'Sent again from there, they are a post of their own');
    // An older page's script doesn't take the key it is given.
    $keep('Kowalski old script');
    $desk->send('Kowalski old script, edited');
    $phone->send();
    $other = $phone->send('Kowalski old script, changed since');
    $sent = $phone->send('Kowalski old script, changed since');
    bts_check(($other['message'] ?? '') === $elsewhere && ($sent['ok'] ?? null) === true && $posted('Kowalski old script') === 0 && $posted('Kowalski old script, changed since') === 1 && $desk->open()['body'] === '', 'A page opened before an upgrade sends the same words a second time to post them, once (' . bts_show($sent) . ')');

    // Words the older page has changed are nobody else's: they are kept.
    $keep('Kowalski changed there');
    $phone->form['stream_body'] = 'Kowalski changed there, on the phone';
    $desk->send();
    $told = $phone->send();
    $kept = $desk->open();
    bts_check(($told['message'] ?? '') === $elsewhere && $posted('Kowalski changed there') === 1 && $posted('Kowalski changed there, on the phone') === 0 && $kept['body'] === 'Kowalski changed there, on the phone', 'Words changed on the older page are kept, for each browser (' . bts_show($kept['body']) . ')');
    $phone->takeKey($told);
    $phone->send();
    bts_check($posted('Kowalski changed there, on the phone') === 1 && $desk->open()['body'] === '' && $phone->open()['body'] === '', 'and posted once');

    // Discarded at the desk.
    $keep('Kowalski thrown away');
    $desk->discard();
    $told = $phone->send();
    bts_check(($told['ok'] ?? null) === false && ($told['message'] ?? '') === $thrown && $posted('Kowalski thrown away') === 0 && $desk->open()['body'] === '', 'Discarded at the desk, an older page doesn\'t post it, is told, and it doesn\'t come back (' . bts_show($told['message'] ?? '') . ')');
    // Without JavaScript the page is another one by then: the answer has the words.
    $keep('Kowalski without a script');
    $desk->discard();
    $plain = bts_request($site, '/admin/quick-post.php', $phone->cookies, ['stream_submit_action' => 'publish'] + $phone->form);
    bts_check($plain['status'] === 409 && $plain['body'] === $thrown . "\n\nYour text, to copy:\n\nKowalski without a script" && $posted('Kowalski without a script') === 0, 'Without JavaScript the answer has the words, to copy (HTTP ' . $plain['status'] . ')');
    $keep('Kowalski without a script, changed');
    $desk->discard();
    $plain = bts_request($site, '/admin/quick-post.php', $phone->cookies, ['stream_submit_action' => 'publish', 'stream_body' => 'Kowalski changed without a script'] + $phone->form);
    $back = $phone->open();
    bts_check($plain['status'] === 302 && $back['body'] === 'Kowalski changed without a script' && str_contains($back['says'], $thrown), 'and changed ones come back in the composer (' . bts_show($back['body']) . ')');
    $phone->discard();

    // The older page's sign-in has ended meanwhile: its script asks for a new token.
    $keep('Kowalski in an old tab');
    $desk->send();
    $form = $phone->form;
    $phone->cookies = bts_login($site);
    $renewed = bts_form_fields(bts_request($site, '/admin/stream-composer.php?renew=1&key=' . $form['composer_request_key'] . '&return_to=%2F', $phone->cookies)['body'], 'name="stream_body"');
    $phone->form = ['csrf_token' => $renewed['csrf_token'], 'composer_request_key' => $renewed['composer_request_key']] + $form;
    $sent = $phone->send();
    bts_check($renewed['composer_request_key'] === $form['composer_request_key'] && ($sent['ok'] ?? null) === true && $posted('Kowalski in an old tab') === 1, 'A page signed in again keeps the text\'s key, so what was posted meanwhile is not posted again (' . bts_show($sent) . ')');
    $unknown = bts_form_fields(bts_request($site, '/admin/stream-composer.php?renew=1&key=' . str_repeat('b', 32) . '&return_to=%2F', $phone->cookies)['body'], 'name="stream_body"');
    bts_check($unknown['composer_request_key'] !== str_repeat('b', 32) && strlen($unknown['composer_request_key']) === 32, 'A form of no kept text gets a new key');

    // A save that was never confirmed: PHP stops in the middle of it.
    $keep('Kowalski cut off');
    $file = bts_site($site)['root'] . '/admin/quick-post.php';
    $code = (string)file_get_contents($file);
    file_put_contents($file, str_replace('$requestStarted = true;', '$requestStarted = true; exit;', $code));
    try {
        $desk->send();
    } finally {
        file_put_contents($file, $code);
    }
    $said = [$desk->open()['kept'], $phone->open()['kept']];
    $unsure = 'This text may not have been posted. Check your Stream and Drafts first. If it isn\'t there, copy it before you discard it.';
    bts_check_same($said, [$unsure, $unsure], 'One whose save was never confirmed says so in each browser:');
    $refused = $phone->send();
    bts_check(str_contains((string)($refused['message'] ?? ''), 'The previous save could not be confirmed.') && $posted('Kowalski cut off') === 0, 'and can\'t be sent from the other one either (' . bts_show($refused['message'] ?? '') . ')');
    $phone->discard();
    $old = clone $desk;
    $older = $old->send();
    bts_check(str_contains((string)($older['message'] ?? ''), 'The previous save could not be confirmed.') && $posted('Kowalski cut off') === 0 && $desk->open()['body'] === '' && $phone->open()['body'] === '', 'Discarded in one, it is gone from both, and an older page is told before it sends it');
    $old->takeKey($older);
    bts_check_same([$old->send()['ok'] ?? null, $posted('Kowalski cut off')], [true, 1], 'Sent again from there, it is posted:');
    $pdo->exec('DELETE FROM `' . $prefix . "posts` WHERE content_body LIKE '%Kowalski %'");
});

bts_section('A kept text changed on one page stays when the other goes on', static function () use ($context, $browser, $refusal): void {
    ['site' => $site, 'pdo' => $pdo, 'prefix' => $prefix, 'posted' => $posted] = $context;
    $desk = $browser(share_owner($site));
    $phone = $browser(bts_login($site));
    /** What the composer keeps, by its words. */
    $texts = static fn(): array => array_map(static fn(array $text): string => $text['stream_body'] . (empty($text['unconfirmed']) ? '' : ', unconfirmed'), share_kept($site)['texts']);
    /** Both show $words; the desk changes them, and is refused. */
    $change = static function (string $words) use ($site, $desk, $phone, $refusal): array {
        share_clear($site);
        $desk->open();
        $desk->send($words, $refusal);
        $desk->open();
        $phone->open();
        $desk->form['stream_slug'] = $phone->form['stream_slug'] = '';
        return $desk->send($words . ', at the desk', $refusal);
    };

    $change('Kowalski apart');
    $sent = $phone->send('Kowalski apart, on the phone');
    $again = $phone->send('Kowalski apart, on the phone');
    bts_check(($sent['ok'] ?? null) === true && ($again['ok'] ?? null) === true && $posted('Kowalski apart, on the phone') === 1 && $texts() === ['Kowalski apart, at the desk'] && $phone->open()['body'] === 'Kowalski apart, at the desk',
        'Changed at the desk and posted with other words from the phone, the desk\'s stay, and the phone\'s are one post (' . bts_show($texts()) . ')');
    $answer = $change('Kowalski refused twice');
    $told = $phone->send('Kowalski refused twice, on the phone', $refusal);
    bts_check_same($texts(), ['Kowalski refused twice, at the desk', 'Kowalski refused twice, on the phone'], 'Refused on both pages, both are kept:');
    $desk->takeKey($answer);
    $phone->takeKey($told);
    $desk->takeKey($desk->send('Kowalski refused twice, at the desk again', $refusal));
    $phone->send('Kowalski refused twice, on the phone again');
    $kept = $texts();
    $desk->send('Kowalski refused twice, at the desk at last');
    bts_check_same([$kept, $texts(), $posted('Kowalski refused twice, on the phone again'), $posted('Kowalski refused twice, at the desk at last')], [['Kowalski refused twice, at the desk again'], [], 1, 1], 'Each page goes on with its own, and nothing is left then:');

    $change('Kowalski discarded there');
    $phone->discard();
    bts_check($texts() === ['Kowalski discarded there, at the desk'] && str_contains(($shown = $phone->open())['says'], 'That text was changed in another tab or browser since, so it was not discarded.') && $shown['body'] === 'Kowalski discarded there, at the desk', 'Discard on a page that shows the older words leaves the newer, and shows them (' . bts_show($shown['body']) . ')');
    $phone->discard();
    bts_check($texts() === [] && $phone->open()['body'] === '', 'and then takes those');

    $change('Kowalski the same');
    $phone->send('Kowalski the same, at the desk');
    bts_check($texts() === [] && $posted('Kowalski the same, at the desk') === 1, 'The same words posted from the other page are the same text');
    // Kept once: the desk sends words while the phone's save of the text is under way, and then again.
    share_clear($site);
    $desk->open();
    $desk->send('Kowalski under way', $refusal);
    $desk->open();
    $desk->form['stream_slug'] = '';
    share_kept($site, static fn(array $kept): array => ['texts' => [['unconfirmed' => true, 'was' => hash('sha256', 'Kowalski under way')] + $kept['texts'][0]]] + $kept);
    $key = $desk->form['composer_request_key'];
    $desk->takeKey($desk->send('Kowalski under way, at the desk'));
    bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/auth.php'; require_once __DIR__ . '/_bonumark_stream/app/composer.php';
        $_SESSION['bms_logged_in'] = true; $_SESSION['bms_user_id'] = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username = 'owner'")->fetchColumn(); $_SESSION['bms_install'] = bms_session_install_fingerprint();
        bms_composer_change(static fn(array &$kept) => bms_composer_let_go($kept, $arguments[0], ['saved' => true, 'sent' => 'x', 'to' => '/'], hash('sha256', 'Kowalski under way')));
        bts_out(true);
        PHP, [$key]);
    $left = $texts();
    // The second answer is lost, and the page sends them again.
    $sent = [$desk->send('Kowalski under way, at the desk')['ok'] ?? null, $desk->send('Kowalski under way, at the desk')['ok'] ?? null];
    bts_check_same([$left, $sent, $texts(), $posted('Kowalski under way, at the desk')], [['Kowalski under way, at the desk'], [true, true], [], 1], 'Words sent while the other page\'s save is under way are kept once, and posted once, also when the page sends them again:');

    // Sent once more after the desk's was posted too, it is the same post.
    $change('Kowalski sent late');
    $phone->send('Kowalski sent late, on the phone');
    $desk->form['composer_from'] = hash('sha256', 'Kowalski sent late, at the desk');
    $desk->send('Kowalski sent late, at the desk');
    $late = $phone->send('Kowalski sent late, on the phone');
    bts_check_same([$late['ok'] ?? null, $posted('Kowalski sent late, on the phone'), $posted('Kowalski sent late, at the desk'), $texts()], [true, 1, 1, []], 'Sent a second time when both are posted, neither is posted twice:');

    // The phone tries the same words, is refused too, and the desk goes on with its own.
    $both = static function (string $words) use ($site, $desk, $phone, $refusal): void {
        share_clear($site);
        $desk->open();
        $desk->send($words, $refusal);
        $phone->open();
        $phone->send($words, $refusal);
    };
    $both('Kowalski tried twice');
    $sent = $desk->send('Kowalski tried twice, and changed', ['stream_slug' => '']);
    bts_check(($sent['ok'] ?? null) === true && $texts() === [] && $phone->open()['body'] === '', 'Words that a second page has tried as they are go with those the first one writes on (' . bts_show($texts()) . ')');
    $both('Kowalski to discard');
    $desk->open();
    $desk->send('Kowalski to discard, changed', $refusal);
    $phone->open();
    $phone->send('Kowalski to discard, changed', $refusal);
    $desk->discard();
    bts_check_same($texts(), [], 'and Discard takes them from the page that wrote them:');
    // Written on in one, sent as it was from the other, and written back.
    $both('Kowalski there and back');
    $desk->send('Kowalski there', $refusal);
    $phone->send('Kowalski there and back', $refusal);
    $apart = $texts();
    $desk->send('Kowalski there and back', $refusal);
    bts_check_same([$apart, $texts()], [['Kowalski there', 'Kowalski there and back'], ['Kowalski there and back']], 'Written back to the same words, the two are one text again:');

    // A Post without words is refused at the desk, and then something is shared from the phone. What had been filled in
    // stays in the desk's browser, and goes out with nothing it wasn't meant for.
    $place = (int)bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/places.php'; bts_out((int)bms_place_save(['name' => 'Kowalski Home', 'category' => 'other', 'locality' => 'Lebanon', 'region' => 'Indiana', 'latitude' => '40.1', 'longitude' => '-86.1'])['id']);");
    $filled = ['stream_title' => 'Kowalski, a title', 'stream_robots' => 'noindex,follow', 'stream_scheduled_at' => 'never'];
    $share = static function (object $from, string $words) use ($context, $pdo, $prefix): void {
        $pdo->exec('DELETE FROM `' . $prefix . "throttle_hits` WHERE bucket = 'share_target'");
        $context['share']($from->cookies, ['title' => '', 'text' => $words, 'url' => '']);
    };
    foreach (['nothing in it' => [], 'a title' => $filled] as $what => $with) {
        share_clear($site);
        $desk->open();
        $desk->send('', $with);
        $phone->open();
        $alone = [$texts(), $phone->form['stream_title'], $phone->form['stream_robots']];
        $share($phone, 'Kowalski shared beside ' . $what);
        $shown = $phone->open()['body'];
        $sent = $desk->send('Kowalski written beside ' . $what);
        bts_check($alone === [[], '', ''] && $shown === 'Kowalski shared beside ' . $what && ($sent['ok'] ?? null) === true && $texts() === ['Kowalski shared beside ' . $what],
            'After a Post with ' . $what . ' and no words, the phone has nothing of it, and what it shares stays when that page posts, at the first press (' . bts_show([$alone, $shown, $sent['message'] ?? null, $texts()]) . ')');
    }
    share_clear($site);
    $laptop = $browser(bts_login($site));
    $laptop->open();
    $laptop->send('', $filled + ['stream_submit_action' => 'schedule', 'stream_schedule_enabled' => '1', 'location_place_id' => (string)$place, 'location_place_picked' => '1', 'location_display_mode' => 'exact']);
    $has = static fn(): array => [$laptop->form['stream_title'], $laptop->form['stream_robots'], $laptop->form['location_place_id']];
    $said = $laptop->open();
    $kept = $has();
    $share($laptop, 'Kowalski shared and nothing else');
    $shown = $laptop->open();
    $with = $has();
    $laptop->send();
    $post = json_decode((string)bts_row($site, 'posts', 'content_body LIKE ?', ['%Kowalski shared and nothing else%'])['content_front_matter'], true);
    $after = $laptop->open();
    // It says what that is (Work 95): the title, the place and the time.
    $named = 'What you filled in was not posted yet: the title “Kowalski, a title”, the place Kowalski Home, the time never, and a choice for search indexing. It goes out with what you post here next. Post it or discard it.';
    bts_check_same([$said['kept'], $kept, $shown['body'], $with, [(int)($post['location_place_id'] ?? 0), $post['robots'] ?? '', str_contains((string)($post['title'] ?? ''), 'a title')], $after['kept'], $has()],
        [$named, ['Kowalski, a title', 'noindex,follow', (string)$place], 'Kowalski shared and nothing else', ['', '', ''], [0, '', false], $named, ['Kowalski, a title', 'noindex,follow', (string)$place]],
        'A share takes nothing of what was filled in with it, in the same browser either, and that comes back after it:');
    $laptop->path = '/?compose=1';
    $laptop->open();
    $elsewhere = $has();
    $laptop->path = '/';
    $laptop->open();
    $laptop->send('Kowalski with a title');
    $laptop->open();
    bts_check_same([$elsewhere, $posted('Kowalski with a title'), $has()], [['', '', ''], 1, ['', '', '']], 'It is only where it was refused, and posted with words, it is gone:');

    // A place alone, with a slug no post may have, and a time that has passed: the place is in sight.
    $seen = [];
    foreach ([['stream_slug' => str_repeat('x', 200)], ['stream_scheduled_at' => date('Y') - 1 . '-03-05T09:30', 'stream_submit_action' => 'schedule']] as $with) {
        share_clear($site);
        $laptop->open();
        $laptop->send('', $with + ['location_place_id' => (string)$place, 'location_place_picked' => '1', 'location_display_mode' => 'city']);
        $said = $laptop->open();
        $html = bts_request($site, '/', $laptop->cookies)['body'];
        $seen[] = [$said['kept'], preg_match('#<div id="local-places-front"[^>]* hidden>#', $html) === 1, str_contains($html, 'stream-compose-location-toggle is-active" title="Change location"')];
        $laptop->discard();
    }
    $laptop->open();
    $html = bts_request($site, '/', $laptop->cookies)['body'];
    $seen[] = [preg_match('#<div id="local-places-front"[^>]* hidden>#', $html) === 1, str_contains($html, 'title="Add location"')];
    bts_check_same($seen, [
        ['What you filled in was not posted yet: the place Kowalski Home and a slug. It goes out with what you post here next. Post it or discard it.', false, true],
        ['What you filled in was not posted yet: the place Kowalski Home and the time Mar 5, ' . (date('Y') - 1) . ' 9:30 AM UTC, which has passed. It goes out with what you post here next. Post it or discard it.', false, true],
        [true, true],
    ], 'A place that comes back is named and shown, and a composer without one shows none:');

    // A text is emptied but for a title, and the phone, which shows the text, is refused in the same second.
    share_clear($site);
    $laptop->open();
    $laptop->send('Kowalski emptied', $refusal);
    $laptop->open();
    $phone->open();
    $laptop->send('', ['stream_title' => 'Kowalski, a title']);
    $phone->send('Kowalski emptied', $refusal);
    share_kept($site, static fn(array $kept): array => ['texts' => array_map(static fn(array $text): array => ['at' => 1] + $text, $kept['texts'])] + $kept);
    $share($laptop, 'Kowalski shared then');
    $laptop->open();
    bts_check_same([$texts(), count(share_kept($site)['shares'])], [['Kowalski emptied'], 1], 'What was filled in beside it never takes the place of a text:');
    // The phone posts the text, and the title is still where it was typed.
    $phone->open();
    $phone->send(null, ['stream_slug' => '']);
    $laptop->open();
    $laptop->discard();
    $laptop->open();
    bts_check_same([$texts(), $posted('Kowalski emptied'), $laptop->form['stream_title']], [[], 1, 'Kowalski, a title'], 'and it stays when that text is posted:');
    $laptop->discard();

    // One of three tabs posts the text with a title.
    share_clear($site);
    $phone->open();
    $phone->send('Kowalski with and without', $refusal);
    $tabs = [$browser($desk->cookies), $browser($desk->cookies)];
    foreach ([$phone, ...$tabs] as $one) {
        $one->open();
        $one->form['stream_slug'] = '';
    }
    $told = [$phone->send(null, ['stream_title' => 'Kowalski, a title'])['ok'] ?? null, ...array_map(static fn(object $tab): bool => str_contains((string)($tab->send()['message'] ?? ''), 'This text was saved already, from another tab or browser.'), $tabs)];
    bts_check_same([$told, $posted('Kowalski with and without')], [[true, true, true], 1], 'Posted with a title from one of three tabs, each of the others is told, and it is one post:');

    // The same words for two times, from two pages.
    share_clear($site);
    $laptop->open();
    $second = $browser($laptop->cookies);
    $second->open();
    $laptop->send('Kowalski at two times', ['stream_scheduled_at' => '2099-01-01T09:00'] + $refusal);
    $second->send('Kowalski at two times', ['stream_scheduled_at' => '2099-01-02T09:00'] + $refusal);
    bts_check_same(array_column(share_kept($site)['texts'], 'stream_scheduled_at'), ['2099-01-01T09:00', '2099-01-02T09:00'], 'The same words for two times are two texts:');
    bts_check_same([$laptop->send('Kowalski at two times')['ok'] ?? null, $second->send('Kowalski at two times')['ok'] ?? null, $posted('Kowalski at two times')], [true, true, 2], 'and are posted one after the other, with no word of another page:');

    // Two pages have the same words, and a third has changed them.
    share_clear($site);
    $desk->open();
    $desk->send('Kowalski of three pages', $refusal);
    $phone->open();
    $third = $browser($phone->cookies);
    $third->open();
    $third->send('Kowalski of three pages, changed', $refusal);
    $sent = [$desk->send('Kowalski of three pages', ['stream_slug' => ''])['ok'] ?? null, $phone->send('Kowalski of three pages', ['stream_slug' => ''])['ok'] ?? null];
    bts_check_same([$sent, $posted('Kowalski of three pages'), $texts()], [[true, true], 1, ['Kowalski of three pages, changed']], 'The same words posted from two pages, beside what a third made of them, are one post:');

    // One of three pages changes the text, the second sends it as it was and then writes on, and the third sends it as it was while the first one is saving.
    share_clear($site);
    $desk->open();
    $desk->send('Kowalski once more', $refusal);
    $phone->open();
    $third->open();
    $desk->open();
    $desk->send('Kowalski once more, at the desk', $refusal);
    $phone->send('Kowalski once more', $refusal);
    $phone->send('Kowalski once more, on the phone', $refusal);
    share_kept($site, static fn(array $kept): array => ['texts' => [['unconfirmed' => true] + $kept['texts'][0], ...array_slice($kept['texts'], 1)]] + $kept);
    $third->send('Kowalski once more', $refusal);
    bts_check_same($texts(), ['Kowalski once more, at the desk, unconfirmed', 'Kowalski once more, on the phone', 'Kowalski once more'], 'Three pages with one text each keep what they sent last:');

    /** Both show $words, which weren't posted. The phone empties its box, with $left in the form, and presses Post. */
    $emptied = static function (string $words, array $left = []) use ($site, $desk, $phone, $refusal): void {
        share_clear($site);
        $desk->open();
        $desk->takeKey($desk->send($words, $refusal));
        $phone->open();
        $phone->form['stream_slug'] = '';
        $phone->takeKey($phone->send('', $left));
    };
    // The desk tries it again, and the phone writes something else.
    $emptied('Kowalski let go');
    $desk->send('Kowalski let go', $refusal);
    $phone->send('Kowalski writes something else', $refusal);
    $kept = $texts();
    $phone->send('Kowalski writes something else');
    bts_check_same([$kept, $texts(), $posted('Kowalski writes something else')], [['Kowalski let go', 'Kowalski writes something else'], ['Kowalski let go'], 1], 'What a page writes after its box was emptied is a text of its own, beside what another page still has:');
    // A changed text is changed back on the phone, and the desk, which changed it, goes on.
    $change('Kowalski at six');
    $phone->open();
    $phone->send('Kowalski at six', $refusal);
    $desk->send('Kowalski at six, at the pier', $refusal);
    bts_check_same($texts(), ['Kowalski at six', 'Kowalski at six, at the pier'], 'Words that are changed back to those a page was opened with aren\'t that page\'s:');
    // The phone's next words are being saved when the desk sends its own, and then that save ends.
    $emptied('Kowalski slow');
    $desk->send('Kowalski slow, at the desk', $refusal);
    bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/auth.php'; require_once __DIR__ . '/_bonumark_stream/app/composer.php';
        $_SESSION['bms_logged_in'] = true; $_SESSION['bms_user_id'] = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username = 'owner'")->fetchColumn(); $_SESSION['bms_install'] = bms_session_install_fingerprint();
        bms_composer_change(static fn(array &$kept) => bms_composer_let_go($kept, $arguments[0], ['saved' => true, 'sent' => 'x', 'to' => '/'], hash('sha256', 'Kowalski slow, on the phone')));
        bts_out(true);
        PHP, [$phone->form['composer_request_key']]);
    bts_check_same($texts(), ['Kowalski slow, at the desk'], 'A save that ends takes only its own words along:');
    // The phone types the same words again beside a title, and posts them; the desk still shows them.
    $emptied('Kowalski twice', ['stream_title' => 'A title of it']);
    $first = $phone->send('Kowalski twice', ['stream_title' => 'A title of it']);
    $told = $desk->send('Kowalski twice');
    $once = $posted('Kowalski twice');
    $desk->takeKey($told);
    $again = $desk->send('Kowalski twice');
    bts_check(($first['ok'] ?? null) === true && ($told['ok'] ?? null) === false && str_contains((string)($told['message'] ?? ''), 'This text was saved already, from another tab or browser.') && $once === 1 && ($again['ok'] ?? null) === true && $posted('Kowalski twice') === 2 && $texts() === [],
        'What a page shows and another posted meanwhile, in a form of its own, isn\'t posted again untold (' . bts_show([$told, $once, $again, $texts()]) . ')');
    $emptied('Kowalski twice too', ['stream_title' => 'A title of it']);
    $desk->send('Kowalski twice too');
    $told = $phone->send('Kowalski twice too');
    bts_check(($told['ok'] ?? null) === false && $posted('Kowalski twice too') === 1, 'nor what a page types again after another posted it (' . bts_show($told) . ')');
    // The desk's sign-in ends meanwhile.
    $emptied('Kowalski signed out meanwhile', ['stream_title' => 'A title of it']);
    $phone->send('Kowalski signed out meanwhile', ['stream_title' => 'A title of it']);
    $back = $browser(bts_login($site));
    $renewed = bts_form_fields(bts_request($site, '/admin/stream-composer.php?renew=1&key=' . $desk->form['composer_request_key'] . '&return_to=%2F', $back->cookies)['body'], 'name="stream_body"');
    $back->form = array_intersect_key($renewed, ['csrf_token' => 1, 'composer_request_key' => 1]) + $desk->form;
    $told = $back->send('Kowalski signed out meanwhile');
    bts_check(($told['ok'] ?? null) === false && $posted('Kowalski signed out meanwhile') === 1, 'also once that page is signed in again (' . bts_show($told) . ')');
    // The desk has changed the text, the phone posts the older words, and the desk changes its own back to them.
    $change('Kowalski back');
    $phone->send('Kowalski back');
    $told = $desk->send('Kowalski back');
    $once = $posted('Kowalski back');
    $desk->takeKey($told);
    $desk->send('Kowalski back');
    bts_check(($told['ok'] ?? null) === false && $once === 1 && $posted('Kowalski back') === 2 && $texts() === [], 'nor what it is changed back to (' . bts_show([$told, $once, $texts()]) . ')');
    // A save that was never confirmed, and its page is emptied but for a title.
    share_clear($site);
    $desk->open();
    $desk->takeKey($desk->send('Kowalski cut off', $refusal));
    share_kept($site, static fn(array $kept): array => ['texts' => [['unconfirmed' => true] + $kept['texts'][0]]] + $kept);
    $desk->send('', ['stream_title' => 'A title of its own']);
    $kept = $texts();
    $desk->open();
    $desk->discard();
    $desk->open();
    bts_check_same([$kept, $texts(), $desk->form['stream_title']], [['Kowalski cut off, unconfirmed'], [], 'A title of its own'], 'A form without words takes no text\'s place, also not of one that may be posted:');
    $desk->discard();
    // The phone tries that text, the desk empties its box and writes something new.
    share_clear($site);
    $desk->open();
    $desk->takeKey($desk->send('Kowalski cut off too', $refusal));
    $phone->open();
    share_kept($site, static fn(array $kept): array => ['texts' => [['unconfirmed' => true] + $kept['texts'][0]]] + $kept);
    $desk->send('');
    $phone->send('Kowalski cut off too', $refusal);
    $desk->send('Kowalski new after it', $refusal);
    bts_check_same($texts(), ['Kowalski cut off too, unconfirmed', 'Kowalski new after it'], 'and what is written next is beside it, not in its place:');

    // Two tabs with the same copy of this browser's have one key, and were opened with no kept text.
    share_clear($site);
    $desk->open();
    $tab = $browser($desk->cookies);
    $tab->form = ['composer_page' => str_repeat('a', 32)] + $desk->form;
    $desk->send('Kowalski in this tab', $refusal);
    $tab->send('Kowalski in the other tab');
    bts_check($texts() === ['Kowalski in this tab'] && $posted('Kowalski in the other tab') === 1, 'Two tabs that show the same copy of this browser\'s, changed in both, are two texts too (' . bts_show($texts()) . ')');

    // Refused on the phone while the database can't be written: its session holds it until it can.
    $change('Kowalski held');
    $held = ['user_id' => (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username = 'owner'")->fetchColumn(), 'composer_request_key' => $phone->form['composer_request_key'], 'at' => time() - 60, 'page' => $phone->form['composer_page'], 'from' => $phone->form['composer_from'], 'stream_body' => 'Kowalski held, on the phone'];
    share_session_edit($site, $phone->cookies, static fn(string $data): string => $data . 'bms_composer_recovery|' . serialize([$held]));
    $phone->open();
    bts_check_same($texts(), ['Kowalski held, at the desk', 'Kowalski held, on the phone'], 'What a session held of it meanwhile is kept beside it, though it is older:');
    $own = share_kept($site)['texts'][0];
    share_session_edit($site, $desk->cookies, static fn(string $data): string => $data . 'bms_composer_recovery|' . serialize([['user_id' => $held['user_id'], 'stream_body' => 'Kowalski held, at the desk, later'] + $own]));
    $desk->open();
    bts_check_same($texts(), ['Kowalski held, at the desk, later', 'Kowalski held, on the phone'], 'and what one page sent later, in the same second, takes the place of its own:');

    // The answer to a refusal never arrives, and the page goes on.
    share_clear($site);
    $desk->open();
    $desk->send('Kowalski without an answer', $refusal);
    $sent = $desk->send('Kowalski without an answer, changed', ['stream_slug' => '']);
    bts_check(($sent['ok'] ?? null) === true && $texts() === [] && $posted('Kowalski without an answer') === 0 && $posted('Kowalski without an answer, changed') === 1, 'A page whose answer was lost posts its later words in place of the first (' . bts_show($texts()) . ')');

    // One whose save was never confirmed is told apart too, and stays.
    $change('Kowalski not confirmed');
    share_kept($site, static fn(array $kept): array => ['texts' => [['unconfirmed' => true] + $kept['texts'][0]]] + $kept);
    $told = $phone->send('Kowalski not confirmed, on the phone');
    $phone->takeKey($told);
    bts_check(str_contains((string)($told['message'] ?? ''), 'The previous save could not be confirmed.') && $texts() === ['Kowalski not confirmed, at the desk, unconfirmed', 'Kowalski not confirmed, on the phone'] && ($phone->send('Kowalski not confirmed, on the phone')['ok'] ?? null) === true
        && $posted('Kowalski not confirmed, on the phone') === 1 && $texts() === ['Kowalski not confirmed, at the desk, unconfirmed'], 'Where the other page\'s save was never confirmed, the phone is told, and both are kept (' . bts_show($texts()) . ')');

    // One whose save is under way, or was never confirmed, stays when another text is refused in another browser.
    share_clear($site);
    $phone->open();
    $desk->open();
    $desk->send('Kowalski under way elsewhere', $refusal);
    share_kept($site, static fn(array $kept): array => ['texts' => [['unconfirmed' => true] + $kept['texts'][0]]] + $kept);
    $phone->send('Kowalski refused meanwhile', $refusal);
    bts_check_same($texts(), ['Kowalski under way elsewhere, unconfirmed', 'Kowalski refused meanwhile'], 'A text whose save is under way stays when another is refused in another browser:');
    // Other words of the same text, sent while it was being saved: that save is refused in the end.
    share_clear($site);
    $desk->open();
    $desk->send('Kowalski sent by both', $refusal);
    $desk->open();
    $phone->open();
    $file = bts_site($site)['root'] . '/admin/quick-post.php';
    $code = (string)file_get_contents($file);
    $wait = bts_site($site)['root'] . '/wait';
    file_put_contents($file, str_replace('$requestStarted = true;', '$requestStarted = true; if (bms_request_text($_POST, "stream_body") === "Kowalski sent by both, at the desk") { touch(' . var_export($wait, true) . '); for ($i = 0; $i < 200 && is_file(' . var_export($wait, true) . '); $i++) { usleep(50000); clearstatcache(); } }', $code));
    try {
        $socket = bts_send($site, '/admin/quick-post.php', $desk->cookies, ['stream_submit_action' => 'publish', 'stream_body' => 'Kowalski sent by both, at the desk'] + $refusal + $desk->form);
        for ($i = 0; $i < 200 && !is_file($wait); $i++) {
            usleep(50000);
            clearstatcache();
        }
        $told = $phone->send('Kowalski sent by both, on the phone', ['stream_slug' => '']);
        $during = $texts();
        unlink($wait);
        bts_answer($socket);
    } finally {
        file_put_contents($file, $code);
    }
    $phone->takeKey($told);
    bts_check_same([str_contains((string)($told['message'] ?? ''), 'The previous save could not be confirmed.'), $during, $texts(), $phone->send('Kowalski sent by both, on the phone', ['stream_slug' => ''])['ok'] ?? null, $texts()],
        [true, ['Kowalski sent by both, at the desk, unconfirmed', 'Kowalski sent by both, on the phone'], ['Kowalski sent by both, at the desk', 'Kowalski sent by both, on the phone'], true, ['Kowalski sent by both, at the desk']], 'Other words sent while a save is under way are kept beside those that are being saved, and can be sent next:');

    /** $who sends $words, and PHP stops in the middle of that save. */
    $cut = static function (object $who, string $words) use ($site): void {
        $file = bts_site($site)['root'] . '/admin/quick-post.php';
        $code = (string)file_get_contents($file);
        file_put_contents($file, str_replace('$requestStarted = true;', '$requestStarted = true; exit;', $code));
        try {
            $who->send($words, ['stream_slug' => '']);
        } finally {
            file_put_contents($file, $code);
        }
    };
    $unsure = static fn(array $answer): bool => ($answer['ok'] ?? null) === false && str_contains((string)($answer['message'] ?? ''), 'The previous save could not be confirmed.');
    // What was being saved is what has to be looked for, not what stood there before.
    share_clear($site);
    $desk->open();
    $desk->takeKey($desk->send('Kowalski at first', $refusal));
    $cut($desk, 'Kowalski as it was sent');
    bts_check_same($texts(), ['Kowalski as it was sent, unconfirmed'], 'A save that never ends leaves the words it was to save:');
    $said = $desk->send('Kowalski as it was sent', ['stream_slug' => '']);
    $next = $desk->send('Kowalski and what comes after', ['stream_slug' => '']);
    $desk->takeKey($next);
    bts_check_same([$unsure($said), $unsure($next), $desk->send('Kowalski and what comes after', ['stream_slug' => ''])['ok'] ?? null, $texts()], [true, true, true, ['Kowalski as it was sent, unconfirmed']], 'Its page can\'t send those again, and others with the second press, while the first stay to be checked:');
    // The same from a page that is opened with them now.
    $phone->open();
    $phone->form['stream_slug'] = '';
    $next = $phone->send('Kowalski written on from it');
    $phone->takeKey($next);
    bts_check_same([$unsure($next), $phone->send('Kowalski written on from it')['ok'] ?? null, $texts()], [true, true, ['Kowalski as it was sent, unconfirmed']], 'so can a page that is opened with them:');
    // A page that had made another text of it, and goes back to the words of that save.
    $change('Kowalski and the older words');
    $cut($phone, 'Kowalski and the older words');
    $said = $desk->send('Kowalski and the older words');
    $desk->takeKey($said);
    bts_check_same([$unsure($said), $desk->send('Kowalski and something else then')['ok'] ?? null, $texts()], [true, true, ['Kowalski and the older words, unconfirmed']], 'and one that came to say the same goes on with others at once:');
    // The same words, of another text.
    share_clear($site);
    $phone->open();
    $desk->open();
    $desk->takeKey($desk->send('Kowalski says good morning', $refusal));
    $cut($desk, 'Kowalski says good morning');
    $phone->takeKey($phone->send('Kowalski and a link', $refusal));
    $third->open();
    $third->form['stream_slug'] = '';
    $phone->send('Kowalski and a link, changed', $refusal);
    bts_check_same([$third->send('Kowalski says good morning')['ok'] ?? null, $texts()], [true, ['Kowalski says good morning, unconfirmed', 'Kowalski and a link, changed']], 'The same words, made of another text, are no concern of it:');
    // Three tabs of one browser: one posts the text, the second is told, tries again, and is refused for its address.
    share_clear($site);
    $desk->open();
    $desk->takeKey($desk->send('Kowalski in the third tab', $refusal));
    $tabs = [$browser($desk->cookies), $browser($desk->cookies)];
    foreach ($tabs as $one) {
        $one->open();
        $one->form['stream_slug'] = '';
    }
    $desk->send('Kowalski in the third tab', ['stream_slug' => '']);
    $tabs[0]->takeKey($tabs[0]->send(null, ['stream_title' => 'Another title']));
    $tabs[0]->send(null, $refusal);
    $told = $tabs[1]->send();
    bts_check(($told['ok'] ?? null) === false && $posted('Kowalski in the third tab') === 1, 'Each tab of a browser is told by itself, whatever another was told (' . bts_show($told) . ')');
    // The desk changed a text, and its sign-in ends; the phone has changed it back.
    $desk->takeKey($change('Kowalski before the sign-in ended'));
    $phone->open();
    $phone->send('Kowalski before the sign-in ended', $refusal);
    $back = $browser(bts_login($site));
    $renewed = bts_form_fields(bts_request($site, '/admin/stream-composer.php?renew=1&key=' . $desk->form['composer_request_key'] . '&return_to=%2F', $back->cookies)['body'], 'name="stream_body"');
    $back->form = array_intersect_key($renewed, ['csrf_token' => 1, 'composer_request_key' => 1]) + $desk->form;
    $back->send('Kowalski after the sign-in ended', $refusal);
    bts_check_same($texts(), ['Kowalski before the sign-in ended', 'Kowalski after the sign-in ended'], 'What a page has outlasts its sign-in:');
    // The box of a page with a kept text is emptied, and a place posted without words.
    share_clear($site);
    $desk->open();
    $desk->send('Kowalski gives way to a place', $refusal);
    $desk->open();
    $sent = $desk->send('', ['stream_slug' => '', 'location_place_id' => (string)$place]);
    $shown = $desk->open();
    bts_check_same([$sent['ok'] ?? null, $texts(), $shown['kept']], [true, [], ''], 'A post without words takes the text along that its page had:');
    $phone->open();
    $phone->takeKey($phone->send('Kowalski gives way too', $refusal));
    $phone->takeKey($phone->send('', ['stream_slug' => '']));
    $sent = $phone->send('', ['stream_slug' => '', 'location_place_id' => (string)$place]);
    $shown = $phone->open();
    bts_check_same([$sent['ok'] ?? null, $texts(), $shown['kept'], $phone->send('Kowalski after the place', ['stream_slug' => ''])['ok'] ?? null], [true, [], '', true], 'also once the box was emptied before:');
    // And a photo.
    ob_start();
    imagepng(imagecreatetruecolor(40, 30));
    $photo = ['stream_media' => ['kowalski.png', 'image/png', (string)ob_get_clean()]];
    foreach (['at once' => false, 'after an emptied box' => true] as $how => $before) {
        share_clear($site);
        $desk->open();
        $desk->takeKey($desk->send('Kowalski gives way to a photo', $refusal));
        if ($before) {
            $desk->takeKey($desk->send('', ['stream_slug' => '']));
        }
        $sent = bts_answer(bts_send($site, '/admin/quick-post.php', $desk->cookies, ['stream_body' => '', 'stream_slug' => '', 'stream_submit_action' => 'publish'] + $desk->form, $photo));
        $shown = $desk->open();
        bts_check_same([$sent['status'], str_contains($shown['says'], 'Media posted to the stream.'), $texts(), $shown['body'], $shown['kept'], $desk->send('Kowalski after the photo', ['stream_slug' => ''])['ok'] ?? null], [302, true, [], '', '', true], 'A photo without words, ' . $how . ', takes it along too:');
        // That save never ends.
        share_clear($site);
        $desk->open();
        $desk->takeKey($desk->send('Kowalski gives way to a photo', $refusal));
        if ($before) {
            $desk->takeKey($desk->send('', ['stream_slug' => '']));
        }
        $cut($desk, '');
        $shown = $desk->open();
        bts_check_same([$shown['body'], $shown['kept'], $desk->send('Kowalski after a photo that never came', ['stream_slug' => ''])['ok'] ?? null, $texts()], ['', '', true, []], 'and when its save never ends, the composer is free again once it is opened:');
    }
    $pdo->exec('DELETE FROM `' . $prefix . "posts` WHERE title = 'Checked in at Kowalski Home' OR title LIKE 'Media post from %'");
    // Another page still shows the text that the photo took along.
    share_clear($site);
    $desk->open();
    $desk->takeKey($desk->send('Kowalski and the photo', $refusal));
    $phone->open();
    $phone->form['stream_slug'] = '';
    bts_answer(bts_send($site, '/admin/quick-post.php', $desk->cookies, ['stream_body' => '', 'stream_slug' => '', 'stream_submit_action' => 'publish'] + $desk->form, $photo));
    $told = $phone->send();
    $phone->takeKey($told);
    bts_check_same([str_starts_with((string)($told['message'] ?? ''), 'This text was discarded in another tab or browser'), $phone->send()['ok'] ?? null], [true, true], 'The page that still shows such a text isn\'t told that it was saved:');
    // Its own page can still have the form, as when the answer was lost.
    $beside = $desk->send('Kowalski beside the photo', ['stream_slug' => '']);
    bts_check(str_starts_with((string)($beside['message'] ?? ''), 'Another text was already saved from this form'), 'and the page that posted the photo is told that its form was saved already (' . bts_show($beside) . ')');
    $pdo->exec('DELETE FROM `' . $prefix . "posts` WHERE title LIKE 'Media post from %'");
    // A text is discarded while it is being saved. A page that still shows it is told that it may be posted, and then it is.
    share_clear($site);
    $desk->open();
    $desk->takeKey($desk->send('Kowalski in a slow save', $refusal));
    $phone->open();
    $phone->form['stream_slug'] = '';
    $slow = bts_site($site)['root'] . '/slow';
    $form = bts_site($site)['root'] . '/admin/quick-post.php';
    $whole = (string)file_get_contents($form);
    file_put_contents($form, str_replace('$requestStarted = true;', '$requestStarted = true; if (bms_request_text($_POST, "stream_title") === "Slow") { touch(' . var_export($slow, true) . '); for ($i = 0; $i < 200 && is_file(' . var_export($slow, true) . '); $i++) { usleep(50000); clearstatcache(); } }', $whole));
    try {
        $socket = bts_send($site, '/admin/quick-post.php', $desk->cookies, ['stream_submit_action' => 'publish', 'stream_title' => 'Slow', 'stream_slug' => '', 'stream_body' => 'Kowalski in a slow save'] + $desk->form);
        for ($i = 0; $i < 200 && !is_file($slow); $i++) {
            usleep(50000);
            clearstatcache();
        }
        $third->open();
        $third->discard();
        $said = [$phone->send()];
        $phone->takeKey($said[0]);
        unlink($slow);
        bts_answer($socket);
        $said[] = $phone->send();
        $phone->takeKey($said[1]);
    } finally {
        file_put_contents($form, $whole);
    }
    $once = $posted('Kowalski in a slow save');
    bts_check(str_starts_with((string)($said[0]['message'] ?? ''), 'The previous save could not be confirmed.') && str_starts_with((string)($said[1]['message'] ?? ''), 'This text was saved already') && $once === 1 && ($phone->send()['ok'] ?? null) === true, 'A page that was told that a text may be posted is told once it is (' . bts_show([$said, $once]) . ')');
    // The desk changed a text and goes back to the words that the phone still has: that save never ends.
    share_clear($site);
    $desk->open();
    $desk->send('Kowalski back at six', $refusal);
    foreach ([$desk, $phone] as $one) {
        $one->open();
        $one->form['stream_slug'] = '';
    }
    $desk->takeKey($desk->send('Kowalski now at seven', $refusal));
    $phone->takeKey($phone->send('Kowalski back at six', $refusal));
    $both = $texts();
    $cut($desk, 'Kowalski back at six');
    $left = $texts();
    $shown = $phone->open();
    $phone->discard();
    bts_check_same([$both, $left, str_starts_with($shown['kept'], 'This text may not have been posted.'), $texts()], [['Kowalski now at seven', 'Kowalski back at six'], ['Kowalski back at six, unconfirmed'], true, []], 'The same words of two pages are one text while one of them saves them, too, and Discard clears it:');
    // The words from before a save that never ended were never sent.
    share_clear($site);
    $desk->open();
    $desk->send('Kowalski before that save', $refusal);
    foreach ([$desk, $phone] as $one) {
        $one->open();
        $one->form['stream_slug'] = '';
    }
    $cut($phone, 'Kowalski in that save');
    $phone->open();
    $phone->discard();
    $told = $desk->send('Kowalski before that save');
    $desk->takeKey($told);
    bts_check_same([str_starts_with((string)($told['message'] ?? ''), 'This text was discarded in another tab or browser'), $desk->send('Kowalski before that save')['ok'] ?? null], [true, true], 'Once a text whose save never ended is discarded, a page with the words from before it can send those:');
    // Ten are kept, and the older words of one of them are posted.
    share_clear($site);
    $desk->open();
    $desk->send('Kowalski of ten', $refusal);
    share_kept($site, static fn(array $kept): array => ['texts' => array_map(static fn(int $number): array => ['composer_request_key' => bin2hex(random_bytes(16)), 'at' => time(), 'pages' => [], 'from' => '', 'stream_body' => 'Kowalski of ten, ' . $number], range(1, 10))] + $kept);
    foreach ([$desk, $phone] as $one) {
        $one->open();
        $one->form['stream_slug'] = '';
    }
    $desk->send('Kowalski of ten, changed', $refusal);
    $sent = $phone->send();
    bts_check_same([$phone->form['stream_body'], $sent['ok'] ?? null, count($texts()), $texts()[0]], ['Kowalski of ten, 1', true, 10, 'Kowalski of ten, changed'], 'A text that is being posted takes no other\'s place among the ten:');
    // A save is refused, and the database can't be written just then.
    share_clear($site);
    $desk->open();
    $desk->takeKey($desk->send('Kowalski before the database went', $refusal));
    $app = bts_site($site)['root'] . '/_bonumark_stream/app/composer.php';
    $whole = (string)file_get_contents($app);
    file_put_contents($app, str_replace("    try {\n        return bms_composer_change(\$change);\n", "    try {\n        throw new RuntimeException('No database.');\n", $whole));
    try {
        $refused = $desk->send('Kowalski when the database went', $refusal);
    } finally {
        file_put_contents($app, $whole);
    }
    $meanwhile = $texts();
    $shown = $desk->open();
    bts_check_same([str_contains((string)($refused['message'] ?? ''), 'Slug is too long.'), $meanwhile, $shown['body'], $shown['kept'], $texts(), $desk->send(null, ['stream_slug' => ''])['ok'] ?? null], [true, ['Kowalski when the database went, unconfirmed'], 'Kowalski when the database went', 'This text was not posted yet. Post it or discard it.', ['Kowalski when the database went'], true], 'A save that was refused isn\'t called uncertain, though the record couldn\'t say so at once:');
    // The phone let go of a text first, then the desk, but for a title; a third page still sends it.
    share_clear($site);
    $desk->open();
    $desk->takeKey($desk->send('Kowalski let go twice', $refusal));
    $phone->open();
    $third->open();
    $phone->send('', ['stream_slug' => '']);
    $desk->send('', ['stream_slug' => '', 'stream_title' => 'A title of the desk']);
    $third->send('Kowalski let go twice', ['stream_slug' => '']);
    $desk->open();
    bts_check_same([$texts(), $desk->form['stream_title']], [[], 'A title of the desk'], 'A title left in an emptied form stays, whoever let go of its text first:');
    $desk->discard();

    // So can another tab of the same browser, whose session knows of the save.
    $change('Kowalski in one browser');
    $tab = $browser($desk->cookies);
    $tab->form = ['composer_from' => $phone->form['composer_from'], 'composer_page' => str_repeat('a', 32)] + $desk->form;
    share_kept($site, static fn(array $kept): array => ['texts' => [['unconfirmed' => true, 'was' => $phone->form['composer_from']] + $kept['texts'][0]]] + $kept);
    share_session_edit($site, $desk->cookies, static fn(string $data): string => (string)preg_replace('/(s:32:"' . $desk->form['composer_request_key'] . '";a:\d+:\{[^}]*s:5:"state";)s:5:"ready"/', '$1s:7:"working"', $data, 1, $edits) . ($edits === 1 ? '' : throw new RuntimeException('The session has no such form.')));
    $tab->takeKey($tab->send('Kowalski in one browser, in the other tab'));
    bts_check_same([$texts(), $tab->send('Kowalski in one browser, in the other tab')['ok'] ?? null], [['Kowalski in one browser, at the desk, unconfirmed', 'Kowalski in one browser, in the other tab'], true], 'Other words sent from another tab while a save is under way can be sent again too:');

    // Discarded there while it was being saved, and then refused.
    share_clear($site);
    $desk->open();
    $desk->send('Kowalski let go of', $refusal);
    $desk->open();
    file_put_contents($file, str_replace('$requestStarted = true;', '$requestStarted = true; bms_composer_change(static fn(array &$kept) => bms_composer_let_go($kept, $requestKey, ["saved" => false, "unconfirmed" => true])); throw new RuntimeException("Refused meanwhile.");', $code));
    try {
        $told = $desk->send('Kowalski let go of');
    } finally {
        file_put_contents($file, $code);
    }
    bts_check(($told['message'] ?? '') === 'Refused meanwhile.' && ($told['kept'] ?? null) === false && $texts() === [], 'One discarded elsewhere while it was being saved doesn\'t come back, and the answer doesn\'t say that it is kept (' . bts_show([$told['kept'] ?? null, $texts()]) . ')');

    // A page from before an upgrade doesn't say which it is, nor what it was opened with.
    $old = static function (object $page): void {
        unset($page->form['composer_page'], $page->form['composer_from']);
    };
    $change('Kowalski from before');
    $old($phone);
    $phone->send('Kowalski from before, on the phone');
    bts_check($posted('Kowalski from before, on the phone') === 1 && $texts() === ['Kowalski from before, at the desk'], 'What a page opened before an upgrade posts leaves what another page made of the text (' . bts_show($texts()) . ')');
    share_clear($site);
    $desk->open();
    $old($desk);
    $desk->send('Kowalski of an old page', $refusal);
    $desk->send('Kowalski of an old page, corrected', ['stream_slug' => '']);
    bts_check($posted('Kowalski of an old page, corrected') === 1 && $texts() === [], 'and what it posts after a refusal takes the place of its own (' . bts_show($texts()) . ')');
    $pdo->exec('DELETE FROM `' . $prefix . "posts` WHERE content_body LIKE '%Kowalski %'");
});

// Work 95.
bts_section('A new text is posted once, and kept where it was not', static function () use ($context, $browser, $refusal): void {
    ['site' => $site, 'pdo' => $pdo, 'prefix' => $prefix, 'posted' => $posted] = $context;
    share_clear($site);
    // The answer to each is lost, and its page sends the same again once the
    // sign-in has ended: a remembered device has signed the browser in, or the
    // owner has, in another tab.
    foreach (['publish', 'draft'] as $button) {
        foreach (['a remembered device' => true, 'a sign-in in another tab' => false] as $how => $remembered) {
            $phone = $browser(bts_login($site, 'owner', BTS_OWNER_PASSWORD, ['remember' => $remembered]));
            $phone->open();
            $words = 'Kowalski, ' . $button . ', then ' . $how;
            $phone->send($words, ['stream_submit_action' => $button]);
            share_session_edit($site, $phone->cookies, static fn(string $data): string => (string)preg_replace('/bms_active_at\|i:\d+/', 'bms_active_at|i:' . (time() - 90000), $data));
            $stale = $phone->send($words, ['stream_submit_action' => $button]);
            if (!$remembered) {
                $phone->cookies = bts_login($site);
            }
            $phone->renew();
            $again = $phone->send($words, ['stream_submit_action' => $button]);
            bts_check($stale['status'] !== 200 && ($again['ok'] ?? null) === true && $posted($words) === 1 && $phone->open()['body'] === '', 'A new text whose answer was lost is one post, sent again after ' . $how . ' (' . $button . ', ' . bts_show([$stale['status'], $again]) . ')');
        }
    }

    // What a page is told of words it sends once more.
    $elsewhere = 'This text was saved already, from another tab or browser. What you sent now was not. It is still here. Send it again to save it too.';
    $another = 'Another text was already saved from this form, and this one was not. It is still here. Send it again to save it too.';
    $desk = $browser(share_owner($site));
    $phone = $browser(bts_login($site));
    $desk->open();
    $desk->send('Kowalski at five', $refusal);
    $desk->open();
    $phone->open();
    $desk->form['stream_slug'] = $phone->form['stream_slug'] = '';
    // The answer to the desk is lost. The phone posts other words of that text.
    $desk->send('Kowalski at six');
    $phone->takeKey($phone->send('Kowalski at seven'));
    $phone->send('Kowalski at seven');
    bts_expect($posted('Kowalski at six') === 1 && $posted('Kowalski at seven') === 1, 'Two texts were made of one, each posted once');
    $other = clone $desk;
    $said = [];
    foreach (['Kowalski at seven' => $desk, 'Kowalski at eight' => $other] as $words => $page) {
        $answer = $page->send($words);
        $said[] = [$answer['message'] ?? '', $answer['kept'] ?? null, $phone->open()['body']];
    }
    bts_check_same($said, [[$elsewhere, false, ''], [$another, true, 'Kowalski at eight']], 'A page that goes back to words another device has posted is told that they are, and one with words nobody has posted, that those are not:');
    $phone->discard();
    // Refused, changed and posted, and then sent as it was first, from one page.
    $desk->open();
    $desk->send('Kowalski first words', $refusal);
    $desk->form['composer_from'] = '';
    $phone->open();
    $desk->send('Kowalski second words', ['stream_slug' => '']);
    $older = $phone->send(null, ['stream_slug' => '']);
    $answer = $desk->send('Kowalski first words', ['stream_slug' => '']);
    $back = $browser(bts_login($site))->open();
    bts_check(($older['kept'] ?? null) === false && ($answer['message'] ?? '') === $another && ($answer['kept'] ?? null) === true && $back['body'] === 'Kowalski first words' && $back['kept'] === 'This text was not posted yet. Post it or discard it.',
        'The first words of a refused text, sent again from its page once others were posted in their place, are kept as any other refused text (' . bts_show([$answer['message'] ?? '', $answer['kept'] ?? null, $back['body']]) . ')');
    $desk->takeKey($answer);
    $desk->send('Kowalski first words', ['stream_slug' => '']);
    bts_check_same([$posted('Kowalski first words'), $posted('Kowalski second words'), $phone->open()['body']], [1, 1, ''], 'Sent once more, they are a post of their own, and nothing comes back:');

    // The connection to the database ends in the middle of the save: before
    // the post is written, after it, and as it is confirmed.
    $file = bts_site($site)['root'] . '/admin/quick-post.php';
    $code = (string)file_get_contents($file);
    $desk = $browser(share_owner($site));
    $ends = "try { \$bts = bms_db()->query('SELECT CONNECTION_ID()')->fetchColumn(); bms_db()->exec('KILL ' . (int)\$bts); } catch (Throwable) {}\n";
    foreach (['before the post is written' => "    \$now = date('Y-m-d H:i:s');\n", 'after it' => "    \$successReturn = \$returnTo;\n", 'as it is confirmed' => "    \$commitAttempted = true;\n"] as $when => $at) {
        bts_expect(substr_count($code, $at) === 1, 'The fixture ends the connection ' . $when);
        foreach (['new' => false, 'kept' => true] as $which => $kept) {
            $words = 'Kowalski, a ' . $which . ' text, ' . $when;
            $desk->open();
            if ($kept) {
                $desk->send($words, $refusal);
                $desk->open();
            }
            file_put_contents($file, str_replace($at, $at . $ends, $code));
            try {
                $answer = $desk->send($words, ['stream_slug' => '']);
            } finally {
                file_put_contents($file, $code);
            }
            $phone = $browser(bts_login($site));
            $back = [$desk->open(), $phone->open()];
            $unsure = $when === 'as it is confirmed';
            bts_check(($answer['ok'] ?? null) === false && ($answer['kept'] ?? null) === true && array_column($back, 'body') === [$words, $words] && $posted($words) === 0
                && str_starts_with($back[1]['kept'], $unsure ? 'This text may not have been posted.' : 'This text was not posted yet.') && str_starts_with((string)($answer['message'] ?? ''), $unsure ? 'The save result could not be confirmed.' : ''),
                'A ' . $which . ' text whose save loses the database ' . $when . ' is kept, and in each browser once it can be asked again (' . bts_show([$answer['message'] ?? $answer['status'], array_column($back, 'body'), $back[1]['kept']]) . ')');
            $desk->discard();
        }
    }
    $pdo->exec('DELETE FROM `' . $prefix . "posts` WHERE content_body LIKE '%Kowalski%'");
});

bts_section('What the composer keeps when the database can\'t be asked', static function () use ($context, $browser, $refusal): void {
    ['site' => $site, 'pdo' => $pdo, 'prefix' => $prefix, 'posted' => $posted, 'share' => $share] = $context;
    $pdo->exec('DELETE FROM `' . $prefix . "throttle_hits` WHERE bucket = 'share_target'");
    $desk = $browser(share_owner($site));
    $desk->open();
    $desk->send('Kowalski kept before', $refusal);
    $older = $browser($desk->cookies);
    $older->open();
    $older->form['stream_slug'] = '';
    $pdo->exec("RENAME TABLE `{$prefix}autosaves` TO `{$prefix}autosaves_away`");
    try {
        $page = $desk->open();
        $desk->form['stream_slug'] = '';
        $fresh = $desk->send('Kowalski posted all the same');
        $desk->open();
        $desk->send('Kowalski refused meanwhile', $refusal);
        $shared = $share($desk->cookies, ['title' => '', 'text' => 'Kowalski shared meanwhile', 'url' => '']);
        $kept = $older->send();
        $older->discard();
        $said = $desk->open();
    } finally {
        $pdo->exec("RENAME TABLE `{$prefix}autosaves_away` TO `{$prefix}autosaves`");
    }
    bts_check($page['status'] === 200 && $page['body'] === '' && $page['kept'] === '' && ($fresh['ok'] ?? null) === true && $posted('Kowalski posted all the same') === 1, 'The composer opens without it, and posts (HTTP ' . $page['status'] . ')');
    bts_check(($kept['ok'] ?? null) === false && str_starts_with((string)($kept['message'] ?? ''), 'It can\'t be told right now whether this text was posted already, so it was not posted.') && str_contains($said['says'], 'The text could not be discarded. It is still kept.') && $posted('Kowalski kept before') === 0, 'A kept text is neither posted nor discarded by an older page then, and the page says so (' . bts_show($kept['message'] ?? '') . ')');
    $all = [];
    $phone = $browser(bts_login($site));
    $phone->open();
    $desk->open();
    for ($turn = 0; $turn < 4; $turn++) {
        $all[] = $phone->open()['body'];
        $phone->discard();
    }
    bts_check($shared['status'] === 302 && $all === ['Kowalski kept before', 'Kowalski refused meanwhile', 'Kowalski shared meanwhile', ''], 'Nothing is lost: with the database back, all of it is there, in each browser (' . bts_show($all) . ')');
    // Larger than the database takes in one statement: the session keeps it, and the page is shown.
    $packet = (int)$pdo->query('SELECT @@GLOBAL.max_allowed_packet')->fetchColumn();
    /** Whether the page opens, and how long the text in its composer is. */
    $length = static fn(object $of): array => [$of->open()['status'], strlen((string)$of->form['stream_body'])];
    try {
        $pdo->exec('SET GLOBAL max_allowed_packet = 1048576');
    } catch (PDOException) {
        bts_skip('A text larger than the database takes', 'This database user can\'t set max_allowed_packet.');
        $packet = 0;
    }
    if ($packet > 0) {
        try {
            $desk->open();
            $desk->send('Kowalski ' . str_repeat('long ', 300000));
            $seen = [$length($desk), $length($phone)];
        } finally {
            $pdo->exec('SET GLOBAL max_allowed_packet = ' . $packet);
        }
        bts_check_same([...$seen, $length($desk), $length($phone)], [[200, 1500009], [200, 0], [200, 1500009], [200, 1500009]], 'A text larger than the database takes stays in its session until it does, and no page fails:');
        $phone->discard();
    }
    $pdo->exec('DELETE FROM `' . $prefix . "posts` WHERE content_body LIKE '%Kowalski %'");
});

bts_section('What a session held before an upgrade', static function () use ($context, $browser): void {
    ['site' => $site, 'pdo' => $pdo, 'prefix' => $prefix, 'posted' => $posted] = $context;
    $owner = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username = 'owner'")->fetchColumn();
    $text = static fn(string $words, string $key): array => ['composer_request_key' => $key, 'user_id' => $owner, 'stream_body' => $words, 'stream_title' => '', 'return_to' => '/'];
    $shared = static fn(string $words): array => ['title' => '', 'text' => $words, 'url' => '', 'created_at' => time(), 'sent_signed_out' => true];
    /** Leave $held in the session of a browser that was signed in before the upgrade. */
    $leave = static function (array $held, array $more = []) use ($site, $browser): object {
        $of = $browser(bts_login($site));
        share_session_edit($site, $of->cookies, static function (string $data) use ($held, $more): string {
            foreach ($held as $name => $value) {
                $data .= $name . '|' . serialize($value);
            }
            foreach ($more as $pattern => $with) {
                $data = (string)preg_replace($pattern, $with, $data);
            }
            return $data;
        });
        return $of;
    };
    $requests = static fn(array $states): array => ['bms_composer_requests' => array_map(static fn(string $state): array => ['state' => $state, 'user_id' => $owner, 'created' => time()], $states)];
    $keys = array_map(static fn(int $number): string => md5('kowalski before ' . $number), range(0, 5));

    // v0.8.11 kept one text and one share, without a list.
    share_clear($site);
    $desk = $leave(['bms_composer_recovery' => $text('Kowalski of v0.8.11', $keys[0]), 'bms_share_target_pending' => $shared('Kowalski shared to v0.8.11')] + $requests([$keys[0] => 'ready']));
    // The composer was open before the upgrade, and is sent after it.
    $phone = $browser(bts_login($site));
    $desk->open();
    $seen = [$phone->open()['body']];
    $sent = $desk->send();
    $next = $phone->open();
    $seen[] = $next['body'];
    bts_check($seen === ['Kowalski of v0.8.11', 'Kowalski shared to v0.8.11'] && $next['notice'] && ($sent['ok'] ?? null) === true && $posted('Kowalski of v0.8.11') === 1, 'What a session of v0.8.11 held is there in each browser, posted once, and its share comes next, with its notice (' . bts_show($seen) . ')');

    // Lists, and one whose save was never confirmed.
    share_clear($site);
    $desk = $leave(['bms_composer_recovery' => [$text('Kowalski unsure', $keys[1]), $text('Kowalski second', $keys[2])], 'bms_share_target_pending' => [$shared('Kowalski waits')]] + $requests([$keys[1] => 'working', $keys[2] => 'ready']));
    $desk->open();
    $phone = $browser(bts_login($site));
    $seen = [$phone->open()['body']];
    $phone->discard();
    $page = $phone->open();
    $seen[] = $page['body'];
    bts_check($seen === ['Kowalski second', 'Kowalski unsure'] && str_starts_with($page['kept'], 'This text may not have been posted.'), 'Lists are taken over in their order, and the one that was not confirmed says so (' . bts_show($seen) . ')');

    // The first page after the upgrade finds a sign-in that ended by itself, or is the sign-out.
    foreach (['whose idle time was over' => static fn(object $of) => bts_request($site, '/', $of->cookies), 'that signed out' => static fn(object $of) => bts_request($site, '/admin/logout.php', $of->cookies, ['csrf_token' => $of->token])] as $what => $first) {
        share_clear($site);
        $desk = $leave(['bms_composer_recovery' => $text('Kowalski ' . $what, $keys[3])] + $requests([$keys[3] => 'ready']), $what === 'that signed out' ? [] : ['/bms_active_at\|i:\d+/' => 'bms_active_at|i:' . (time() - 90000)]);
        $desk->token = '';
        share_session_edit($site, $desk->cookies, static function (string $data) use ($desk): string {
            $desk->token = preg_match('/csrf_token\|s:\d+:"([^"]+)"/', $data, $token) === 1 ? $token[1] : '';
            return $data;
        });
        $first($desk);
        bts_check_same($browser(bts_login($site))->open()['body'], 'Kowalski ' . $what, 'One of a session ' . $what . ' is there too:');
    }
    share_clear($site);
    $pdo->exec('DELETE FROM `' . $prefix . "posts` WHERE content_body LIKE '%Kowalski %'");
});

bts_section('A request that shows no one the composer takes nothing', static function () use ($context): void {
    ['site' => $site, 'pdo' => $pdo, 'prefix' => $prefix, 'share' => $share, 'composer' => $composer] = $context;
    $pdo->exec('DELETE FROM `' . $prefix . "throttle_hits` WHERE bucket = 'share_target'");
    $owner = share_owner($site);
    $words = 'Harbour lights at dusk.';
    $settings = bts_form_fields(bts_request($site, '/admin/settings-reading.php', $owner)['body'], 'name="sitemap_include_profiles"');
    /** Leave a share and a notice waiting for the next page. */
    $wait = static function () use ($site, &$owner, $share, $settings, $words): void {
        $share($owner, ['title' => '', 'text' => $words, 'url' => '']);
        bts_request($site, '/admin/settings-reading.php', $owner, $settings);
    };
    /** Whether the composer at $path has the share for the first time, and how often the page says the notice. */
    $shows = static function (string $path, array $options = []) use ($site, &$owner, $composer, $words): array {
        $html = bts_request($site, $path, $owner, null, $options)['body'];
        $holds = $composer($html);
        return [$holds['body'] === $words && $holds['ready'], substr_count($html, 'Reading settings saved')];
    };
    $once = [true, 1];
    $gone = [false, 0];
    /** The share stays in the composer until it is discarded. */
    $discard = static function () use ($site, &$owner, $context): void {
        $context['discard']($owner);
    };

    // As assets/stream-owner.js asks after a Post is refused.
    $wait();
    $renewed = bts_request($site, '/admin/stream-composer.php?renew=1&return_to=%2F', $owner, null, ['headers' => ['X-Requested-With: XMLHttpRequest']]);
    $fields = bts_form_fields($renewed['body'], 'name="stream_body"');
    $posted = bts_request($site, '/admin/quick-post.php', $owner, ['stream_body' => 'Written before the sign-in.', 'stream_submit_action' => 'publish'] + $fields, ['headers' => ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']]);
    bts_check($renewed['status'] === 200 && ($fields['csrf_token'] ?? '') !== '' && ($fields['composer_request_key'] ?? '') !== '' && (json_decode($posted['body'], true)['ok'] ?? null) === true,
        'The composer asked for its form token gives a token and a request key that a Post accepts (HTTP ' . $renewed['status'] . ', ' . $posted['status'] . ')');
    $first = $shows('/');
    $second = $shows('/');
    bts_check($first === $once && $second === $gone, 'It takes nothing: the next Home shows what was shared and the notice, once (' . bts_show([$first, $second]) . ')');
    // Nor does a form that asks so get the key of the text the composer keeps, which its own would take the place of.
    $kept = bts_form_fields(bts_request($site, '/', $owner)['body'], 'name="stream_body"');
    $renewed = bts_form_fields(bts_request($site, '/admin/stream-composer.php?renew=1&return_to=%2F', $owner, null, ['headers' => ['X-Requested-With: XMLHttpRequest']])['body'], 'name="stream_body"');
    bts_request($site, '/admin/quick-post.php', $owner, ['stream_body' => 'Written before the sign-in, too.', 'stream_submit_action' => 'publish'] + $renewed);
    bts_check($kept['composer_request_key'] !== $renewed['composer_request_key'] && $composer(bts_request($site, '/', $owner)['body'])['body'] === $words, 'Posting another form\'s text with the key it gave leaves the share where it is');
    $discard();

    $wait();
    $loaded = $shows('/admin/stream-composer.php?return_to=%2F', ['headers' => ['X-Requested-With: XMLHttpRequest']]);
    $next = $shows('/');
    bts_check($loaded === $once && $next === $gone, 'A composer a page loads into place takes both and shows them (' . bts_show([$loaded, $next]) . ')');
    $discard();

    foreach (['/', '/?bms-shared=1'] as $path) {
        $wait();
        $head = bts_request($site, $path, $owner, null, ['method' => 'HEAD']);
        $first = $shows('/');
        $second = $shows('/');
        bts_check($head['status'] === 200 && $first === $once && $second === $gone, 'A HEAD of ' . $path . ' takes nothing: the next Home shows both, once (HTTP ' . $head['status'] . ', ' . bts_show([$first, $second]) . ')');
        $discard();
    }

    $pdo->exec('DELETE FROM `' . $prefix . "posts` WHERE content_body LIKE '%Written before the sign-in%'");
});

bts_section('A signed-out sender who is refused sees why', static function () use ($context): void {
    ['site' => $site, 'pdo' => $pdo, 'prefix' => $prefix, 'table' => $table, 'shared' => $shared, 'share' => $share, 'rows' => $rows, 'token' => $tokenOf, 'composer' => $composer, 'flash' => $flash, 'refused' => $refused] = $context;
    $phone = [];

    $empty = $share($phone, ['title' => ' ', 'text' => '', 'url' => 'not an address']);
    bts_check($refused($empty, 400, 'No shared text or URL was received. Use the front composer to write a normal stream post.') && $rows() === [], 'A share with nothing in it is refused on a page that says why (HTTP ' . $empty['status'] . ')');
    bts_check(preg_match('/<script|\sstyle=|\son[a-z]+\s*=/i', $empty['body']) !== 1 && str_contains($empty['body'], '<a href="/">Back to Pending Share Fixture</a>') && str_contains($empty['body'], '<a href="/admin/login.php">Log in</a>'),
        'The page has no script, inline style or event handler, and links to the site and to sign-in');

    bts_run($site, "bms_set_setting('pwa_share_target_enabled', '0');\nbts_out(true);");
    $off = $share($phone, $shared);
    bts_run($site, "bms_set_setting('pwa_share_target_enabled', '1');\nbts_out(true);");
    bts_check($refused($off, 403, 'Mobile share target is disabled in Stream settings.') && $rows() === [], 'With the share target off, a share is refused on a page that says why (HTTP ' . $off['status'] . ')');

    $foreign = $share($phone, $shared, ['Origin: https://elsewhere.example']);
    $crossSite = $share($phone, $shared, ['Sec-Fetch-Site: cross-site']);
    bts_check($foreign['status'] === 403 && $crossSite['status'] === 403 && str_contains($foreign['body'], 'Invalid share request origin.') && bts_set_cookies($foreign) === [] && $rows() === [],
        'A share from another site is refused as before, and nothing is kept');

    $pdo->exec('DELETE FROM `' . $prefix . "throttle_hits` WHERE bucket = 'share_target'");
    $kept = 0;
    $sent = [];
    for ($attempt = 1; $attempt <= 31; $attempt++) {
        $sent = $share($phone, $shared);
        if ($tokenOf($sent) !== '') {
            $kept++;
        }
    }
    bts_check($kept === 30 && $refused($sent, 429, 'Too many mobile share attempts. Try again in a few minutes.') && count($rows()) === 30,
        'Thirty shares from one client in five minutes are kept, and the next is refused on a page that says why (' . $kept . ' kept, HTTP ' . $sent['status'] . ')');
    $waiting = $tokenOf($share($phone, $shared, [], ['bind' => '127.0.0.2']));
    bts_check($waiting !== '', 'A share from another client is kept');

    $log = bts_site($site)['root'] . '/http.log';
    $logBefore = strlen((string)@file_get_contents($log));
    $pdo->exec('RENAME TABLE `' . $table . '` TO `' . $table . '_away`');
    try {
        $unkept = $share($phone, $shared, [], ['bind' => '127.0.0.3']);
        bts_check($refused($unkept, 503, 'What you shared could not be kept while you sign in. Sign in first, then share it again.'), 'A share that cannot be kept is refused on a page that says to sign in first (HTTP ' . $unkept['status'] . ')');
        $owner = share_owner($site);
        $signedIn = $share($owner, $shared, [], ['bind' => '127.0.0.3']);
        bts_check(str_ends_with($signedIn['location'], '/?bms-shared=1') && $composer(bts_request($site, '/?bms-shared=1', $owner)['body'])['ready'], 'Signed in, a share reaches the composer all the same');
        $unread = bts_request($site, '/admin/share-target.php?pending=' . $waiting, $owner);
        $home = bts_request($site, '/', $owner);
        bts_check($unread['status'] === 302 && !str_contains($unread['location'], 'bms-shared') && str_contains($flash($home['body']), 'What was shared could not be read. Share it again.') && !$composer($home['body'])['ready'],
            'A share that cannot be read after sign-in fills nothing, and the Stream says so (' . $flash($home['body']) . ')');
        $logged = substr((string)@file_get_contents($log), $logBefore);
        // The log names the table without its prefix, which it redacts.
        bts_check(substr_count($logged, 'Bonumark Stream admin error [share-target]: SQLSTATE[42S02]') === 2, 'The log gives the database\'s reason for both');
    } finally {
        $pdo->exec('DROP TABLE IF EXISTS `' . $table . '`');
        $pdo->exec('RENAME TABLE `' . $table . '_away` TO `' . $table . '`');
    }
});

bts_section('A signed-in owner\'s share', static function () use ($context, $postsBefore): void {
    ['site' => $site, 'pdo' => $pdo, 'prefix' => $prefix, 'shared' => $shared, 'share' => $share, 'rows' => $rows, 'composer' => $composer, 'posts' => $posts] = $context;
    $pdo->exec('DELETE FROM `' . $prefix . "throttle_hits` WHERE bucket = 'share_target'");
    $before = count($rows());
    $owner = share_owner($site);
    $sent = $share($owner, $shared);
    bts_check($sent['status'] === 302 && str_ends_with($sent['location'], '/?bms-shared=1') && count($rows()) === $before, 'A signed-in owner\'s share opens the composer, and no record is kept (' . $sent['location'] . ')');
    $filled = $composer(bts_request($site, '/?bms-shared=1', $owner)['body']);
    bts_check($filled['body'] === "Field notes\n\nLow tide at dawn.\n\nhttps://example.com/tide" && $filled['ready'] && !$filled['any_notice'], 'The composer holds what was shared, with no notice of a share sent while signed out');
    bts_check($posts() === $postsBefore, 'No share was published or saved as a post');
});

bts_section('A share sent as another page signs the browser back in', static function () use ($context): void {
    ['site' => $site, 'pdo' => $pdo, 'prefix' => $prefix, 'share' => $share, 'composer' => $composer] = $context;
    // The app is open in a remembered browser whose sign-in has ended. Its page asks the site by itself, and at the
    // same moment something is shared: the page's request comes first and has the device's new cookies.
    foreach (['whose session PHP has cleaned up' => null, 'whose session is idle' => 90000] as $which => $idle) {
        share_clear($site);
        $pdo->exec('DELETE FROM `' . $prefix . "throttle_hits` WHERE bucket = 'share_target'");
        $browser = bts_login($site, 'owner', BTS_OWNER_PASSWORD, ['remember' => true]);
        $pdo->exec("UPDATE `{$prefix}remember_tokens` SET created_at = created_at - INTERVAL 1 HOUR, last_used_at = last_used_at - INTERVAL 1 HOUR");
        if ($idle === null) {
            array_map('unlink', glob(bts_site($site)['root'] . '/sessions/sess_*') ?: []);
        } else {
            share_session_edit($site, $browser, static fn(string $data): string => (string)preg_replace('/bms_active_at\|i:\d+/', 'bms_active_at|i:' . (time() - $idle), $data));
        }
        $shared = $browser;
        $waiting = count($context['rows']());
        bts_request($site, '/', $browser);
        $answer = $share($shared, ['title' => '', 'text' => 'Kowalski shared meanwhile', 'url' => '']);
        $path = [];
        for ($at = $answer['location']; $at !== '' && count($path) < 6; $at = $answer['location']) {
            $path[] = (string)parse_url($at, PHP_URL_PATH);
            $answer = bts_request($site, $at, $browser);
        }
        $shown = $composer($answer['body']);
        bts_check($shown['body'] === 'Kowalski shared meanwhile' && count(share_kept($site)['texts']) === 1 && count($context['rows']()) === $waiting, 'In a browser ' . $which . ', what is shared at that moment is in the composer (' . bts_show([$path, $shown['body']]) . ')');
        bts_check(str_contains($answer['body'], 'This text came from a share sent while signed out. Check it before you post.'), 'and it says that it was sent while signed out');
    }
    // Another browser that is signed in gets nothing from the way back to it.
    share_clear($site);
    $signedOut = [];
    $token = [];
    parse_str((string)parse_url($share($signedOut, ['title' => '', 'text' => 'Kowalski of nobody', 'url' => ''])['location'], PHP_URL_QUERY), $token);
    $other = bts_request($site, (string)($token['return_to'] ?? ''), $browser);
    bts_check($other['status'] === 302 && share_kept($site)['texts'] === [] && share_kept($site)['shares'] === [], 'A share sent signed out by itself still doesn\'t open in a session that signed in before it');
});

bts_section('A page no one sees takes nothing', static function () use ($context): void {
    ['site' => $site, 'pdo' => $pdo, 'prefix' => $prefix, 'share' => $share, 'composer' => $composer] = $context;
    $pdo->exec('DELETE FROM `' . $prefix . "throttle_hits` WHERE bucket = 'share_target'");
    $owner = share_owner($site);
    bts_request($site, '/admin/quick-post.php', $owner, ['stream_submit_action' => 'publish', 'stream_body' => 'Kowalski for the editor'] + bts_form_fields(bts_request($site, '/', $owner)['body'], 'name="stream_body"'));
    $post = (int)(bts_row($site, 'posts', '1 = 1', [], 'id DESC')['id'] ?? 0);
    bts_request($site, '/', $owner);
    /** Leave $key with $value in the signed-in session, then ask for $path as $options say; whether the next pages still show it. */
    $asks = static function (string $key, array $value, string $shows, string $next, string $path, array $options) use ($site, &$owner): bool {
        share_session_edit($site, $owner, static fn(string $data): string => preg_replace('/' . $key . '\|a:\d+:\{.*?\}\}/s', '', $data) . $key . '|' . serialize($value));
        bts_request($site, $path, $owner, null, $options);
        return str_contains(bts_request($site, $next, $owner)['body'], $shows);
    };
    $script = ['headers' => ['X-Requested-With: XMLHttpRequest']];
    $head = ['method' => 'HEAD'];
    $flash = [['message' => 'A code shown once.', 'type' => 'info']];
    foreach ([
        'Load More on the Stream' => ['/stream/?page=2', $script],
        'Load More in search' => ['/search/?q=Kowalski&page=2', $script],
        'a form\'s new token, from Quick edit\'s Admin screen' => ['/admin/quick-edit.php?id=' . $post, $script],
        'a form\'s new token, from the full editor' => ['/admin/edit.php?id=' . $post, $script],
        'a HEAD of an Admin screen' => ['/admin/index.php', $head],
        'a HEAD of the composer' => ['/admin/stream-composer.php', $head],
    ] as $what => [$path, $options]) {
        bts_check($asks('flash', $flash, 'A code shown once.', '/admin/index.php', $path, $options), 'A notice waits past ' . $what);
    }
    bts_check($asks('bms_account_notice', ['message' => 'Your form was taken.', 'type' => 'info'], 'Your form was taken.', '/account/', '/account/', $head), 'The account page\'s notice waits past a HEAD of it');
    $share($owner, ['title' => '', 'text' => 'Kowalski waiting for a page', 'url' => '']);
    bts_request($site, '/admin/stream-composer.php', $owner, null, $head);
    bts_check_same($composer(bts_request($site, '/', $owner)['body'])['body'], 'Kowalski waiting for a page', 'A share waits past a HEAD of the composer');
    $pdo->exec('DELETE FROM `' . $prefix . "posts` WHERE content_body LIKE '%Kowalski %'");
});

bts_section('A share no website started', static function () use ($context, $postsBefore): void {
    ['site' => $site, 'pdo' => $pdo, 'prefix' => $prefix, 'table' => $table, 'shared' => $shared, 'share' => $share, 'rows' => $rows, 'token' => $tokenOf, 'signIn' => $signIn, 'composer' => $composer, 'posts' => $posts] = $context;
    $pdo->exec('DELETE FROM `' . $prefix . "throttle_hits` WHERE bucket = 'share_target'");
    $pdo->exec('DELETE FROM `' . $table . '`');
    $noSite = ['Origin: null', 'Sec-Fetch-Site: none', 'Sec-Fetch-Mode: navigate', 'Sec-Fetch-Dest: document'];
    $text = "Field notes\n\nLow tide at dawn.\n\nhttps://example.com/tide";

    $owner = share_owner($site);
    $sent = $share($owner, $shared, $noSite);
    $filled = $composer(bts_request($site, '/?bms-shared=1', $owner)['body']);
    bts_check($sent['status'] === 302 && str_ends_with($sent['location'], '/?bms-shared=1') && $filled['body'] === $text, 'Signed in, a share with Origin: null and Sec-Fetch-Site: none opens the composer with what was shared (HTTP ' . $sent['status'] . ')');

    $phone = [];
    $sent = $share($phone, $shared, $noSite);
    $token = $tokenOf($sent);
    bts_check($token !== '' && count($rows()) === 1 && bts_set_cookies($sent) === [], 'Signed out, it waits for sign-in (HTTP ' . $sent['status'] . ')');
    if ($token !== '') {
        $browser = $signIn($token)['cookies'];
        bts_request($site, '/admin/share-target.php?pending=' . $token, $browser);
        $filled = $composer(bts_request($site, '/?bms-shared=1', $browser)['body']);
        bts_check($filled['body'] === $text && $filled['notice'], 'After sign-in it fills the composer, under the notice that it was sent while signed out');
        $phone = [];
        $token = $tokenOf($share($phone, $shared, $noSite));
        $context['discard']($owner);
        // Sent after this browser signed in, whichever second that was in.
        $pdo->exec('UPDATE `' . $table . '` SET created_at = created_at + INTERVAL 5 SECOND');
        bts_request($site, '/admin/share-target.php?pending=' . $token, $owner);
        $filled = $composer(bts_request($site, '/?bms-shared=1', $owner)['body']);
        bts_check($token !== '' && $filled['body'] !== $text && $rows() === [], 'A browser that was already signed in doesn\'t open it');
    }

    foreach ([
        'Origin: null without Sec-Fetch-Site' => ['Origin: null'],
        'Origin: null from another site\'s page' => ['Origin: null', 'Sec-Fetch-Site: cross-site'],
        'Origin: null from a page on a sibling address' => ['Origin: null', 'Sec-Fetch-Site: same-site'],
        'Origin: null from a page of the site' => ['Origin: null', 'Sec-Fetch-Site: same-origin'],
        'Origin: null with a Sec-Fetch-Site of its own' => ['Origin: null', 'Sec-Fetch-Site: none, cross-site'],
        'another site\'s Origin with Sec-Fetch-Site: none' => ['Origin: https://elsewhere.example', 'Sec-Fetch-Site: none'],
        'an Origin that only holds null' => ['Origin: null.example', 'Sec-Fetch-Site: none'],
    ] as $label => $headers) {
        foreach (['signed in' => $owner, 'signed out' => []] as $who => $jar) {
            $refused = $share($jar, $shared, $headers);
            bts_check($refused['status'] === 403 && str_contains($refused['body'], 'Invalid share request origin.') && $rows() === [], 'A share with ' . $label . ', ' . $who . ', is refused, and nothing is kept (HTTP ' . $refused['status'] . ')');
        }
    }
    $visitor = [];
    $form = bts_form_fields(bts_request($site, '/admin/login.php', $visitor)['body'], 'name="password"');
    $signedIn = bts_request($site, '/admin/login.php', $visitor, array_merge($form, ['username' => 'owner', 'password' => BTS_OWNER_PASSWORD]), ['headers' => $noSite]);
    bts_check($signedIn['status'] !== 302, 'Sign-in still refuses Origin: null, whatever Sec-Fetch-Site says (HTTP ' . $signedIn['status'] . ')');
    bts_check($posts() === $postsBefore, 'No share was published or saved as a post');
});

bts_finish('Pending share test');
