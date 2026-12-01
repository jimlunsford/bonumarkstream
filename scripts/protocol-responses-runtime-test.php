<?php
/**
 * Feeds, sitemap, and robots.txt: HTTP regression test (Work 51).
 *
 * The RSS feeds, the sitemap and its stylesheet, and robots.txt are the same
 * for every visitor, but every request for one started a PHP session: it set
 * a session cookie, wrote a session file, and sent PHP's no-cache headers,
 * so neither browsers nor shared caches could keep them.
 *
 * A disposable install with a published Stream Post and a Commenter answers
 * each of them over loopback HTTP for a new visitor, a signed-in visitor, and
 * a returning visitor who has only a remembered-login cookie. No response may
 * set a cookie or create a session file, and each must be cacheable: a public
 * Cache-Control with a max-age, an Expires time in the future, and no
 * no-cache Pragma. All three visitors get the same bytes, apart from a
 * feed's lastBuildDate, which is the time of the request, so it differs
 * when the requests fall in different seconds. The signed-in visitor stays
 * signed in, and the remembered login keeps its token. The home
 * page, which uses the session, still sets a session cookie, so the cookie
 * checks can fail. The server log must show no PHP warning.
 *
 * BMS_PROTOCOL_RESPONSES_TEST_SOURCE optionally selects the application tree
 * to test, for example a checkout of an earlier commit. Requires BMS_DB_HOST,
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

$source = (string)getenv('BMS_PROTOCOL_RESPONSES_TEST_SOURCE') ?: dirname(__DIR__);
const PROTOCOL_READER_PASSWORD = 'Reader-Protocol-Pass-51!';

/** The Set-Cookie lines of a response. */
function protocol_set_cookies(array $response): array
{
    return array_values(array_filter($response['headers'], static fn(string $line): bool => stripos($line, 'Set-Cookie:') === 0));
}

/** The session files the site's PHP server has written. */
function protocol_session_files(string $site): array
{
    return glob(bts_site($site)['root'] . '/sessions/sess_*') ?: [];
}

/** Why a response may not be kept by a cache, or '' when it may. */
function protocol_cache_problem(array $response): string
{
    $control = strtolower(bts_header($response, 'Cache-Control'));
    $expires = bts_header($response, 'Expires');
    $pragma = strtolower(bts_header($response, 'Pragma'));
    if (!str_contains($control, 'public') || preg_match('/(?:^|[,\s])max-age=([1-9]\d*)/', $control) !== 1) {
        return 'Cache-Control: ' . ($control === '' ? 'none' : $control);
    }
    if (preg_match('/no-store|no-cache|private/', $control) === 1) {
        return 'Cache-Control: ' . $control;
    }
    if ($expires === '' || (int)strtotime($expires) <= time()) {
        return 'Expires: ' . ($expires === '' ? 'none' : $expires);
    }
    if (str_contains($pragma, 'no-cache')) {
        return 'Pragma: ' . $pragma;
    }
    return '';
}

