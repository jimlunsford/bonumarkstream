<?php
/**
 * Feeds, sitemap, and robots.txt: HTTP regression test (Work 51).
 *
 * The RSS feeds, the sitemap, and robots.txt are the same for every visitor, but every request for one started a PHP session: it set
 * a session cookie, wrote a session file, and sent PHP's no-cache headers,
 * so neither browsers nor shared caches could keep them.
 *
 * A disposable install with a published Stream Post and a Commenter answers
 * each of them over loopback HTTP for a new visitor, a signed-in visitor, and
 * a returning visitor who has only a remembered-login cookie. No response may
 * set a cookie or create a session file, and each must be cacheable: a public
 * Cache-Control with a max-age, an Expires time in the future, and no
 * no-cache Pragma. All three visitors get the same bytes, the signed-in
 * visitor stays signed in, and the remembered login keeps its token. Signing
 * in, which starts a session, still sets a session cookie, so the cookie
 * checks can fail. The server log must show no PHP warning.
 *
 * Work 80: sitemap.xml names no stylesheet, and /sitemap.xsl answers 404.
 * When a server rule of an earlier version still sends it to index.php as
 * the stylesheet's route, it answers 404 with the not-found page.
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
    // OPcache off, so the router is read again after a rule is added to it.
    $site = bts_site_start(['source' => $source, 'php_ini' => ['opcache.enable=0']]);
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, 'Protocol post', 'protocol-post', 'published', 'stream', '', ?, '{}', 'Stream', 'stream', 'content/published/protocol-post.md', NULL, '2026-03-10', NULL, 'x', '2026-03-10 15:00:00', '2026-03-10 15:00:00', '2026-03-10 15:00:00')")
            ->execute([$owner, "\nA published post for the feeds.\n"]);
        $pdo->prepare('INSERT INTO `' . $prefix . "users` (username, display_name, email, email_verified_at, password_hash, role, status, created_at, updated_at) VALUES ('reader', 'Reader', 'reader@example.test', UTC_TIMESTAMP(), ?, 'commenter', 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([password_hash((string)$arguments['password'], PASSWORD_DEFAULT)]);
        bts_out(true);
        PHP, ['password' => PROTOCOL_READER_PASSWORD]);

    // The Commenter signs in twice: once for a session, once remembered.
    $signedIn = bts_login($site, 'reader', PROTOCOL_READER_PASSWORD, ['path' => '/account.php']);
    $remembered = bts_login($site, 'reader', PROTOCOL_READER_PASSWORD, ['path' => '/account.php', 'remember' => true]);
    $remembered = ['bms_remember' => (string)($remembered['bms_remember'] ?? '')];
    $tokensBefore = bts_pdo()->query('SELECT selector, token_hash, last_used_at FROM `' . bts_site($site)['prefix'] . 'remember_tokens` ORDER BY selector')->fetchAll(PDO::FETCH_ASSOC);
    bts_check($remembered['bms_remember'] !== '' && count($tokensBefore) === 1, 'The remembered sign-in stored one token');

    $log = bts_site($site)['root'] . '/http.log';
    clearstatcache();
    $logOffset = (int)@filesize($log);
    $paths = ['/feed.xml', '/stream/feed.xml', '/sitemap.xml', '/robots.txt'];
    foreach ($paths as $path) {
        $responses = [];
        $cookies = [];
        $sessions = [];
        foreach (['new visitor' => [], 'signed-in visitor' => $signedIn, 'remembered visitor' => $remembered] as $visitor => $jar) {
            $before = protocol_session_files($site);
            $response = bts_request($site, $path, $jar);
            $responses[$visitor] = $response;
            if (bts_set_cookies($response) !== []) {
                $cookies[] = $visitor . ': ' . implode(' | ', array_map(static fn(string $line): string => (string)strtok($line, ';'), bts_set_cookies($response)));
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
        $same = $responses['signed-in visitor']['body'] === $visitorResponse['body'] && $responses['remembered visitor']['body'] === $visitorResponse['body'];
        bts_check($same, "{$path} is the same for every visitor");
    }
    $none = [];
    $sitemap = bts_request($site, '/sitemap.xml', $none);
    bts_check($sitemap['status'] === 200 && !str_contains($sitemap['body'], '<?xml-stylesheet'), '/sitemap.xml names no stylesheet');
    $answer = bts_request($site, '/sitemap.xsl', $none);
    bts_check($answer['status'] === 404, "/sitemap.xsl answers 404 (HTTP {$answer['status']})");
    // An owner's own server file may keep the rule of an earlier version,
    // which sends the address to index.php. The test server's router takes
    // its rules from .htaccess.
    $root = bts_site($site)['root'];
    file_put_contents($root . '/.htaccess', "\n<IfModule mod_rewrite.c>\n  RewriteRule ^sitemap\\.xsl$ index.php?__bonumark_route=sitemap_xsl [L,QSA]\n</IfModule>\n", FILE_APPEND);
    file_put_contents(bts_site($site)['router'], bts_router_source($root));
    $answer = bts_request($site, '/sitemap.xsl', $none);
    bts_check($answer['status'] === 404 && str_contains($answer['body'], '<h1>Page not found.</h1>'), "Under a server rule kept from an earlier version, /sitemap.xsl answers 404 with the not-found page (HTTP {$answer['status']})");
    clearstatcache();
    $logged = (string)@file_get_contents($log, false, null, $logOffset);
    preg_match_all('/^.*\b(?:Warning|Notice|Deprecated|Fatal error)\b.*$/mi', $logged, $warnings);
    bts_check($warnings[0] === [], 'The server log shows no PHP warning for these requests' . ($warnings[0] === [] ? '' : ': ' . implode(' | ', array_slice($warnings[0], 0, 3))));

    $tokensAfter = bts_pdo()->query('SELECT selector, token_hash, last_used_at FROM `' . bts_site($site)['prefix'] . 'remember_tokens` ORDER BY selector')->fetchAll(PDO::FETCH_ASSOC);
    bts_check($tokensAfter === $tokensBefore, 'The remembered login keeps its token');
    $account = bts_request($site, '/account.php', $signedIn);
    bts_check(str_contains($account['body'], 'Your account') && !str_contains($account['body'], '<h1>Sign in</h1>'), 'The signed-in visitor is still signed in');

    // Signing in starts a session, so it still sets the session cookie.
    $signIn = bts_sign_in($site)['response'];
    bts_check($signIn['status'] === 302 && bts_set_cookies($signIn) !== [], 'Signing in still sets a session cookie');
    bts_site_stop($site);
});

bts_finish('Protocol responses test');
