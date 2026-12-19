<?php
/**
 * Cache headers of pages with a session: HTTP regression test (Work 71).
 *
 * A disposable install is served with each session.cache_limiter value a
 * host may set: public, private, an empty value, and nocache. With each,
 * every answer that starts or resumes a session goes out with headers that
 * keep it out of a shared cache and the browser's: Cache-Control holds
 * no-store, neither public nor a max-age above 0, and an Expires header is
 * in the past. That holds for:
 *
 * - signing in on the Admin form, with Remember this device, and on the
 *   account page;
 * - Admin pages, including one that leaves its Cache-Control to the
 *   session, and the public pages a signed-in owner opens;
 * - a commenter's account page;
 * - a remembered device that signs a returning visitor back in.
 *
 * A page that sends stricter headers of its own still sends them: the
 * composer's no-store, no-cache, must-revalidate, max-age=0. A visit
 * without a session gets the same no-cache headers, and a feed keeps its
 * own public ones.
 *
 * The same holds with session.auto_start, which starts a session on every
 * request before the site's code runs, under public, private and an empty
 * session.cache_limiter. The site ends PHP's session before it does
 * anything else (Work 72), so a visitor's page gets the same no-cache
 * headers, and a feed its own public ones, as without session.auto_start.
 *
 * BMS_SESSION_CACHE_HEADERS_TEST_SOURCE optionally selects the application
 * tree to test, for example a checkout of an earlier commit. Requires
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

$source = rtrim((string)getenv('BMS_SESSION_CACHE_HEADERS_TEST_SOURCE') ?: dirname(__DIR__), '/');

/**
 * Why a cache may keep $response, or '' when no cache may: Cache-Control
 * must hold no-store and neither public nor a max-age or s-maxage above 0,
 * and an Expires header must be in the past.
 */
function sch_keepable(array $response): string
{
    $cacheControl = strtolower(bts_header($response, 'Cache-Control'));
    $directives = array_filter(array_map('trim', explode(',', $cacheControl)), static fn(string $directive): bool => $directive !== '');
    $reasons = [];
    if (!in_array('no-store', $directives, true)) {
        $reasons[] = 'no no-store';
    }
    foreach ($directives as $directive) {
        if ($directive === 'public') {
            $reasons[] = 'public';
        }
        if (preg_match('/^(?:s-)?max-age=(\d+)$/', $directive, $match) === 1 && (int)$match[1] > 0) {
            $reasons[] = $directive;
        }
    }
    $expires = bts_header($response, 'Expires');
    if ($expires !== '') {
        $time = strtotime($expires);
        if ($time !== false && $time > time()) {
            $reasons[] = 'Expires in the future';
        }
    }
    return $reasons === [] ? '' : implode(', ', $reasons) . ' (Cache-Control: ' . ($cacheControl !== '' ? $cacheControl : 'none') . ')';
}

/** Check that no cache may keep $response. */
function sch_check(array $response, string $label): void
{
    $reason = sch_keepable($response);
    bts_check($reason === '', $label . ($reason !== '' ? ': ' . $reason : ''));
}

