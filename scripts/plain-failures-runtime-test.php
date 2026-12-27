<?php
/**
 * What an address answers when nothing in it catches a failure: HTTP
 * regression test (Work 81A).
 *
 * Every web address is opened, listed from the files the web server runs
 * and the routes of .htaccess: each public page, Admin screen and
 * installer, the manifest, the app icon, the analytics collector, likes,
 * the Remote API, web cron and the ActivityPub addresses.
 *
 * - With each of a number of slips in config.php, or in a file it loads,
 *   text outside PHP code included: a value from it is on no page and in no
 *   log, no address leads to the installer, and the error log names the file
 *   and the line, once a request. Where the file still gives its settings,
 *   the site goes on. Otherwise each address says that it can't be read, or
 *   the public notice.
 * - With the database away, and refusing the login, as a visitor, a
 *   commenter and the owner: HTTP 503 with Retry-After, and one line in the
 *   error log. Neither the database's password nor a typed one is on a page
 *   or in the log, also where PHP's settings keep what a function was given
 *   in a stack trace (zend.exception_ignore_args off).
 * - With any other failure in an Admin screen: HTTP 500 in place of the
 *   page, or the notice at its end when a part of it has gone out.
 *
 * The sitemap is whole on a full disk, and nothing of it is kept.
 *
 * Each answer has the shape of the address's other failures, the security
 * headers, and headers that keep every cache from storing it. It holds none
 * of PHP's words, whatever display_errors is: the addresses are opened
 * under PHP-FPM behind Nginx with display_errors locked on, output_buffering
 * 0 and 4096, and not locked.
 *
 * The Admin's sign-in, with the account's row held, answers as the account
 * page's form does, and nobody is signed in. The installer offers no setup
 * and writes no setup key on a site whose config.php can't be read, or is gone
 * from an installed site. The
 * command-line scripts say it, and exit with a failure.
 *
 * BMS_PLAIN_FAILURES_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit.
 * BMS_PLAIN_FAILURES_TEST_REQUIRE=1 fails the test when PHP-FPM or Nginx is
 * missing, instead of skipping those parts. Requires BMS_DB_HOST,
 * BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and BMS_DB_DANGER_RESET=1. Only
 * random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
require __DIR__ . '/fixtures/fpm-site.php';
bts_require_database();

$source = rtrim((string)getenv('BMS_PLAIN_FAILURES_TEST_SOURCE') ?: dirname(__DIR__), '/');
const PF_NOTICE = 'The request could not be completed. Try again or contact the site admin.';
const PF_CONFIG = '_bonumark_stream/config.php can\'t be read. The server\'s error log has the detail.';
const PF_DATABASE = 'The site\'s database can\'t be read. The server\'s error log has the detail.';
const PF_AFTER_FORM = ' Check whether your change was saved before you send it again.';
/** What every slip leaves in config.php of a value, and no page or log may hold. */
const PF_VALUE = ['Tr0ub', 'Kowalski77'];
// PHP keeps the first 15 characters of an argument in a stack trace.
const PF_TYPED = 'Typed-3417';

/**
 * How each file at the site's root, and each Admin and API file that isn't
 * a page, answers a failure. Every other file in admin/ is an Admin page.
 */
const PF_FILES = [
    'account.php' => 'page', 'comments.php' => 'page', 'index.php' => 'page', 'page.php' => 'page', 'profile.php' => 'page', 'profile-export.php' => 'page', 'search.php' => 'page',
    'analytics.php' => 'nothing', 'install.php' => 'admin', 'manifest.php' => 'error', 'pwa-icon.php' => 'text', 'stream-like.php' => 'message',
    'admin/autosave.php' => 'admin-error', 'admin/scheduled-runner.php' => 'admin-error',
    'admin/link-preview.php' => 'admin-message', 'admin/media-picker.php' => 'admin-message', 'admin/places-nearby.php' => 'admin-message', 'admin/places-save.php' => 'admin-message', 'admin/stream-quick-edit.php' => 'admin-message',
    'admin/stream-composer.php' => 'text', 'admin/stream-like.php' => 'message',
    'api/v1/cron.php' => 'error', 'api/v1/media.php' => 'api', 'api/v1/media/import.php' => 'api', 'api/v1/status.php' => 'api', 'api/v1/stream/posts.php' => 'api',
];
/** An address of each clean route in .htaccess, and how it answers a failure. */
const PF_ROUTES = [
    'account' => ['/account/', 'page'], 'comments' => ['/comments.php?slug=harbor', 'page'], 'feed' => ['/feed.xml', 'text'], 'following' => ['/following/', 'page'], 'following_conversation' => ['/following/conversation/', 'page'],
    'page' => ['/pages/about/', 'page'], 'profile' => ['/profile/owner/', 'page'], 'robots' => ['/robots.txt', 'text'], 'search' => ['/search/?q=harbor', 'page'], 'sitemap' => ['/sitemap.xml', 'text'], 'stream' => ['/stream/harbor/', 'page'],
    'api_media' => ['/api/v1/media', 'api'], 'api_media_import' => ['/api/v1/media/import', 'api'], 'api_status' => ['/api/v1/status', 'api'], 'api_stream_posts' => ['/api/v1/stream/posts', 'api'], 'web_cron' => ['/api/v1/cron', 'error'],
    'activitypub_actor' => ['/activitypub/actor', 'activitypub'], 'activitypub_create_activity' => ['/activitypub/activities/create/1', 'activitypub'], 'activitypub_event_activity' => ['/activitypub/activities/events/1', 'activitypub'],
    'activitypub_followers' => ['/activitypub/followers', 'activitypub'], 'activitypub_following' => ['/activitypub/following', 'activitypub'], 'activitypub_inbox' => ['/activitypub/inbox', 'activitypub'], 'activitypub_object' => ['/activitypub/objects/1', 'activitypub'],
    'activitypub_outbox' => ['/activitypub/outbox', 'activitypub'], 'activitypub_owner_activity' => ['/activitypub/activities/owner/follow/0123456789abcdef0123456789abcdef', 'activitypub'], 'activitypub_webfinger' => ['/.well-known/webfinger?resource=acct:owner@stream.example', 'activitypub'],
];

/** Every address: its path => how it answers a failure. */
function pf_addresses(string $source): array
{
    $addresses = [];
    $listed = [];
    foreach (array_merge(glob($source . '/*.php'), glob($source . '/admin/*.php'), glob($source . '/api/v1/*.php'), glob($source . '/api/v1/*/*.php')) as $path) {
        $file = substr($path, strlen($source) + 1);
        if (str_starts_with(basename($file), '_')) {
            continue;
        }
        $listed[] = $file;
        // Only a file that ends as JSON does here answers JSON at once.
        $kind = PF_FILES[$file] ?? (str_starts_with($file, 'admin/') ? 'admin' : '');
        bts_check($kind !== '', 'This test knows how ' . $file . ' answers');
        $json = preg_match('/^bms_json_headers\(/m', (string)file_get_contents($path)) === 1;
        bts_check($json === in_array($kind, ['admin-error', 'admin-message'], true), 'And that ' . $file . ($json ? ' answers JSON' : ' does not always answer JSON'));
        $addresses[$file === 'index.php' ? '/' : ($file === 'admin/index.php' ? '/admin/' : '/' . $file)] = $kind;
    }
    bts_check(array_diff(array_keys(PF_FILES), $listed) === [], 'Every file this test names is there');
    preg_match_all('/index\.php\?__bonumark_route=([a-z_]+)/', (string)file_get_contents($source . '/.htaccess'), $routes);
    $routes = array_values(array_unique($routes[1]));
    sort($routes);
    $known = array_keys(PF_ROUTES);
    sort($known);
    bts_check_same($routes, $known, 'The routes in .htaccess, all known to this test');
    foreach (PF_ROUTES as [$path, $kind]) {
        $addresses[$path] = $kind;
    }
    return $addresses;
}