bts_section('Feeds, sitemap, and robots.txt', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, 'Protocol post', 'protocol-post', 'published', 'stream', '', ?, '{}', 'Stream', 'stream', 'content/published/protocol-post.md', NULL, '2026-03-10', NULL, 'x', '2026-03-10 15:00:00', '2026-03-10 15:00:00', '2026-03-10 15:00:00')")
            ->execute([$owner, "\nA published post for the feeds.\n"]);
        $pdo->prepare('INSERT INTO `' . $prefix . "users` (username, display_name, email, email_verified_at, password_hash, role, status, created_at, updated_at) VALUES ('reader', 'Reader', 'reader@example.test', UTC_TIMESTAMP(), ?, 'commenter', 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([password_hash((string)$arguments['password'], PASSWORD_DEFAULT)]);
        bts_out(true);
        PHP, ['password' => PROTOCOL_READER_PASSWORD]);

    // The Commenter signs in twice: once for a session, once remembered.
    $signIn = static function (bool $remember) use ($site): array {
        $jar = [];
        $page = bts_request($site, '/account.php', $jar);
        $form = ['csrf_token' => bts_token($page['body']), 'action' => 'login', 'username' => 'reader', 'password' => PROTOCOL_READER_PASSWORD];
        if ($remember) {
            $form['remember_me'] = '1';
        }
        $response = bts_request($site, '/account.php', $jar, $form);
        if ($response['status'] !== 302) {
            throw new RuntimeException('The Commenter could not sign in (HTTP ' . $response['status'] . ').');
        }
        return $jar;
    };
    $signedIn = $signIn(false);
    $remembered = $signIn(true);
    $remembered = ['bms_remember' => (string)($remembered['bms_remember'] ?? '')];
    $tokensBefore = bts_pdo()->query('SELECT selector, token_hash, last_used_at FROM `' . bts_site($site)['prefix'] . 'remember_tokens` ORDER BY selector')->fetchAll(PDO::FETCH_ASSOC);
    bts_check($remembered['bms_remember'] !== '' && count($tokensBefore) === 1, 'The remembered sign-in stored one token');

    $log = bts_site($site)['root'] . '/http.log';
    clearstatcache();
    $logOffset = (int)@filesize($log);
    $paths = ['/feed.xml', '/stream/feed.xml', '/sitemap.xml', '/sitemap.xsl', '/robots.txt'];
    foreach ($paths as $path) {
        $responses = [];
        $cookies = [];
        $sessions = [];
        foreach (['new visitor' => [], 'signed-in visitor' => $signedIn, 'remembered visitor' => $remembered] as $visitor => $jar) {
            $before = protocol_session_files($site);
            $response = bts_request($site, $path, $jar);
            $responses[$visitor] = $response;
            if (protocol_set_cookies($response) !== []) {
                $cookies[] = $visitor . ': ' . implode(' | ', array_map(static fn(string $line): string => (string)strtok($line, ';'), protocol_set_cookies($response)));
            }
            clearstatcache();
            $added = array_diff(protocol_session_files($site), $before);
            if ($added !== []) {
                $sessions[] = $visitor;
            }
        }
        $visitorResponse = $responses['new visitor'];
        bts_check($visitorResponse['status'] === 200 && $visitorResponse['body'] !== '', "{$path} answers HTTP 200 (HTTP {$visitorResponse['status']})");
        bts_check($cookies === [], "{$path} sets no cookie" . ($cookies === [] ? '' : ': ' . implode('; ', $cookies)));
        bts_check($sessions === [], "{$path} creates no session file" . ($sessions === [] ? '' : ' (for the ' . implode(', ', $sessions) . ')'));
        $problems = [];
        foreach ($responses as $visitor => $response) {
            $problem = protocol_cache_problem($response);
            if ($problem !== '') {
                $problems[] = $visitor . ': ' . $problem;
            }
        }
        bts_check($problems === [], "{$path} may be cached: public, with a max-age and an Expires time" . ($problems === [] ? ' (' . bts_header($visitorResponse, 'Cache-Control') . ')' : ' (' . implode('; ', $problems) . ')'));
        // A feed's lastBuildDate is the time of its request, so requests a
        // second apart differ there whoever makes them.
        $body = static fn(array $response): string => (string)preg_replace('#<lastBuildDate>[^<]*</lastBuildDate>#', '<lastBuildDate/>', (string)$response['body']);
        $same = $body($responses['signed-in visitor']) === $body($visitorResponse) && $body($responses['remembered visitor']) === $body($visitorResponse);
        bts_check($same, "{$path} is the same for every visitor");
    }
    clearstatcache();
    $logged = (string)@file_get_contents($log, false, null, $logOffset);
    preg_match_all('/^.*\b(?:Warning|Notice|Deprecated|Fatal error)\b.*$/mi', $logged, $warnings);
    bts_check($warnings[0] === [], 'The server log shows no PHP warning for these requests' . ($warnings[0] === [] ? '' : ': ' . implode(' | ', array_slice($warnings[0], 0, 3))));

    $tokensAfter = bts_pdo()->query('SELECT selector, token_hash, last_used_at FROM `' . bts_site($site)['prefix'] . 'remember_tokens` ORDER BY selector')->fetchAll(PDO::FETCH_ASSOC);
    bts_check($tokensAfter === $tokensBefore, 'The remembered login keeps its token');
    $account = bts_request($site, '/account.php', $signedIn);
    bts_check(str_contains($account['body'], 'Your account') && !str_contains($account['body'], '<h1>Sign in</h1>'), 'The signed-in visitor is still signed in');

    // The home page uses the session, so a new visitor still gets its cookie.
    $visitor = [];
    $home = bts_request($site, '/', $visitor);
    bts_check($home['status'] === 200 && protocol_set_cookies($home) !== [], 'The home page still sets a session cookie for a new visitor');
    bts_site_stop($site);
});

bts_finish('Protocol responses test');