foreach (['public', 'private', '', 'nocache'] as $limiter) {
    $name = $limiter === '' ? 'an empty session.cache_limiter' : 'session.cache_limiter ' . $limiter;
    bts_section('With ' . $name . ', no page with a session can be kept by a cache', static function () use ($source, $limiter): void {
        $site = bts_site_start(['source' => $source, 'php_ini' => ['session.cache_limiter=' . $limiter], 'accounts' => ['reader' => 'commenter']]);
        try {
            $signIn = bts_sign_in($site, 'owner', BTS_OWNER_PASSWORD, ['remember' => true]);
            bts_expect($signIn['response']['status'] === 302 && (string)($signIn['cookies']['bms_remember'] ?? '') !== '', 'The owner signs in on the Admin form with Remember this device');
            sch_check($signIn['response'], 'The sign-in that starts the session');
            $owner = $signIn['cookies'];
            foreach (['/admin/' => 'The Dashboard', '/admin/users.php' => 'Accounts', '/admin/user.php' => 'Admin → Account', '/admin/media-picker.php' => 'The media picker',
                '/' => 'The home page, for the signed-in owner', '/search.php?q=test' => 'Search, for the signed-in owner', '/account.php' => 'The account page, for the signed-in owner'] as $path => $label) {
                $response = bts_request($site, $path, $owner);
                bts_check($response['status'] === 200, $label . ' answers');
                sch_check($response, $label);
            }

            $composer = bts_request($site, '/admin/stream-composer.php', $owner);
            bts_check(bts_header($composer, 'Cache-Control') === 'no-store, no-cache, must-revalidate, max-age=0', 'The composer keeps its own Cache-Control (' . bts_header($composer, 'Cache-Control') . ')');
            sch_check($composer, 'The composer');

            $device = ['bms_remember' => (string)$signIn['cookies']['bms_remember']];
            $returning = bts_request($site, '/admin/', $device);
            bts_check($returning['status'] === 200 && bts_set_cookie($returning, 'bms_remember') !== '', 'The remembered device signs the owner back in');
            sch_check($returning, 'The page the remembered device signs back in on');

            $reader = bts_sign_in($site, 'reader', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
            bts_expect($reader['response']['status'] === 302, 'A commenter signs in on the account page');
            sch_check($reader['response'], 'The account page sign-in that starts the session');
            $page = bts_request($site, '/account.php', $reader['cookies']);
            bts_check(str_contains($page['body'], 'Your account'), 'The commenter\'s account page answers');
            sch_check($page, 'The commenter\'s account page');

            $visitor = [];
            sch_check(bts_request($site, '/', $visitor), 'The home page without a session');
            $feed = bts_request($site, '/feed.xml', $visitor);
            bts_check(str_starts_with(bts_header($feed, 'Cache-Control'), 'public, max-age='), 'A feed keeps its own public Cache-Control (' . bts_header($feed, 'Cache-Control') . ')');
        } finally {
            bts_site_stop($site);
        }
    });
}

// With session.auto_start, PHP starts a session on every request before the
// site's code runs, with the host's session.cache_limiter. The site ends it
// and takes back its headers, and its own sessions get the no-cache headers.
foreach (['public', 'private', ''] as $limiter) {
    $name = $limiter === '' ? 'an empty session.cache_limiter' : 'session.cache_limiter ' . $limiter;
    bts_section('With session.auto_start and ' . $name . ', no page with a session can be kept by a cache', static function () use ($source, $limiter): void {
        $site = bts_site_start(['source' => $source, 'php_ini' => ['session.auto_start=1', 'session.cache_limiter=' . $limiter]]);
        try {
            $signIn = bts_sign_in($site, 'owner', BTS_OWNER_PASSWORD);
            bts_expect($signIn['response']['status'] === 302, 'The owner signs in on the Admin form');
            sch_check($signIn['response'], 'The sign-in');
            $owner = $signIn['cookies'];
            foreach (['/admin/' => 'The Dashboard', '/admin/user.php' => 'Admin → Account', '/admin/mail.php' => 'Admin → Mail',
                '/' => 'The home page, for the signed-in owner', '/account.php' => 'The account page, for the signed-in owner'] as $path => $label) {
                $response = bts_request($site, $path, $owner);
                bts_check($response['status'] === 200, $label . ' answers');
                sch_check($response, $label);
            }
            $composer = bts_request($site, '/admin/stream-composer.php', $owner);
            bts_check(bts_header($composer, 'Cache-Control') === 'no-store, no-cache, must-revalidate, max-age=0', 'The composer keeps its own Cache-Control (' . bts_header($composer, 'Cache-Control') . ')');

            // A visitor's request has no session, as without session.auto_start.
            $visitor = [];
            sch_check(bts_request($site, '/', $visitor), 'The home page for a visitor');
            $feed = bts_request($site, '/feed.xml', $visitor);
            bts_check(str_starts_with(bts_header($feed, 'Cache-Control'), 'public, max-age='), 'A feed keeps its own public Cache-Control (' . bts_header($feed, 'Cache-Control') . ')');
        } finally {
            bts_site_stop($site);
        }
    });
}

bts_finish('Session cache headers runtime test');