/**
 * Send requests to the site, four at a time, and return their answers under
 * the same keys. A request is a path, or [path, cookies, form, headers].
 */
function pf_open(string $site, array $requests): array
{
    $multi = curl_multi_init();
    $waiting = $requests;
    $open = [];
    $answers = [];
    do {
        while ($waiting !== [] && count($open) < 4) {
            $key = array_key_first($waiting);
            [$path, $cookies, $form, $lines] = array_pad((array)$waiting[$key], 4, null);
            unset($waiting[$key]);
            $handle = curl_init(bts_site($site)['base'] . $path);
            $headers = [];
            curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 60, CURLOPT_FORBID_REUSE => true, CURLOPT_HTTPHEADER => (array)$lines, CURLOPT_USERAGENT => 'Bonumark Disposable Site Regression',
                CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$answers, $key): int {
                    if (trim($line) !== '') {
                        $answers[$key]['headers'][] = trim($line);
                    }
                    return strlen($line);
                }]);
            if ($cookies) {
                curl_setopt($handle, CURLOPT_COOKIE, implode('; ', array_map(static fn(string $name, string $value): string => $name . '=' . $value, array_keys($cookies), $cookies)));
            }
            if ($form !== null) {
                curl_setopt($handle, CURLOPT_POSTFIELDS, http_build_query($form));
            }
            curl_multi_add_handle($multi, $handle);
            $open[(int)$handle] = [$key, $handle];
        }
        curl_multi_exec($multi, $running);
        curl_multi_select($multi, 0.2);
        while (($done = curl_multi_info_read($multi)) !== false) {
            [$key, $handle] = $open[(int)$done['handle']];
            unset($open[(int)$done['handle']]);
            $answers[$key] += ['status' => (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => (string)curl_multi_getcontent($handle), 'location' => ''];
            $answers[$key]['location'] = bts_header($answers[$key], 'Location');
            curl_multi_remove_handle($multi, $handle);
        }
    } while ($waiting !== [] || $open !== []);
    curl_multi_close($multi);
    return $answers;
}

/** The error log's text since it held $before bytes, 8 MB at most, and its entries: PHP 8.5 adds a stack trace to PHP's own. */
function pf_log(string $log, int $before): string
{
    clearstatcache();
    return is_file($log) ? (string)file_get_contents($log, false, null, $before, 8000000) : '';
}

function pf_entries(string $text): array
{
    return array_values(array_filter(explode("\n", $text), static fn(string $line): bool => str_starts_with($line, '[')));
}

function pf_size(string $log): int
{
    clearstatcache();
    return is_file($log) ? (int)filesize($log) : 0;
}

/** Which of $texts $text holds. */
function pf_holds(string $text, array $texts): array
{
    return array_values(array_filter($texts, static fn(string $needle): bool => $needle !== '' && str_contains($text, $needle)));
}

/** PHP's words, a query's, or the site's folder on a page. */
function pf_php_words(string $site, string $body): array
{
    return pf_holds($body, ['Warning', 'Notice:', 'Deprecated', 'Fatal error', 'Parse error', 'Uncaught', 'Stack trace', 'SQLSTATE', 'PDOException', '.php on line', '.php:', 'bms_t', 'detail for the log', bts_site($site)['root'], (string)getenv('BMS_DB_PASS')]);
}

/**
 * Why $answer isn't how an address of kind $kind answers a failure with
 * HTTP $status, or ''. $says is what an Admin address says of it.
 */
function pf_wrong(string $site, array $answer, string $kind, int $status, string $says): string
{
    $problems = [];
    if ($answer['status'] !== ($kind === 'nothing' ? 204 : $status)) {
        $problems[] = 'HTTP ' . $answer['status'];
    }
    if ($answer['location'] !== '') {
        $problems[] = 'leads to ' . $answer['location'];
    }
    $cache = bts_header($answer, 'Cache-Control');
    if (!str_contains($cache, 'no-store') || str_contains($cache, 'public')) {
        $problems[] = 'Cache-Control ' . $cache;
    }
    if ($kind !== 'nothing' && (preg_match('/^[1-9][0-9]*$/', bts_header($answer, 'Retry-After')) === 1) !== ($status === 503)) {
        $problems[] = 'Retry-After ' . (bts_header($answer, 'Retry-After') ?: 'missing');
    }
    if (!str_contains(bts_header($answer, 'Content-Security-Policy'), "frame-ancestors 'none'") || bts_header($answer, 'X-Content-Type-Options') !== 'nosniff' || bts_header($answer, 'X-Frame-Options') !== 'DENY') {
        $problems[] = 'not the security headers';
    }
    $words = pf_php_words($site, $answer['body']);
    if ($words !== []) {
        $problems[] = 'holds ' . implode(', ', $words);
    }
    $type = strtolower(bts_header($answer, 'Content-Type'));
    $expected = match ($kind) {
        'admin', 'page' => 'text/html; charset=utf-8',
        'text' => 'text/plain; charset=utf-8',
        default => 'application/json; charset=utf-8',
    };
    if ($type !== $expected) {
        $problems[] = 'Content-Type ' . $type;
    }
    $json = match ($kind) {
        'activitypub' => ['error' => 'The ActivityPub response is temporarily unavailable.'],
        'admin-error' => ['ok' => false, 'error' => $says],
        'admin-message' => ['ok' => false, 'message' => $says],
        'api' => ['ok' => false, 'error' => ['code' => 'server_error', 'message' => 'The API request could not be completed.']],
        'error' => ['ok' => false, 'error' => PF_NOTICE],
        'message' => ['ok' => false, 'message' => PF_NOTICE],
        'step' => ['state' => 'stopped', 'message' => $says, 'can_continue' => true],
        default => null,
    };
    $text = trim((string)preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string)preg_replace('#<head>.*?</head>#s', '', $answer['body'])), ENT_QUOTES, 'UTF-8')));
    $right = match (true) {
        $kind === 'nothing' => $answer['body'] === '',
        $kind === 'text' => trim($answer['body']) === PF_NOTICE,
        $json !== null => json_decode($answer['body'], true) === $json,
        default => preg_match('/^\s*<!doctype html>\s*<html\b.*<\/html>\s*$/is', $answer['body']) === 1 && substr_count(strtolower($answer['body']), '<html') === 1
            && str_contains($text, $kind === 'admin' ? 'This page could not be shown.' . $says : PF_NOTICE),
    };
    if (!$right) {
        $problems[] = 'says ' . substr($text, 0, 200);
    }
    // Its stylesheets are at the site's own address, and are there.
    if (in_array($kind, ['admin', 'page'], true) && preg_match_all('/<link rel="stylesheet" href="([^"]+)"/', $answer['body'], $links) > 0) {
        foreach ($links[1] as $link) {
            if (!is_file(bts_site($site)['docroot'] . rawurldecode((string)parse_url(html_entity_decode($link), PHP_URL_PATH)))) {
                $problems[] = 'no stylesheet at ' . $link;
            }
        }
    }
    return implode('; ', $problems);
}

/** Report the addresses in $wrong as one check. */
function pf_report(array $wrong, string $label): void
{
    bts_check($wrong === [], $label . ($wrong === [] ? '' : ' (' . count($wrong) . ' not: ' . substr(implode(' | ', array_map(static fn(string $path, string $why): string => $path . ': ' . $why, array_keys($wrong), $wrong)), 0, 1200) . ')'));
}

/** A site where every address answers something of its own: a post, a Page, a commenter, and each optional feature on. */
function pf_site(string $source, array $options = []): string
{
    $site = bts_site_start($options + ['source' => $source, 'address' => bts_free_address(), 'serve' => false, 'accounts' => ['reader' => 'commenter'], 'config' => [
        'base_url' => 'https://stream.example', 'activitypub_enabled' => '1', 'pwa_enabled' => '1', 'pwa_share_target_enabled' => '1', 'remote_posting_enabled' => '1', 'remote_media_upload_enabled' => '1',
        'scheduled_tasks_web_cron_enabled' => '1', 'analytics_enabled' => '1', 'homepage_mode' => 'stream',
    ]]);
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        bms_upsert_database_content(['slug' => 'harbor', 'title' => 'Harbor', 'description' => 'The harbor.', 'body' => 'The harbor at dusk.', 'date' => '2026-03-01', 'stream_created_at' => '2026-03-01 09:00:00', 'content_type' => 'stream', 'post_type' => 'stream'], 'published', 'harbor.md', $owner);
        bms_upsert_database_content(['slug' => 'about', 'title' => 'About', 'description' => 'About.', 'body' => 'The harbor has a lighthouse.', 'date' => '2026-03-01', 'stream_created_at' => '2026-03-01 08:00:00', 'content_type' => 'page', 'post_type' => 'page'], bms_section_for_content('page', 'published'), 'about.md', $owner);
        bms_activitypub_create_signing_key();
        bts_out(true);
        PHP);
    return $site;
}

/**
 * After a file of the site has changed, open one address that loads it
 * alone, where the site is served with PHP's opcode cache on. When two
 * requests come at once right after a change, the first marks the cache's
 * old copy as gone while the second can already have it in hand, and still
 * run it. What this one leaves in the error log is not a check's: count the
 * entries from after it.
 */
function pf_settle(string $site): void
{
    if (!empty(bts_site($site)['opcache'])) {
        pf_open($site, ['/robots.txt']);
    }
}

/** Run $check with config.php, and with $part in a file beside it when it is given, as $text. */
function pf_with_config(string $site, string $text, ?string $part, callable $check): void
{
    $config = bts_site($site)['root'] . '/_bonumark_stream/config.php';
    $stored = (string)file_get_contents($config);
    $loaded = dirname($config) . '/private-part.php';
    file_put_contents($config, $text);
    if ($part !== null) {
        file_put_contents($loaded, $part);
    }
    try {
        pf_settle($site);
        $check();
    } finally {
        file_put_contents($config, $stored);
        @unlink($loaded);
        pf_settle($site);
    }
}

/**
 * The slips: a name => [config.php, the file it loads or null, what the site
 * does: 'goes on', 'away', where the database refuses the password that is
 * left, or 'stops'; and the line the error log names: a number, 0 for any,
 * and null where there is none].
 */
function pf_slips(string $site): array
{
    $stored = (string)file_get_contents(bts_site($site)['root'] . '/_bonumark_stream/config.php');
    $put = static function (string $text, string $key, string $line): string {
        $changed = preg_replace_callback('/\'' . $key . '\'\s*=>\s*\'[^\']*\'/', static fn(): string => $line, $text, 1, $count);
        if ($count !== 1) {
            throw new RuntimeException('The test finds no ' . $key . ' in config.php.');
        }
        return (string)$changed;
    };
    $lineOf = static fn(string $text): int => substr_count(substr($text, 0, (int)strpos($text, 'Tr0ub')), "\n") + 1;
    $goesOn = ['a $' => '"Tr0ub$Kowalski77&x"', 'a $x->' => '"Tr0ub$x->Kowalski77&x"'];
    $stops = ['a {$' => '"Tr0ub{$Kowalski77&x"', 'a $x[' => '"Tr0ub$x[Kowalski77&x"', 'no quotes' => 'Tr0ub_Kowalski77', 'a quote inside' => '\'Tr0ub\'Kowalski77\''];
    $slips = [];
    foreach (['password' => 'the password', 'security_salt' => 'the salt'] as $key => $name) {
        foreach ($goesOn as $label => $value) {
            $text = $put($stored, $key, '\'' . $key . '\' => ' . $value);
            $slips[$label . ' in ' . $name] = [$text, null, $key === 'password' ? 'away' : 'goes on', $lineOf($text)];
        }
        foreach ($stops as $label => $value) {
            $slips[$label . ' in ' . $name] = [$put($stored, $key, '\'' . $key . '\' => ' . $value), null, 'stops', 0];
        }
        $slips['no arrow before ' . $name] = [$put($stored, $key, '\'' . $key . '\' \'Tr0ubKowalski77\''), null, 'stops', 0];
    }
    $slips['a comma too many'] = [$put($stored, 'password', '\'password\' => \'Tr0ubKowalski77\','), null, 'stops', 0];
    $slips['no text at all'] = ['', null, 'stops', 0];
    // Text outside PHP code, which PHP prints: the whole file without its
    // first line, or from a closing tag on, and an old line above the first.
    $plain = substr($put($stored, 'security_salt', '\'security_salt\' => \'Tr0ubKowalski77\''), strlen("<?php\n"));
    $slips['no <?php'] = [$plain, null, 'stops', 0];
    $slips['a ?> in a comment'] = ["<?php\n// ?> " . $plain, null, 'stops', 0];
    $slips['another editor\'s character set'] = [(string)mb_convert_encoding("<?php\n" . $plain, 'UTF-16', 'UTF-8'), null, 'stops', 0];
    $slips['a line above <?php'] = ["Tr0ubKowalski77\n" . $stored, null, 'goes on', null];
    $slips['an exit'] = ["<?php\nexit;\n" . $plain, null, 'stops', null];
    // The same in a file config.php loads: the whole database part.
    $start = (int)strpos($stored, "'database' =>");
    $open = (int)strpos($stored, 'array (', $start);
    $depth = 0;
    for ($end = $open; $end < strlen($stored); $end++) {
        $depth += ['(' => 1, ')' => -1][$stored[$end]] ?? 0;
        if ($stored[$end] === ')' && $depth === 0) {
            break;
        }
    }
    $loads = substr($stored, 0, $open) . 'require __DIR__ . \'/private-part.php\'' . substr($stored, $end + 1);
    $part = "<?php\nreturn " . substr($stored, $open, $end + 1 - $open) . ";\n";
    foreach ($goesOn as $label => $value) {
        $text = $put($part, 'password', '\'password\' => ' . $value);
        $slips[$label . ' in a file it loads'] = [$loads, $text, 'away', $lineOf($text)];
    }
    foreach ($stops as $label => $value) {
        $slips[$label . ' in a file it loads'] = [$loads, $put($part, 'password', '\'password\' => ' . $value), 'stops', 0];
    }
    $slips['no arrow in a file it loads'] = [$loads, $put($part, 'password', '\'password\' \'Tr0ubKowalski77\''), 'stops', 0];
    $slips['a comma too many in a file it loads'] = [$loads, $put($part, 'password', '\'password\' => \'Tr0ubKowalski77\','), 'stops', 0];
    $slips['no text at all in a file it loads'] = [$loads, '', 'stops', 0];
    $slips['no <?php in a file it loads'] = [$loads, substr($put($part, 'password', '\'password\' => \'Tr0ubKowalski77\''), strlen("<?php\n")), 'stops', 0];
    return $slips;
}

/** Every slip, at every address. */
function pf_check_slips(string $site, string $log, array $addresses): void
{
    $paths = array_combine(array_keys($addresses), array_keys($addresses));
    foreach (pf_slips($site) as $slip => [$text, $part, $does, $line]) {
        pf_with_config($site, $text, $part, static function () use ($site, $log, $addresses, $paths, $slip, $part, $does, $line): void {
            $before = pf_size($log);
            $answers = pf_open($site, $paths);
            $logged = pf_log($log, $before);
            $away = $does === 'away';
            $wrong = [];
            foreach ($answers as $path => $answer) {
                if ($does === 'goes on') {
                    $why = array_merge(pf_php_words($site, $answer['body']), pf_holds(implode("\n", $answer['headers']) . $answer['body'], PF_VALUE), preg_match('#/install\.php#', $answer['location']) === 1 ? ['the installer\'s address'] : [], $answer['status'] >= 500 ? ['HTTP ' . $answer['status']] : []);
                    // Without its salt, ActivityPub's key can't be read, and it says so.
                    $why = $addresses[$path] === 'activitypub' && $why === ['HTTP 503'] ? '' : implode(', ', $why);
                } else {
                    $why = implode('; ', array_filter([pf_wrong($site, $answer, $addresses[$path], $away ? 503 : 500, $away ? PF_DATABASE : PF_CONFIG), implode(', ', pf_holds(implode("\n", $answer['headers']) . $answer['body'], PF_VALUE))]));
                }
                if ($why !== '') {
                    $wrong[$path] = $why;
                }
            }
            pf_report($wrong, 'With ' . $slip . ', each of ' . count($answers) . ' addresses ' . ['goes on' => 'goes on', 'away' => 'says that the database can\'t be read', 'stops' => 'says that the file can\'t be read'][$does]);
            bts_check(pf_holds($logged, PF_VALUE) === [], 'The error log holds no part of the value' . (pf_holds($logged, PF_VALUE) === [] ? '' : ' (' . substr($logged, (int)strpos($logged, 'Tr0ub'), 200) . ')'));
            // A file that gives nothing is missed where config.php uses it.
            $file = $part !== null && !str_starts_with($slip, 'no text') && !str_starts_with($slip, 'no <?php') ? 'private-part' : 'config';
            $lines = preg_grep('/ in \S*\/_bonumark_stream\/' . $file . '\.php' . ($line === null ? '' : ' on line ' . ($line > 0 ? $line : '\d+')) . '$/', pf_entries($logged));
            $others = count(pf_entries($logged)) - count($lines);
            bts_check(count($lines) === count($answers) && ($does !== 'stops' || $others === 0), 'It names ' . $file . '.php' . ($line === null ? '' : ' and the line') . ' once for each request (' . count($lines) . ' of ' . count($answers) . ', and ' . $others . ' other entries' . (count($lines) === count($answers) ? '' : ': ' . substr(implode(' / ', array_slice(pf_entries($logged), 0, 3)), 0, 700)) . ')');
        });
    }
}

/** The database away, and refusing the login, at every address, for everyone. */
function pf_check_database(string $site, string $log, array $addresses): void
{
    $config = bts_site($site)['root'] . '/_bonumark_stream/config.php';
    $stored = (string)file_get_contents($config);
    $jars = ['a visitor' => [], 'a commenter' => bts_login($site, 'reader'), 'the owner' => bts_login($site)];
    $refusing = (string)preg_replace('/\'password\'\s*=>\s*\'[^\']*\'/', '\'password\' => \'Tr0ubKowalski77\'', $stored);
    $states = ['The database away' => preg_replace('/\'host\'\s*=>\s*\'[^\']*\'/', '\'host\' => \'127.0.0.1:' . explode(':', bts_free_address())[1] . '\'', $refusing), 'The database refusing the login' => $refusing];
    // Forms that carry a password, and one that changes something.
    $forms = [
        '/admin/login.php' => ['username' => 'owner', 'password' => PF_TYPED], '/account.php' => ['action' => 'login', 'username' => 'owner', 'password' => PF_TYPED], '/admin/user-new.php' => ['username' => 'new', 'password' => PF_TYPED],
        '/install.php?step=setup' => ['username' => 'owner', 'password' => PF_TYPED, 'confirm_password' => PF_TYPED], '/admin/settings.php' => ['site_name' => 'Harbor', 'current_password' => PF_TYPED], '/admin/autosave.php' => ['markdown' => 'Text'],
    ];
    $scripts = ['/admin/export.php' => 'step', '/admin/import.php' => 'step', '/admin/quick-post.php' => 'admin-message', '/admin/stream-trash.php' => 'admin-message'];
    foreach ($states as $state => $text) {
        pf_with_config($site, (string)$text, null, static function () use ($site, $log, $addresses, $jars, $state, $forms, $scripts): void {
            foreach ($jars as $who => $jar) {
                $before = pf_size($log);
                $requests = [];
                foreach ($addresses as $path => $kind) {
                    $requests[$path] = [$path, $jar];
                }
                $answers = pf_open($site, $requests);
                $wrong = array_filter(array_map(static fn(string $path): string => pf_wrong($site, $answers[$path], $addresses[$path], 503, PF_DATABASE), array_combine(array_keys($addresses), array_keys($addresses))));
                pf_report($wrong, $state . ', each of ' . count($answers) . ' addresses says so to ' . $who);
                $logged = pf_log($log, $before);
                $entries = pf_entries($logged);
                bts_check(pf_holds($logged, PF_VALUE) === [] && !str_contains($logged, 'Stack trace'), 'The error log holds neither the database\'s password nor a stack trace');
                bts_check(count($entries) === count($answers) && count(preg_grep('/^\[[^\]]+\] Bonumark Stream (?:request|public page) failed \[[a-z0-9_-]+\]: SQLSTATE\[/i', $entries)) === count($entries), 'It says why once for each request (' . count($entries) . ' entries for ' . count($answers) . (count($entries) === count($answers) ? '' : ': ' . substr(implode(' / ', array_slice($entries, 0, 3)), 0, 500)) . ')');
            }
            $before = pf_size($log);
            $requests = [];
            foreach ($forms as $path => $form) {
                $requests[$path] = [$path, $jars['the owner'], $form + ['csrf_token' => 'none']];
            }
            foreach ($scripts as $path => $kind) {
                $requests[$path . ', asking for JSON'] = [$path, $jars['the owner'], ['csrf_token' => 'none'], ['Accept: application/json']];
            }
            $answers = pf_open($site, $requests);
            $wrong = [];
            foreach ($answers as $name => $answer) {
                $path = (string)strtok($name, '?,');
                $kind = $path !== $name && isset($scripts[$path]) ? $scripts[$path] : ($addresses[$path] ?? 'admin');
                $why = implode('; ', array_filter([pf_wrong($site, $answer, $kind, 503, PF_DATABASE . PF_AFTER_FORM), implode(', ', pf_holds($answer['body'], [PF_TYPED]))]));
                if ($why !== '') {
                    $wrong[$name] = $why;
                }
            }
            pf_report($wrong, $state . ', each of ' . count($answers) . ' forms gets the same, and an Admin one is told to check whether it was saved');
            $logged = pf_log($log, $before);
            bts_check(pf_holds($logged, array_merge(PF_VALUE, [PF_TYPED])) === [], 'The error log holds neither password');
        });
    }
    // A HEAD request, and everyone still signed in once the database is back.
    $after = array_map(static fn(array $jar): int => pf_open($site, [['/admin/', $jar]])[0]['status'], $jars);
    bts_check_same($after, ['a visitor' => 302, 'a commenter' => 403, 'the owner' => 200], 'Once it answers again, the Dashboard answers each of them as before');
}

/** Run $check with $code put into the Admin file $file, where $marker is. $check opens one address at a time (pf_settle()). */
function pf_with_admin_code(string $site, string $file, string $marker, string $code, callable $check): void
{
    $path = bts_site($site)['root'] . '/admin/' . $file;
    $stored = (string)file_get_contents($path);
    bts_expect(substr_count($stored, $marker) === 1, 'The test finds its place in admin/' . $file);
    file_put_contents($path, str_replace($marker, $code . $marker, $stored));
    try {
        $check();
    } finally {
        file_put_contents($path, $stored);
    }
}

/** Any other failure, in an Admin screen: before its page begins, and once a part of it has gone out. */
function pf_check_screens(string $site, string $log): void
{
    $owner = bts_login($site);
    $typed = '(static function (string $typed): void { %s })(\'' . PF_TYPED . '\');';
    $failures = [
        'an error nothing catches' => ['throw new LogicException("detail for the log");', PF_NOTICE, 500, 'request failed [admin-help]: detail for the log in '],
        'an error that stops PHP' => ['eval("function bms_version() {}");', PF_NOTICE, 500, 'Cannot redeclare'],
        'a query the database refuses' => ['bms_db()->query("SELECT 1 FROM " . bms_table("nothing_here"));', PF_DATABASE, 503, 'request failed [admin-help]: SQLSTATE[42S02]'],
        'the database gone meanwhile' => ['try { bms_db()->exec("KILL " . (int)bms_db()->query("SELECT CONNECTION_ID()")->fetchColumn()); } catch (Throwable $e) {} usleep(50000); bms_db()->query("SELECT 1");', PF_DATABASE, 503, 'request failed [admin-help]: SQLSTATE[HY000]'],
        'a warning and then an error' => ['echo $detail_for_the_log; throw new LogicException("detail for the log");', PF_NOTICE, 500, 'request failed [admin-help]: detail for the log in '],
    ];
    foreach ($failures as $label => [$code, $says, $status, $line]) {
        $code = sprintf($typed, $code);
        $before = pf_size($log);
        pf_with_admin_code($site, 'help.php', "bms_admin_header(", $code . ' ', static function () use ($site, $owner, $label, $says, $status): void {
            $answers = [pf_open($site, [['/admin/help.php', $owner]])[0], pf_open($site, [['/admin/help.php', $owner, ['csrf_token' => 'none']]])[0]];
            $why = pf_wrong($site, $answers[0], 'admin', $status, $says);
            bts_check($why === '', 'After ' . $label . ' before its page begins, an Admin screen answers HTTP ' . $status . ' in its place' . ($why === '' ? '' : ' (' . $why . ')'));
            $why = pf_wrong($site, $answers[1], 'admin', $status, $says . PF_AFTER_FORM);
            bts_check($why === '', 'And, after a form, says to check whether the change was saved' . ($why === '' ? '' : ' (' . $why . ')'));
        });
        pf_with_admin_code($site, 'help.php', '<?php bms_admin_footer(); ?>', '<?php ' . $code . ' ?>', static function () use ($site, $owner, $label, $says): void {
            $answer = pf_open($site, [['/admin/help.php', $owner]])[0];
            $text = trim((string)preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($answer['body']), ENT_QUOTES, 'UTF-8')));
            $words = pf_php_words($site, $answer['body']);
            // The last screen it links to is there, so nothing it wrote is lost.
            $whole = str_contains($answer['body'], bts_site($site)['path'] . '/admin/export.php');
            bts_check($whole && str_contains($answer['body'], '<h1>') && str_ends_with($text, $says) && $words === [], 'After ' . $label . ' once a part of the page has gone out, it ends with the notice' . ($words === [] ? '' : ', holding ' . implode(', ', $words)) . ' (HTTP ' . $answer['status'] . ', "' . substr($text, -110) . '")');
        });
        // The header and the menu go out in one piece, so nothing of them has.
        pf_with_admin_code($site, '_layout.php', '    echo \'<nav class="admin-sidebar-nav"', $code . "\n", static function () use ($site, $owner, $label, $says, $status): void {
            $why = pf_wrong($site, pf_open($site, [['/admin/help.php', $owner]])[0], 'admin', $status, $says);
            bts_check($why === '', 'After ' . $label . ' while the menu is written, it answers HTTP ' . $status . ' in the page\'s place too' . ($why === '' ? '' : ' (' . $why . ')'));
        });
        $logged = pf_log($log, $before);
        $entries = pf_entries($logged);
        $warned = $label === 'a warning and then an error';
        bts_check(count(array_filter($entries, static fn(string $entry): bool => str_contains($entry, $line))) === 4 && count($entries) >= 4 && (!$warned || count($entries) === 8), 'The error log names each of the four once' . ($warned ? ', and has PHP\'s warnings' : '') . ' (' . count($entries) . ' entries' . (count($entries) === 4 ? '' : ': ' . substr(implode(' / ', $entries), 0, 500)) . ')');
        bts_check(pf_holds($logged, [PF_TYPED]) === [], 'It doesn\'t hold what a function was given');
    }
    // An editor goes out whole or not at all: a save of half of it would drop
    // what the other half held.
    foreach (['edit.php' => ['harbor', '<?php bms_stream_revision_fields($page); ?>'], 'page-edit.php' => ['about', '<?php bms_stream_revision_fields($page); ?>']] as $editor => [$slug, $marker]) {
        $address = '/admin/' . $editor . '?id=' . (int)(bts_row($site, 'posts', 'slug = ?', [$slug])['id'] ?? 0);
        pf_with_admin_code($site, $editor, $marker, '<?php throw new LogicException("detail for the log"); ?>', static function () use ($site, $owner, $address, $editor): void {
            $answer = pf_open($site, [[$address, $owner]])[0];
            $why = pf_wrong($site, $answer, 'admin', 500, PF_NOTICE);
            bts_check($why === '' && !str_contains($answer['body'], 'id="stream-editor-form"'), 'admin/' . $editor . ' that fails part way answers with the failure page, with no part of the editor' . ($why === '' ? '' : ' (' . $why . ')'));
        });
        bts_check(str_contains(pf_open($site, [[$address, $owner]])[0]['body'], 'id="stream-editor-form"'), 'And opens whole otherwise');
    }
    // What the last screen left for the next page is on the next that goes
    // out: not on one that fails in its header, or, where the host holds
    // the whole page back, after it.
    $left = 'bms_flash("Kept for the next page."); $_SESSION["bms_saved_editor_copies"] = ["bonumark-autosave:/admin/edit.php:post:1"]; ';
    $fail = 'throw new LogicException("detail for the log");';
    foreach (['in its header' => ['_layout.php', '    echo \'<div class="admin-page-title">', '', $fail], 'after it' => ['help.php', '<?php bms_admin_footer(); ?>', 'ob_start(); ', '<?php ' . $fail . ' ?>']] as $where => [$file, $marker, $hold, $code]) {
        pf_with_admin_code($site, 'help.php', 'bms_admin_header(', $hold . $left, static function () use ($site, $owner, $where, $file, $marker, $code): void {
            pf_with_admin_code($site, $file, $marker, $code, static function () use ($site, $owner, $where): void {
                $why = pf_wrong($site, pf_open($site, [['/admin/help.php', $owner]])[0], 'admin', 500, PF_NOTICE);
                bts_check($why === '', 'After an error ' . $where . ', a screen that has not gone out answers HTTP 500 in its place' . ($why === '' ? '' : ' (' . $why . ')'));
            });
        });
        [$next, $later] = array_map(static fn(): string => pf_open($site, [['/admin/help.php', $owner]])[0]['body'], [1, 2]);
        bts_check(str_contains($next, 'Kept for the next page.') && str_contains($next, 'data-saved-editor-copies'), 'The next page has the notice, and names the editor\'s saved copy');
        bts_check(!str_contains($later, 'Kept for the next page.') && !str_contains($later, 'data-saved-editor-copies'), 'And the page after it has neither');
    }
}

/**
 * A config.php that does more than give its settings, and means to: it
 * answers the request itself, or opens an output buffer. The site leaves it
 * to that.
 */
function pf_check_own_answers(string $site, string $log, bool $compressed): void
{
    $stored = (string)file_get_contents(bts_site($site)['root'] . '/_bonumark_stream/config.php');
    $with = static fn(string $code): string => "<?php\n" . $code . "\n" . substr($stored, strlen("<?php\n"));
    $paths = ['/', '/feed.xml', '/sitemap.xml', '/account/', '/admin/login.php', '/install.php', '/manifest.php', '/api/v1/status', '/analytics.php'];
    $paths = array_combine($paths, $paths);
    $wrong = static fn(array $answers, callable $right): array => array_map(static fn(array $answer): string => 'HTTP ' . $answer['status'] . ' ' . substr($answer['body'], 0, 80), array_filter($answers, static fn(array $answer): bool => !$right($answer)));
    $redirect = "header('Location: https://stream.example' . \$_SERVER['REQUEST_URI'], true, 301); exit;";
    $close = "http_response_code(503); echo '<p>Closed '; exit('for an hour.</p>');";
    $before = pf_size($log);
    pf_with_config($site, $with($redirect), null, static function () use ($site, $paths, $wrong): void {
        pf_report($wrong(pf_open($site, $paths), static fn(array $answer): bool => $answer['status'] === 301 && str_starts_with($answer['location'], 'https://stream.example/') && $answer['body'] === ''), 'With a redirect to HTTPS in config.php, each of ' . count($paths) . ' addresses leads there');
    });
    pf_with_config($site, $with($close), null, static function () use ($site, $paths, $wrong): void {
        pf_report($wrong(pf_open($site, $paths), static fn(array $answer): bool => $answer['status'] === 503 && $answer['body'] === '<p>Closed for an hour.</p>'), 'With an answer of its own in config.php, each gives it');
    });
    unset($paths['/analytics.php']);
    $normal = pf_open($site, $paths);
    if (!$compressed) {
        pf_with_config($site, $with("ob_start('ob_gzhandler');"), null, static function () use ($site, $paths, $normal): void {
            $answers = pf_open($site, array_map(static fn(string $path): array => [$path, [], null, ['Accept-Encoding: gzip']], $paths));
            $wrong = [];
            foreach ($answers as $path => $answer) {
                $body = strtolower(bts_header($answer, 'Content-Encoding')) === 'gzip' ? (string)@gzdecode($answer['body']) : 'not compressed';
                if ($answer['status'] !== $normal[$path]['status'] || strlen($body) !== strlen($normal[$path]['body'])) {
                    $wrong[$path] = 'HTTP ' . $answer['status'] . ' ' . substr($body, 0, 80);
                }
            }
            pf_report($wrong, 'With a buffer that compresses in config.php, each of ' . count($paths) . ' addresses answers as before, compressed');
        });
    }
    pf_with_config($site, $with('ob_start(null, 0, 0);'), null, static function () use ($site, $paths, $normal): void {
        $wrong = [];
        foreach (pf_open($site, $paths) as $path => $answer) {
            if ($answer['status'] !== $normal[$path]['status'] || strlen($answer['body']) !== strlen($normal[$path]['body'])) {
                $wrong[$path] = 'HTTP ' . $answer['status'] . ' ' . substr($answer['body'], 0, 80);
            }
        }
        pf_report($wrong, 'With a buffer there that can\'t be ended, each answers as before');
    });
    $logged = pf_log($log, $before);
    bts_check($logged === '', 'Nothing is logged' . ($logged === '' ? '' : ' (' . strlen($logged) . ' bytes: ' . substr($logged, 0, 300) . ')'));

    // Text outside PHP code is left out of each of these too: above the
    // first line, and in a file that is loaded first.
    $part = "return ['Tr0ubKowalski77'];\n";
    $loads = "require __DIR__ . '/private-part.php'; ";
    foreach (['a redirect' => $redirect, 'an answer of its own' => $close] as $name => $code) {
        foreach (['a line above the first' => ["Tr0ubKowalski77\n" . $with($code), null], 'text in a file it loads' => [$with($loads . $code), $part]] + ($name === 'a redirect' ? ['that in a buffer it opens' => [$with('ob_start(); ' . $loads . $code), $part]] : []) as $slip => [$text, $file]) {
            $lines = [];
            pf_with_config($site, $text, $file, static function () use ($site, $log, $paths, $wrong, $name, $slip, &$lines): void {
                $before = pf_size($log);
                $right = $name === 'a redirect' ? [301, ''] : [503, '<p>Closed for an hour.</p>'];
                pf_report($wrong(pf_open($site, $paths), static fn(array $answer): bool => [$answer['status'], $answer['body']] === $right), 'With ' . $name . ' and ' . $slip . ', each gives that answer alone');
                $lines = pf_entries(pf_log($log, $before));
            });
            if ($slip === 'that in a buffer it opens') {
                continue;
            }
            bts_check(count($lines) === count($paths) && count(preg_grep('/: Text outside PHP code was left out in \S+\/config\.php$/', $lines)) === count($lines), 'The error log says so once for each request (' . count($lines) . ' of ' . count($paths) . (count($lines) === count($paths) ? '' : ': ' . substr(implode(' / ', $lines), 0, 300)) . ')');
        }
    }
    // In a buffer the file opens, or in one of two.
    foreach (['one buffer' => "ob_start(); echo 'Tr0ubKowalski77';", 'the lower of two buffers' => "ob_start(); echo 'Tr0ubKowalski77'; ob_start();"] as $name => $code) {
        pf_with_config($site, $with($code), null, static function () use ($site, $paths, $normal, $name): void {
            $answers = pf_open($site, $paths);
            pf_report(array_filter(array_map(static fn(string $path): string => $answers[$path]['status'] === $normal[$path]['status'] && strlen($answers[$path]['body']) === strlen($normal[$path]['body']) ? '' : substr($answers[$path]['body'], 0, 80), $paths)), 'With text in ' . $name . ' it opens, each answers as before');
        });
    }
}

/** Where PHP compresses its answers itself, a failure's says that it is compressed. */
function pf_check_compressed(string $site): void
{
    $config = (string)file_get_contents(bts_site($site)['root'] . '/_bonumark_stream/config.php');
    pf_with_config($site, (string)preg_replace('/\'password\'\s*=>/', '\'password\'', $config), null, static function () use ($site): void {
        foreach (['/admin/' => 'admin', '/admin/autosave.php' => 'admin-error', '/' => 'page'] as $path => $kind) {
            $answer = pf_open($site, [[$path, [], null, ['Accept-Encoding: gzip']]])[0];
            $compressed = strtolower(bts_header($answer, 'Content-Encoding')) === 'gzip';
            $answer['body'] = $compressed ? (string)@gzdecode($answer['body']) : $answer['body'];
            $why = pf_wrong($site, $answer, $kind, 500, PF_CONFIG);
            bts_check($why === '' && $compressed, 'Where PHP compresses its answers, ' . $path . ' says that its answer is compressed' . ($why === '' ? '' : ' (' . $why . ')'));
        }
    });
}

/**
 * With a full disk, the sitemap is whole, and nothing is kept: the file the
 * site writes it to takes nothing, as Linux's /dev/full does.
 */
function pf_check_full_disk(string $site, string $log): void
{
    if (!file_exists('/dev/full')) {
        bts_skip('The sitemap on a full disk', 'this system has no /dev/full');
        return;
    }
    $file = bts_site($site)['root'] . '/_bonumark_stream/app/sitemap.php';
    $folder = bts_site($site)['root'] . '/_bonumark_stream/tmp/sitemap';
    $stored = (string)file_get_contents($file);
    array_map('unlink', glob($folder . '/*') ?: []);
    $expected = (string)bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/sitemap.php';\nbts_out(bms_render_xml_sitemap());");
    file_put_contents($file, str_replace("\$file = @fopen(\$new, 'x+b');", "\$file = touch(\$new) ? fopen('/dev/full', 'r+b') : false;", $stored, $count));
    bts_expect($count === 1, 'The site writes the sitemap where nothing fits');
    $before = pf_size($log);
    try {
        $answer = pf_open($site, ['/sitemap.xml'])[0];
    } finally {
        file_put_contents($file, $stored);
    }
    bts_check($answer['status'] === 200 && $answer['body'] === $expected && str_starts_with($expected, '<?xml') && bts_header($answer, 'Content-Type') === 'application/xml; charset=UTF-8', 'With a full disk, the sitemap is whole and starts as XML does (HTTP ' . $answer['status'] . ', "' . substr($answer['body'], 0, 60) . '")');
    bts_check((glob($folder . '/*') ?: []) === [] && pf_log($log, $before) === '', 'Nothing is kept, and nothing is logged' . (pf_log($log, $before) === '' ? '' : ' (' . substr(pf_log($log, $before), 0, 300) . ')'));
}

/** With each table an ActivityPub address reads away in turn, none says that what it names isn't there, or is gone. */
function pf_check_activitypub_tables(string $site, array $addresses): void
{
    $paths = array_keys(array_filter($addresses, static fn(string $kind): bool => $kind === 'activitypub'));
    $paths = array_combine($paths, $paths);
    $normal = array_map(static fn(array $answer): int => $answer['status'], pf_open($site, $paths));
    $wrong = [];
    foreach (['activitypub_local_actor_lifecycle', 'activitypub_local_objects', 'posts', 'settings', 'users'] as $table) {
        $name = bts_site($site)['prefix'] . $table;
        bts_pdo()->exec("RENAME TABLE `{$name}` TO `{$name}_away`");
        try {
            foreach (pf_open($site, $paths) as $path => $answer) {
                if ($answer['status'] !== $normal[$path] && ($answer['status'] < 500 || preg_match('/^[1-9]/', bts_header($answer, 'Retry-After')) !== 1)) {
                    $wrong[$path . ' without ' . $table] = 'HTTP ' . $answer['status'] . ', not ' . $normal[$path];
                }
            }
        } finally {
            bts_pdo()->exec("RENAME TABLE `{$name}_away` TO `{$name}`");
        }
    }
    bts_check(in_array(200, $normal, true), 'While nothing is wrong, the ActivityPub addresses answer (' . implode(', ', $normal) . ')');
    pf_report($wrong, 'With each table they read away in turn, each answers as it does, or HTTP 503 with Retry-After');
}

$addresses = pf_addresses($source);

// The site turns zend.exception_ignore_args on in the first, and the host
// keeps it off in the other two.
$modes = [
    'display_errors locked on and output_buffering 0' => ['php_admin_flag[display_errors] = on', 'php_admin_value[output_buffering] = 0', 'php_value[zend.exception_ignore_args] = 0'],
    'display_errors locked on and output_buffering 4096' => ['php_admin_flag[display_errors] = on', 'php_admin_value[output_buffering] = 4096', 'php_admin_value[zend.exception_ignore_args] = 0'],
    'display_errors on, which the site turns off' => ['php_flag[display_errors] = on', 'php_admin_value[output_buffering] = 4096', 'php_admin_value[zend.exception_ignore_args] = 0', 'php_admin_flag[zlib.output_compression] = on'],
];
foreach ($modes as $mode => $pool) {
    bts_section('Under PHP-FPM behind Nginx, with ' . $mode, static function () use ($source, $addresses, $pool): void {
        if (bts_fpm_missing('Every address under PHP-FPM', (string)getenv('BMS_PLAIN_FAILURES_TEST_REQUIRE')) !== '') {
            return;
        }
        $site = pf_site($source);
        try {
            bts_fpm_serve($site, $pool, static function (string $log) use ($site, $addresses, $pool): void {
                $wrong = [];
                foreach (pf_open($site, array_combine(array_keys($addresses), array_keys($addresses))) as $path => $answer) {
                    if ($answer['status'] >= 500 || pf_php_words($site, $answer['body']) !== [] || preg_match('#/install\.php#', $answer['location']) === 1) {
                        $wrong[$path] = 'HTTP ' . $answer['status'];
                    }
                }
                pf_report($wrong, 'While nothing is wrong, no address says that something is');
                pf_check_slips($site, $log, $addresses);
                pf_check_database($site, $log, $addresses);
                pf_check_screens($site, $log);
                pf_check_own_answers($site, $log, in_array('php_admin_flag[zlib.output_compression] = on', $pool, true));
                pf_check_activitypub_tables($site, $addresses);
                pf_check_full_disk($site, $log);
                if (in_array('php_admin_flag[zlib.output_compression] = on', $pool, true)) {
                    pf_check_compressed($site);
                }
            }, true);
        } finally {
            bts_site_stop($site);
        }
    });
}

bts_section('The Admin\'s sign-in with the account\'s row held', static function () use ($source): void {
    $errorLog = bts_temp_dir('plain-failures') . '/sign-in.log';
    $site = bts_site_start(['source' => $source, 'php_ini' => ['display_errors=1', 'log_errors=1', 'zend.exception_ignore_args=0', 'opcache.enable=0', 'error_log=' . $errorLog]]);
    // The site waits a second for the row, not the server's own time.
    $database = bts_site($site)['root'] . '/_bonumark_stream/app/database.php';
    file_put_contents($database, str_replace("SET time_zone = '+00:00'", "SET SESSION innodb_lock_wait_timeout = 1, time_zone = '+00:00'", (string)file_get_contents($database), $count));
    bts_expect($count === 1, 'The site waits a second for a row');
    $users = '`' . bts_site($site)['prefix'] . 'users`';
    $said = static fn(array $answer, string $class): string => preg_match('#<div class="' . $class . '[^"]*">(.*?)</div>#s', $answer['body'], $match) === 1 ? trim(html_entity_decode(strip_tags($match[1]), ENT_QUOTES, 'UTF-8')) : 'HTTP ' . $answer['status'] . ' ' . substr(strip_tags($answer['body']), 0, 200);
    $tries = static fn(): int => (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . 'throttle_hits`')->fetchColumn();
    foreach (['/admin/login.php' => 'flash error', '/account.php' => 'account-notice'] as $path => $class) {
        $jar = [];
        $token = bts_token(bts_request($site, $path, $jar)['body'], $path === '/account.php' ? 'login' : '');
        $counted = $tries();
        bts_pdo()->beginTransaction();
        try {
            bts_pdo()->query("SELECT id FROM {$users} WHERE username = 'owner' FOR UPDATE")->fetchAll();
            $answer = bts_request($site, $path, $jar, ['csrf_token' => $token, 'action' => 'login', 'username' => 'owner', 'password' => BTS_OWNER_PASSWORD, 'sign_out_others' => '1', 'remember_me' => '1']);
        } finally {
            bts_pdo()->rollBack();
        }
        bts_check_same($said($answer, $class), PF_NOTICE, 'With Sign out every other device ticked, ' . $path . ' says');
        bts_check($answer['status'] === 200 && pf_php_words($site, $answer['body']) === [] && str_contains($answer['body'], 'name="password"'), 'On the form, which can be sent again (HTTP ' . $answer['status'] . ')');
        bts_check($tries() > $counted, 'The try stays counted');
        $open = bts_request($site, '/admin/', $jar);
        bts_check($open['status'] === 302 && str_contains($open['location'], 'login.php'), 'Nobody is signed in (HTTP ' . $open['status'] . ')');
    }
    $logged = pf_log($errorLog, 0);
    bts_check(str_contains($logged, 'Lock wait timeout') && pf_holds($logged, [substr(BTS_OWNER_PASSWORD, 0, 12), 'Stack trace', '$2y$']) === [], 'The error log says why, and holds no password, no hash and no stack trace');
    // One that fails once the browser is signed in signs it out again.
    $remember = bts_site($site)['root'] . '/_bonumark_stream/app/auth-remember.php';
    file_put_contents($remember, str_replace("function bms_revoke_current_remember_token(): void\n{", "function bms_revoke_current_remember_token(): void\n{\n    bms_db()->query('SELECT 1 FROM nothing_here');", (string)file_get_contents($remember), $count));
    bts_expect($count === 1, 'The last step of a sign-in fails');
    $jar = [];
    $answer = bts_request($site, '/admin/login.php', $jar, ['csrf_token' => bts_token(bts_request($site, '/admin/login.php', $jar)['body']), 'username' => 'owner', 'password' => BTS_OWNER_PASSWORD]);
    bts_check_same($said($answer, 'flash error'), PF_NOTICE, 'Where its last step fails, /admin/login.php says the same');
    $open = bts_request($site, '/admin/', $jar);
    bts_check($open['status'] === 302 && str_contains($open['location'], 'login.php'), 'And nobody is signed in (HTTP ' . $open['status'] . ')');
    bts_site_stop($site);
});

bts_section('The installer, on a site whose config.php can\'t be read', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'php_ini' => ['opcache.enable=0']]);
    $private = bts_site($site)['root'] . '/_bonumark_stream';
    $slips = pf_slips($site);
    $guest = [];
    $open = static function () use ($site, &$guest): array {
        $guest = [];
        return bts_request($site, '/install.php', $guest);
    };
    foreach (['no arrow before the password', 'a comma too many', 'no text at all', 'no <?php', 'an exit'] as $slip) {
        pf_with_config($site, $slips[$slip][0], null, static function () use ($site, $slip, $open, $private): void {
            $answer = $open();
            $why = pf_wrong($site, $answer, 'admin', 500, PF_CONFIG);
            bts_check($why === '' && !str_contains($answer['body'], '<form') && !is_file($private . '/setup-key.php'), 'With ' . $slip . ', it says so, offers no setup and writes no setup key' . ($why === '' ? '' : ' (' . $why . ')'));
        });
    }
    foreach (['no arrow before the password', 'no text at all'] as $slip) {
        rename($private . '/installed.lock', $private . '/installed.lock.away');
        try {
            pf_with_config($site, $slips[$slip][0], null, static function () use ($site, $slip, $open, $private): void {
                $answer = $open();
                bts_check($answer['status'] === 200 && str_contains($answer['body'], 'name="setup_key"') && is_file($private . '/setup-key.php'), 'With ' . $slip . ' and no installed.lock, it asks for the setup key, as on a new site (HTTP ' . $answer['status'] . ')');
                @unlink($private . '/setup-key.php');
                $guest = [];
                foreach (['/', '/admin/'] as $path) {
                    $answer = bts_request($site, $path, $guest);
                    bts_check($answer['status'] === 302 && str_ends_with($answer['location'], '/install.php'), 'And ' . $path . ' leads there (HTTP ' . $answer['status'] . ')');
                }
            });
        } finally {
            rename($private . '/installed.lock.away', $private . '/installed.lock');
        }
    }
    rename($private . '/config.php', $private . '/config.php.away');
    try {
        @unlink($private . '/setup-key.php');
        $answer = $open();
        $why = pf_wrong($site, $answer, 'admin', 500, PF_CONFIG);
        bts_check($why === '' && !str_contains($answer['body'], '<form') && !is_file($private . '/setup-key.php'), 'With config.php gone, it says it can\'t be read and writes no setup key' . ($why === '' ? '' : ' (' . $why . ')'));
        foreach (['/' => 'page', '/feed.xml' => 'text', '/admin/' => 'admin', '/admin/login.php' => 'admin', '/api/v1/status' => 'api'] as $path => $kind) {
            $guest = [];
            $why = pf_wrong($site, bts_request($site, $path, $guest), $kind, 500, PF_CONFIG);
            bts_check($why === '', 'With config.php gone, ' . $path . ' says so too' . ($why === '' ? '' : ' (' . $why . ')'));
        }
        // Without installed.lock, it is a new site.
        rename($private . '/installed.lock', $private . '/installed.lock.away');
        try {
            $answer = $open();
            bts_check($answer['status'] === 200 && str_contains($answer['body'], 'name="setup_key"'), 'Without config.php and installed.lock, it asks for the setup key (HTTP ' . $answer['status'] . ')');
            $guest = [];
            $answer = bts_request($site, '/', $guest);
            bts_check($answer['status'] === 302 && str_ends_with($answer['location'], '/install.php'), 'And Home leads there (HTTP ' . $answer['status'] . ')');
        } finally {
            rename($private . '/installed.lock.away', $private . '/installed.lock');
        }
    } finally {
        rename($private . '/config.php.away', $private . '/config.php');
        @unlink($private . '/setup-key.php');
    }
    $answer = $open();
    bts_check($answer['status'] === 302 && str_ends_with($answer['location'], '/admin/login.php'), 'With nothing wrong, it leads to the sign-in (HTTP ' . $answer['status'] . ')');
    bts_site_stop($site);
});

bts_section('The command-line scripts, on a site whose config.php can\'t be read', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'serve' => false]);
    $root = bts_site($site)['root'];
    $zip = bts_temp_file('release', '.zip');
    file_put_contents($zip, 'not a release');
    $commands = ['run-scheduled-tasks.php' => [], 'run-migrations.php' => ['--check'], 'deployment-check.php' => [], 'deploy-update.php' => ['--check', '--allow-root', $zip]];
    $slips = pf_slips($site);
    // There is no answer to give on the command line.
    $slips['a redirect'] = ["Tr0ubKowalski77\n<?php\nheader('Location: https://stream.example/', true, 301); echo 'Kowalski77'; exit;\n", null];
    $run = static function (string $slip) use ($root, $commands): void {
        foreach ($commands as $script => $arguments) {
            $log = bts_temp_file('command', '.log');
            $result = bts_capture(array_merge([PHP_BINARY, '-d', 'display_errors=1', '-d', 'log_errors=1', '-d', 'error_log=' . $log, '-d', 'zend.exception_ignore_args=0', $root . '/scripts/' . $script], $arguments), null, 60, null, $root);
            $said = $result['stdout'] . $result['stderr'];
            $logged = (string)@file_get_contents($log);
            $right = $result['status'] !== 0 && str_contains($said, '_bonumark_stream/config.php can\'t be read') && preg_match('/config\.php(?: on line \d+)?$/m', $logged) === 1
                && pf_holds($said . $logged, array_merge(PF_VALUE, ['Stack trace', 'Fatal error'])) === [];
            bts_check($right, 'With ' . $slip . ', ' . $script . ' says so and exits with a failure (' . $result['status'] . ($right ? '' : ': ' . substr(trim($said . ' LOG ' . $logged), 0, 500)) . ')');
        }
    };
    foreach (['no arrow before the password', 'a comma too many', 'a $x[ in the salt', 'no text at all', 'no <?php', 'an exit', 'a redirect'] as $slip) {
        pf_with_config($site, $slips[$slip][0], null, static function () use ($run, $slip): void {
            $run($slip);
        });
    }
    rename($root . '/_bonumark_stream/config.php', $root . '/_bonumark_stream/config.php.away');
    try {
        $run('config.php gone');
        // An older site's code takes a missing config.php for a new site, so
        // deploy-update.php says it itself, before it loads that code. One
        // that only says it was loaded stands in for it.
        $code = (string)file_get_contents($root . '/_bonumark_stream/app/database.php');
        file_put_contents($root . '/_bonumark_stream/app/database.php', "<?php\necho \"SITE CODE LOADED\\n\"; exit(0);\n");
        $result = bts_capture([PHP_BINARY, dirname(__DIR__) . '/scripts/deploy-update.php', '--site-root=' . $root, '--allow-root', '--yes', '--confirm-db-backup', $zip], null, 60, null, $root);
        file_put_contents($root . '/_bonumark_stream/app/database.php', $code);
        bts_check($result['status'] === 1 && str_contains($result['stderr'], '_bonumark_stream/config.php can\'t be read') && str_contains($result['stderr'], 'Nothing was changed') && !str_contains($result['stdout'], 'SITE CODE LOADED'),
            'deploy-update.php says config.php is gone before it loads the site\'s code, whatever version the site runs (' . bts_show([$result['status'], trim($result['stdout'] . $result['stderr'])]) . ')');
    } finally {
        rename($root . '/_bonumark_stream/config.php.away', $root . '/_bonumark_stream/config.php');
    }
    bts_site_stop($site);
});

bts_finish('Plain failures HTTP regression test');
