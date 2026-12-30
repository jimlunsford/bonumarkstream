<?php
/**
 * A public page that can't be made: HTTP regression test (Works 76 and 77B).
 *
 * Every public address is opened as it is, and again while the database
 * can't be read: Home, the Stream and its pages, a post, a Page, a search,
 * the feeds, the sitemap, robots.txt, a profile, a post's comments and the
 * account page. The database doesn't answer at all, or only the posts, only
 * the likes or only the comments can't be read. Each address answers one of
 * two ways:
 *
 * - the page as it is when everything can be read, when it needs nothing
 *   that can't be, such as robots.txt without the posts;
 * - HTTP 503 with the notice "The request could not be completed. Try again
 *   or contact the site admin.", a Retry-After header, headers that keep
 *   every cache from storing it, no error text, and one line in the error
 *   log.
 *
 * So no page shows an empty site, says that a post doesn't exist, or lacks
 * its comments or likes without saying so.
 *
 * Any other failure answers HTTP 500 with the same notice and one line in
 * the log. The owner's sign-in outlasts a page that failed, and so does a
 * notice it had to show, such as that a post was saved. A site whose
 * files are ahead of its migrations shows its pages as before, the account
 * page and Edit Profile of someone signed in included.
 *
 * The account page, with each table of the site away in turn, opened by a
 * visitor, from a mailed reset link, by a commenter, on Edit Profile, and by
 * a browser that stays signed in: it is as it always is, or it answers the
 * notice. So a failed read never shows the sign-in page to someone signed
 * in, no comments to someone who wrote some, or a working link as expired.
 * The page that answers a form or a mailed link says what became of it
 * whichever table is away. While the stored Profile can't be read, that page
 * has no Edit Profile form and says why, a save of Edit Profile changes
 * nothing and says so, and so does a Profile export.
 *
 * A database that takes the connection and then says nothing, or stops in the
 * middle of a page, is given up after BMS_DATABASE_ANSWER_SECONDS (Work 93),
 * and the page is the one for a database that doesn't answer. It waits once.
 * An export, an import, a migration and a Profile export wait as long as the
 * database needs, and so does a change it takes long to confirm, whose
 * followers hear of it. scripts/fixtures/database-relay.php stands in for it.
 *
 * The addresses are opened with PHP's display_errors on, which the site
 * turns off for a web request, and again under PHP-FPM behind Nginx with
 * the shipped server block, display_errors locked on and output_buffering
 * 0, where it can't.
 *
 * BMS_PUBLIC_UNAVAILABLE_TEST_SOURCE optionally selects the application
 * tree to test, for example a checkout of an earlier commit.
 * BMS_PUBLIC_UNAVAILABLE_TEST_REQUIRE=1 fails the test when PHP-FPM or
 * Nginx is missing, instead of skipping that part. Requires BMS_DB_HOST,
 * BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and BMS_DB_DANGER_RESET=1. Only
 * random bms_t* tables, and views in their place, are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
require __DIR__ . '/fixtures/fpm-site.php';
require __DIR__ . '/fixtures/database-relay.php';
bts_require_database();

$source = rtrim((string)getenv('BMS_PUBLIC_UNAVAILABLE_TEST_SOURCE') ?: dirname(__DIR__), '/');
const PU_NOTICE = 'The request could not be completed. Try again or contact the site admin.';

/**
 * The public addresses, by the name the log gives each: the path, whether
 * it answers plain text when it fails, and the tables it can't do without.
 */
const PU_ROUTES = [
    'home' => ['/', false, ['posts', 'stream_likes', 'comments']],
    'stream' => ['/stream/', false, ['posts', 'stream_likes', 'comments']],
    'stream, page 2' => ['/stream/page/2/', false, ['posts', 'stream_likes', 'comments']],
    'stream, Load More' => ['/?stream_page=2', false, ['posts', 'stream_likes', 'comments']],
    'stream, a post' => ['/stream/harbor-3/', false, ['posts', 'stream_likes', 'comments']],
    'stream, no such post' => ['/stream/nothing-here/', false, ['posts']],
    'page' => ['/pages/about-the-harbor/', false, ['posts']],
    'page, no such Page' => ['/pages/nothing-here/', false, ['posts']],
    'search' => ['/search/?q=harbor', false, ['posts', 'stream_likes', 'comments']],
    'feed' => ['/feed.xml', true, ['posts']],
    'feed, the Stream\'s' => ['/stream/feed.xml', true, ['posts']],
    'sitemap' => ['/sitemap.xml', true, ['posts']],
    'robots' => ['/robots.txt', true, []],
    'profile' => ['/profile/owner/', false, ['posts']],
    'comments' => ['/comments.php?slug=harbor-3', false, ['posts', 'comments']],
    'account' => ['/account.php', false, ['posts']],
];

/** A site with ten Stream Posts on a page, two pages of them, a Page, a comment and a like. */
function pu_site(string $source, array $options): string
{
    $site = bts_site_start($options + ['source' => $source, 'accounts' => ['reader' => 'commenter', 'walker' => 'commenter']]);
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $reader = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'reader'")->fetchColumn();
        for ($number = 1; $number <= 24; $number++) {
            $slug = 'harbor-' . $number;
            bms_upsert_database_content(['slug' => $slug, 'title' => 'Harbor ' . $number, 'description' => 'The harbor, part ' . $number . '.', 'body' => 'The harbor at dusk, part ' . $number . '.', 'date' => '2026-03-01', 'stream_created_at' => sprintf('2026-03-01 09:%02d:00', $number), 'content_type' => 'stream', 'post_type' => 'stream'], 'published', $slug . '.md', $owner);
        }
        bms_upsert_database_content(['slug' => 'about-the-harbor', 'title' => 'About the harbor', 'description' => 'About.', 'body' => 'The harbor has a lighthouse.', 'date' => '2026-03-01', 'stream_created_at' => '2026-03-01 08:00:00', 'content_type' => 'page', 'post_type' => 'page'], bms_section_for_content('page', 'published'), 'about-the-harbor.md', $owner);
        $post = (int)$pdo->query('SELECT id FROM `' . $prefix . "posts` WHERE slug = 'harbor-3'")->fetchColumn();
        $pdo->prepare('INSERT INTO `' . $prefix . "comments` (post_slug, post_id, user_id, parent_id, body, status, created_at, updated_at, approved_at) VALUES ('harbor-3', ?, ?, NULL, 'A comment about the harbor.', 'approved', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())")->execute([$post, $reader]);
        $pdo->prepare('INSERT INTO `' . $prefix . "stream_likes` (post_id, post_slug, visitor_hash, created_at) VALUES (?, 'harbor-3', ?, UTC_TIMESTAMP())")->execute([$post, str_repeat('a', 64)]);
        bms_set_setting('homepage_mode', 'stream');
        bts_out(true);
        PHP);
    return $site;
}

/** The error log's text so far, from $log. */
function pu_log(string $log): string
{
    clearstatcache();
    return is_file($log) ? (string)file_get_contents($log) : '';
}

/**
 * What the error log got since it held $before bytes, an entry each. PHP's
 * own entry goes on with a stack trace, from PHP 8.5 on also for an error
 * that stops it: those lines are left out.
 */
function pu_logged(string $log, int $before): array
{
    return array_values(array_filter(explode("\n", substr(pu_log($log), $before)), static fn(string $text): bool => trim($text) !== '' && !str_starts_with($text, 'Stack trace') && !str_starts_with($text, '#') && !str_starts_with($text, '  thrown')));
}

/** What an answer gives away of the error behind it, if anything. */
function pu_detail(string $site, string $body): array
{
    $found = [];
    foreach (['Warning:', 'Notice:', 'Deprecated:', 'Fatal error', 'Uncaught', 'Stack trace', 'SQLSTATE', 'PDOException', '.php on line', '.php:', 'bms_t', 'detail for the log', '_gone'] as $text) {
        if (str_contains($body, $text)) {
            $found[] = $text;
        }
    }
    if (str_contains($body, bts_site($site)['root'])) {
        $found[] = 'the site folder';
    }
    return $found;
}

/** Why $answer is not the answer of a page that could not be made, or ''. */
function pu_not_unavailable(string $site, array $answer, int $status, bool $plain): string
{
    $problems = [];
    if ($answer['status'] !== $status) {
        $problems[] = 'HTTP ' . $answer['status'];
    }
    if (!str_contains($answer['body'], PU_NOTICE)) {
        $problems[] = 'no notice';
    }
    $detail = pu_detail($site, $answer['body']);
    if ($detail !== []) {
        $problems[] = 'shows ' . implode(', ', $detail);
    }
    $type = strtolower(bts_header($answer, 'Content-Type'));
    if ($type !== ($plain ? 'text/plain; charset=utf-8' : 'text/html; charset=utf-8')) {
        $problems[] = 'Content-Type ' . $type;
    }
    if (!$plain && (preg_match('/^\s*<!doctype html>\s*<html\b.*<\/html>\s*$/is', $answer['body']) !== 1 || substr_count(strtolower($answer['body']), '<html') !== 1)) {
        $problems[] = 'not one whole page';
    }
    // The theme's own frame around the notice, on the page made without the
    // settings too: without it, the notice sits at the window's edges.
    if (!$plain && preg_match('/<div class="[^"]*stream-site-wrapper[^"]*">\s*<div class="[^"]*stream-site-shell[^"]*">/', $answer['body']) !== 1) {
        $problems[] = 'not laid out as the site\'s pages are';
    }
    if (!str_contains(bts_header($answer, 'Cache-Control'), 'no-store') || str_contains(bts_header($answer, 'Cache-Control'), 'public')) {
        $problems[] = 'Cache-Control ' . bts_header($answer, 'Cache-Control');
    }
    if ((preg_match('/^[1-9][0-9]*$/', bts_header($answer, 'Retry-After')) === 1) !== ($status === 503)) {
        $problems[] = 'Retry-After ' . (bts_header($answer, 'Retry-After') ?: 'missing');
    }
    if (!str_contains(bts_header($answer, 'Content-Security-Policy'), "script-src 'self'")) {
        $problems[] = 'no Content-Security-Policy';
    }
    if ($answer['location'] !== '') {
        $problems[] = 'a redirect';
    }
    return implode('; ', $problems);
}

/** Open an address as a visitor without cookies, or with $jar. */
function pu_open(string $site, string $path, array $jar = []): array
{
    return bts_request($site, $path, $jar);
}

/** A page without what changes from one request to the next: form tokens, and the key of an Edit Profile form. */
function pu_text(string $body): string
{
    return (string)preg_replace('/(name="(?:csrf_token|profile_form_key)" value|data-csrf-token|data-csrf)="[^"]*"/', '$1=""', $body);
}

/** Every address as it is while everything can be read. */
function pu_normal(string $site): array
{
    $normal = [];
    foreach (PU_ROUTES as $name => [$path]) {
        $normal[$name] = pu_open($site, $path);
    }
    return $normal;
}

/**
 * Open every address in the state $state describes, with $unread the tables
 * that can't be read, or null when the database doesn't answer: each gives
 * the notice, or, when it needs none of them, the page it gave in $normal.
 */
function pu_check_addresses(string $site, string $log, array $normal, string $state, ?array $unread): void
{
    foreach (PU_ROUTES as $name => [$path, $plain, $needs]) {
        $before = strlen(pu_log($log));
        $answer = pu_open($site, $path);
        $logged = array_values(array_filter(explode("\n", substr(pu_log($log), $before))));
        if ($unread === null || array_intersect($unread, $needs) !== []) {
            $why = pu_not_unavailable($site, $answer, 503, $plain);
            bts_check($why === '', $state . ', ' . $path . ' answers HTTP 503 with the notice, and no cache keeps it' . ($why === '' ? '' : ' (' . $why . ')'));
            $kind = explode(',', $name)[0];
            bts_check(count($logged) === 1 && str_contains($logged[0], '[public-route-' . $kind . ']: SQLSTATE'), 'The error log keeps it in one line' . (count($logged) === 1 ? '' : ' (' . count($logged) . ' lines' . ($logged === [] ? '' : ': ' . substr(implode(' / ', $logged), 0, 600)) . ')'));
        } else {
            $same = $answer['status'] === $normal[$name]['status'] && pu_text($answer['body']) === pu_text($normal[$name]['body']);
            bts_check($same && $logged === [], $state . ', ' . $path . ' is as it always is: it needs nothing that can\'t be read (HTTP ' . $answer['status'] . ', ' . count($logged) . ' lines logged)');
        }
    }
}

/**
 * Run $check while $table can't be read: a view of a table that is gone
 * stands in its place, so every read of it fails, or, with $missing, the
 * table is away.
 */
function pu_without(string $site, string $table, callable $check, bool $missing = false): void
{
    $name = '`' . bts_site($site)['prefix'] . $table . '`';
    $away = '`' . bts_site($site)['prefix'] . $table . '_away`';
    $gone = '`' . bts_site($site)['prefix'] . $table . '_gone`';
    $pdo = bts_pdo();
    $restore = static function () use ($pdo, $name, $away, $gone, $missing): void {
        if (!$missing) {
            $pdo->exec("DROP VIEW IF EXISTS {$name}");
            $pdo->exec("DROP TABLE IF EXISTS {$gone}");
        }
        $pdo->exec("RENAME TABLE {$away} TO {$name}");
    };
    $pdo->exec("RENAME TABLE {$name} TO {$away}");
    try {
        if (!$missing) {
            $pdo->exec("CREATE TABLE {$gone} LIKE {$away}");
            $pdo->exec("CREATE VIEW {$name} AS SELECT * FROM {$gone}");
            $pdo->exec("DROP TABLE {$gone}");
        }
        $check();
    } finally {
        $restore();
    }
}

/** Run $check while the site's configuration names a database server that doesn't answer. */
function pu_unreachable(string $site, callable $check): void
{
    $config = bts_site($site)['root'] . '/_bonumark_stream/config.php';
    $stored = (string)file_get_contents($config);
    $values = require $config;
    $values['database']['host'] = '127.0.0.1:' . explode(':', bts_free_address())[1];
    file_put_contents($config, "<?php\nreturn " . var_export($values, true) . ";\n");
    try {
        $check();
    } finally {
        file_put_contents($config, $stored);
    }
}

/** Run $check with $code at the start of one of the views the pages are made from. */
function pu_with_view_code(string $site, string $view, string $code, callable $check): void
{
    $file = bts_site($site)['root'] . '/_bonumark_stream/app/views/default/templates/' . $view . '.php';
    $stored = (string)file_get_contents($file);
    file_put_contents($file, "<?php\n" . $code . "\n?>" . $stored);
    try {
        $check();
    } finally {
        file_put_contents($file, $stored);
    }
}

/**
 * Whether PHP itself still runs a script's shutdown functions once the
 * script has run out of memory, tried with a small script of its own. The
 * notice needs that. Some builds of PHP 8.1 end their process there instead,
 * before any code can answer, and the web server answers for them.
 */
function pu_php_survives_out_of_memory(): bool
{
    static $survives = null;
    if ($survives === null) {
        $file = bts_temp_dir('out-of-memory') . '/script.php';
        file_put_contents($file, '<?php register_shutdown_function(static function (): void { echo \'still here\'; }); ini_set(\'memory_limit\', \'8M\'); $text = []; while (true) { $text[] = str_repeat(\'memory\', 20); }');
        $survives = str_contains(bts_capture([PHP_BINARY, '-d', 'display_errors=0', '-d', 'opcache.enable=0', $file])['stdout'], 'still here');
    }
    return $survives;
}

/** Every case, on a site already served. */
function pu_check_site(string $site, string $log): void
{
    $normal = pu_normal($site);
    foreach (PU_ROUTES as $name => [$path]) {
        $expected = str_contains($path, 'nothing-here') ? 404 : 200;
        bts_check($normal[$name]['status'] === $expected && pu_detail($site, $normal[$name]['body']) === [], 'While everything can be read, ' . $path . ' answers HTTP ' . $expected . ' (HTTP ' . $normal[$name]['status'] . ')');
    }
    bts_check(str_contains($normal['home']['body'], 'The harbor at dusk') && str_contains($normal['comments']['body'], 'A comment about the harbor.') && str_contains($normal['feed']['body'], 'harbor-24'), 'Home, the comments and the feed hold what the site has');

    fwrite(STDOUT, "\n-- The database doesn't answer\n");
    pu_unreachable($site, static function () use ($site, $log, $normal): void {
        pu_check_addresses($site, $log, $normal, 'With the database unreachable', null);
        $head = [];
        $answer = bts_request($site, '/', $head, null, ['method' => 'HEAD']);
        bts_check($answer['status'] === 503 && $answer['body'] === '' && bts_header($answer, 'Retry-After') !== '', 'A HEAD request answers HTTP 503 as well (HTTP ' . $answer['status'] . ')');
        $post = [];
        $answer = bts_request($site, '/comments.php', $post, ['slug' => 'harbor-3', 'body' => 'Hello']);
        $why = pu_not_unavailable($site, $answer, 503, false);
        bts_check($why === '', 'A comment sent then answers HTTP 503 with the notice' . ($why === '' ? '' : ' (' . $why . ')'));
    });
    foreach (['posts' => 'the posts', 'stream_likes' => 'the likes', 'comments' => 'the comments'] as $table => $label) {
        fwrite(STDOUT, "\n-- Only {$label} can't be read\n");
        pu_without($site, $table, static fn() => pu_check_addresses($site, $log, $normal, 'With only ' . $label . ' unreadable', [$table]));
    }
    fwrite(STDOUT, "\n-- The posts table is missing\n");
    pu_without($site, 'posts', static fn() => pu_check_addresses($site, $log, $normal, 'With the posts table missing', ['posts']), true);

    fwrite(STDOUT, "\n-- Any other failure\n");
    $failures = [
        'an error nothing catches' => ['throw new RuntimeException(\'detail for the log at \' . __FILE__);', '[public-route-%s]: detail for the log'],
        'a call to a function that isn\'t there' => ['bms_no_such_function_detail_for_the_log();', '[public-route-%s]: Call to undefined function'],
        'an error that stops PHP' => ['eval(\'function bms_version() {}\');', 'Cannot redeclare'],
        'running out of memory' => ['ini_set(\'memory_limit\', (string)(memory_get_usage(true) + 8 * 1048576)); $detail = []; while (true) { $detail[] = str_repeat(\'detail for the log\', 5); }', 'Allowed memory size of'],
    ];
    if (!pu_php_survives_out_of_memory()) {
        unset($failures['running out of memory']);
        bts_skip('A page that runs out of memory', 'this PHP ' . PHP_VERSION . ' ends its process there, in a script without the site\'s code too');
    }
    foreach ($failures as $label => [$code, $line]) {
        // The card on Home and the Stream, a post's and a Page's own view,
        // the search page, and the comments panel.
        foreach (['home' => 'home', 'stream, a post' => 'single', 'page' => 'page', 'search' => 'search', 'comments' => 'comments'] as $name => $view) {
            $path = PU_ROUTES[$name][0];
            pu_with_view_code($site, $view, $code, static function () use ($site, $log, $label, $line, $name, $path): void {
                $before = strlen(pu_log($log));
                $answer = pu_open($site, $path);
                $logged = pu_logged($log, $before);
                $why = pu_not_unavailable($site, $answer, 500, false);
                bts_check($why === '', 'After ' . $label . ', ' . $path . ' answers HTTP 500 with the notice' . ($why === '' ? '' : ' (' . $why . ')'));
                $line = sprintf($line, explode(',', $name)[0]);
                bts_check(count($logged) === 1 && str_contains($logged[0], $line), 'The error log keeps it in one line' . (count($logged) === 1 && str_contains($logged[0], $line) ? '' : ' (' . count($logged) . ' lines: ' . substr(implode(' / ', $logged), 0, 600) . ')'));
            });
        }
    }
    // A config.php that PHP can't run. PHP throws most of these errors, and
    // stops at a comma too many. In the password's cases PHP's own message
    // repeats it, so neither the page nor the site's line in the log has it.
    $config = bts_site($site)['root'] . '/_bonumark_stream/config.php';
    $loaded = dirname($config) . '/private-part.php';
    $stored = (string)file_get_contents($config);
    $loads = '<?php return [\'database\' => require __DIR__ . \'/private-part.php\'];';
    foreach ([
        'a comma missing' => ['/,\n/', "\n"],
        'an unknown name' => ['/=>\s*\'[^\']*\'/', '=> DETAIL_FOR_THE_LOG'],
        'a comma too many' => ['/,\n/', ",,\n"],
        'the password\'s arrow missing' => ['/\'password\'\s*=>\s*\'[^\']*\'/', '\'password\' \'HarborGate7\''],
        'no quotes around the password' => ['/\'password\'\s*=>\s*\'[^\']*\'/', '\'password\' => HarborGate7(1)'],
        'a quote inside the password' => ['/\'password\'\s*=>\s*\'[^\']*\'/', '\'password\' => \'my\'HarborGate7\''],
        'no text at all' => ['/^.*$/Ds', ''],
        'nothing returned' => ['/\breturn\b/', '$settings ='],
        'the password\'s arrow missing in a file it loads' => ['', $loads, '<?php return [\'password\' \'HarborGate7\'];'],
        'no quotes around the password in a file it loads' => ['', $loads, '<?php return [\'password\' => HarborGate7];'],
    ] as $label => $slip) {
        [$pattern, $wrong] = $slip;
        $text = $pattern === '' ? $wrong : (string)preg_replace($pattern, $wrong, $stored, 1, $replaced);
        bts_check($pattern === '' || $replaced === 1, 'The test puts ' . $label . ' in config.php');
        file_put_contents($loaded, $slip[2] ?? '<?php return [];');
        file_put_contents($config, $text);
        try {
            foreach (PU_ROUTES as $name => [$path, $plain]) {
                $before = strlen(pu_log($log));
                $answer = pu_open($site, $path);
                $why = pu_not_unavailable($site, $answer, 500, $plain);
                $logged = pu_logged($log, $before);
                $line = $logged[0] ?? '';
                $kept = !str_contains(substr(pu_log($log), $before) . $answer['body'], 'HarborGate7');
                bts_check($why === '' && count($logged) === 1 && preg_match('/\/(?:config|private-part)\.php on line \d+$/', $line) === 1 && $kept,
                    'With ' . $label . ' in config.php, ' . $path . ' answers HTTP 500 with the notice, and the error log names the file and the line once, without the password'
                    . ($why === '' && count($logged) === 1 && $kept ? '' : ' (' . $why . '; ' . count($logged) . ' entries' . ($kept ? ': ' : ', with the password: ') . substr(implode(' / ', $logged), 0, 400) . ')'));
            }
        } finally {
            file_put_contents($config, $stored);
            unlink($loaded);
        }
    }
    if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
        // Root opens every file, whatever its mode.
        chmod($config, 0);
        try {
            foreach (PU_ROUTES as $name => [$path, $plain]) {
                $why = pu_not_unavailable($site, pu_open($site, $path), 500, $plain);
                bts_check($why === '', 'With a config.php that PHP may not open, ' . $path . ' answers HTTP 500 with the notice' . ($why === '' ? '' : ' (' . $why . ')'));
            }
        } finally {
            chmod($config, 0600);
        }
    }
    // A page whose read failed says so, also when an error stops it after.
    pu_with_view_code($site, 'home', 'try { bms_db()->query(\'SELECT 1 FROM \' . bms_table(\'nothing_here\')); } catch (Throwable $e) { bms_log_lookup_failure(\'nothing_here\', $e); } ' . $failures['an error that stops PHP'][0], static function () use ($site): void {
        $why = pu_not_unavailable($site, pu_open($site, '/'), 503, false);
        bts_check($why === '', 'After a read that failed and an error that stops PHP, / answers HTTP 503 with the notice' . ($why === '' ? '' : ' (' . $why . ')'));
    });
    $after = pu_normal($site);
    $changed = array_keys(array_filter($after, static fn(array $answer, string $name): bool => $answer['status'] !== $normal[$name]['status'] || pu_text($answer['body']) !== pu_text($normal[$name]['body']), ARRAY_FILTER_USE_BOTH));
    bts_check($changed === [], 'Once everything can be read again, every address is as it was' . ($changed === [] ? '' : ' (' . implode('; ', $changed) . ' changed)'));
}

/** The tables of the site, without their prefix. */
function pu_tables(string $site): array
{
    $prefix = bts_site($site)['prefix'];
    return array_map(static fn(string $name): string => substr($name, strlen($prefix)), bts_pdo()->query('SHOW TABLES LIKE ' . bts_pdo()->quote(str_replace('_', '\_', $prefix) . '%'))->fetchAll(PDO::FETCH_COLUMN));
}

/** What an account page says at its top, or, on the notice in its place, under the heading; '' for neither. */
function pu_said(array $answer): string
{
    $text = static fn(string $html): string => trim((string)preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8')));
    if (preg_match('#<div class="account-notice[^"]*">(.*?)</div>#s', $answer['body'], $match) === 1) {
        return $text($match[1]);
    }
    return preg_match('#<h1[^>]*>\s*This page could not be shown\.\s*</h1>\s*(<p.*?</p>)#s', $answer['body'], $match) === 1 ? $text($match[1]) : '';
}

/** The account page and the Profile export while each of $tables is away, on a site already served. */
function pu_check_account(string $site, string $log, array $tables): void
{
    $users = '`' . bts_site($site)['prefix'] . 'users`';
    $profiles = '`' . bts_site($site)['prefix'] . 'user_profiles`';
    $token = str_repeat('c', 64);
    $id = (int)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/auth.php';
        require_once __DIR__ . '/_bonumark_stream/app/registration.php';
        require_once __DIR__ . '/_bonumark_stream/app/password-recovery.php';
        require_once __DIR__ . '/_bonumark_stream/app/profiles.php';
        require_once __DIR__ . '/_bonumark_stream/app/appearance.php';
        $reader = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'reader'")->fetchColumn();
        bms_profile_identity_save($reader, ['headline' => 'Harbor walker', 'about_markdown' => 'I walk the harbor.', 'location' => 'The quay', 'now_text' => 'Walking.', 'interests' => ['Boats']], ['headline']);
        bms_password_recovery_store_token($reader, $arguments['token'], 'reader@example.test');
        bms_set_setting('primary_navigation_enabled', '1');
        bms_save_navigation_items([['label' => 'Home', 'url' => '/'], ['label' => 'About', 'url' => '/pages/about-the-harbor/']]);
        bts_out($reader);
        PHP, ['token' => $token]);
    $reader = bts_login($site, 'reader');
    $owner = bts_login($site);
    $remembered = bts_login($site, 'reader', BTS_OWNER_PASSWORD, ['remember' => true]);
    // Each way to open the page: who, the address, and the cookies.
    $visitor = [];
    $pages = [
        'a visitor' => ['/account.php', &$visitor],
        'a visitor, for a new password' => ['/account.php?action=forgot', &$visitor],
        'a mailed reset link' => ['/account.php?action=reset&token=' . $token, &$visitor],
        'a commenter' => ['/account.php', &$reader],
        'a commenter, on Edit Profile' => ['/account.php?section=profile', &$reader],
        'the owner' => ['/account.php', &$owner],
        'a browser that stays signed in' => ['/account.php', &$remembered],
    ];
    $open = static function (string $who) use ($site, &$pages): array {
        [$path] = $pages[$who];
        $jar = &$pages[$who][1];
        if ($who === 'a browser that stays signed in') {
            // Its session is over: the remembered device signs it in.
            $jar = array_filter($jar, static fn(string $name): bool => $name === 'bms_remember', ARRAY_FILTER_USE_KEY);
        }
        return bts_request($site, $path, $jar);
    };
    $normal = [];
    foreach (array_keys($pages) as $who) {
        $normal[$who] = $open($who);
    }
    $holds = ['a visitor' => 'name="password"', 'a mailed reset link' => 'Reset your password', 'a commenter' => 'A comment about the harbor.', 'a commenter, on Edit Profile' => 'value="Harbor walker"', 'the owner' => 'My stream posts', 'a browser that stays signed in' => 'Signed in as @reader.'];
    $missing = array_keys(array_filter($holds, static fn(string $text, string $who): bool => $normal[$who]['status'] !== 200 || !str_contains($normal[$who]['body'], $text), ARRAY_FILTER_USE_BOTH));
    bts_check($missing === [], 'While everything can be read, each account page holds what it should' . ($missing === [] ? '' : ' (not for ' . implode('; ', $missing) . ')'));

    // The mailed link is another account's: opening it changes that account.
    $mailed = str_repeat('d', 64);
    $waiting = static fn() => bts_pdo()->exec("UPDATE {$users} SET pending_email = 'walker-2@example.test', pending_email_token_hash = '" . hash('sha256', $mailed) . "', pending_email_expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR) WHERE username = 'walker'");
    $post = static function (array &$jar, array $fields) use ($site): array {
        return bts_request($site, '/account.php?section=' . ($fields['section'] ?? ''), $jar, array_diff_key($fields, ['section' => '']));
    };
    $none = 'No email change is waiting for confirmation.';
    $forms = bts_form_fields($normal['a commenter']['body'], 'value="password"');
    $refused = $wrong = $unsaid = [];
    foreach ($tables as $table) {
        // What an earlier form leads to is opened once the table is away.
        // Without the settings or the posts the site opens nothing, and the
        // page says it once it opens again.
        $carried = $post($reader, ['csrf_token' => $forms['csrf_token'], 'action' => 'cancel_email_change']);
        pu_without($site, $table, static function () use ($site, $table, $open, $none, $carried, &$unsaid, &$later): void {
            $answer = $open('a commenter');
            $later = pu_said($answer) === PU_NOTICE && in_array($table, ['posts', 'settings'], true);
            if ($carried['status'] !== 302 || (!$later && !str_starts_with(pu_said($answer), $none)) || pu_detail($site, $answer['body']) !== []) {
                $unsaid[] = $table . ', the page a form led to: HTTP ' . $answer['status'] . ' "' . pu_said($answer) . '"';
            }
        }, true);
        $answer = $open('a commenter');
        if (pu_said($answer) !== ($later ? $none : '')) {
            $unsaid[] = $table . ', the page a form led to, opened again: "' . pu_said($answer) . '"';
        }
        pu_without($site, $table, static function () use ($site, $log, $table, &$pages, &$reader, $open, $normal, $forms, $post, $none, &$refused, &$wrong, &$unsaid): void {
            foreach (array_keys($pages) as $who) {
                $before = strlen(pu_log($log));
                $answer = $open($who);
                if ($answer['status'] === $normal[$who]['status'] && pu_text($answer['body']) === pu_text($normal[$who]['body'])) {
                    continue;
                }
                $refused[$who][] = $table;
                $why = pu_not_unavailable($site, $answer, 503, false);
                $logged = pu_logged($log, $before);
                if ($why !== '' || count($logged) !== 1) {
                    $wrong[] = $who . ' without ' . $table . ': ' . ($why ?: count($logged) . ' lines logged');
                }
            }
            $answer = $post($reader, ['csrf_token' => $forms['csrf_token'], 'action' => 'cancel_email_change']);
            if ($answer['status'] === 302) {
                $answer = $open('a commenter');
            }
            if (!in_array(pu_said($answer), [$none, PU_NOTICE], true) || pu_detail($site, $answer['body']) !== []) {
                $unsaid[] = $table . ', a form: HTTP ' . $answer['status'] . ' "' . pu_said($answer) . '"';
            }
        }, true);
        $waiting();
        pu_without($site, $table, static function () use ($site, $table, $mailed, &$unsaid): void {
            $answer = pu_open($site, '/account.php?action=confirm_email&token=' . $mailed);
            if (!in_array(pu_said($answer), ['Email address confirmed. Your account now uses the new address.', PU_NOTICE], true) || pu_detail($site, $answer['body']) !== []) {
                $unsaid[] = $table . ', a mailed link: HTTP ' . $answer['status'] . ' "' . pu_said($answer) . '"';
            }
        }, true);
    }
    bts_check($wrong === [], 'With each table away in turn, the account page is as it always is, or answers HTTP 503 with the notice and one line in the log' . ($wrong === [] ? '' : ' (' . substr(implode('; ', $wrong), 0, 900) . ')'));
    $needs = ['a visitor' => ['posts', 'settings', 'users'], 'a visitor, for a new password' => ['posts', 'settings', 'users'], 'a mailed reset link' => ['password_reset_tokens', 'posts', 'settings', 'users'],
        'a commenter' => ['comments', 'posts', 'settings', 'users'], 'a commenter, on Edit Profile' => ['posts', 'settings', 'user_profiles', 'users'], 'the owner' => ['comments', 'posts', 'settings', 'users'],
        'a browser that stays signed in' => ['comments', 'posts', 'remember_tokens', 'settings', 'users']];
    foreach ($refused as &$needed) {
        sort($needed);
    }
    unset($needed);
    bts_check_same(array_replace(array_fill_keys(array_keys($needs), []), $refused), $needs, 'The tables each way to open it can\'t do without');
    bts_check($unsaid === [], 'A page that answers a form or a mailed link says what became of it, whichever table is away' . ($unsaid === [] ? '' : ' (' . substr(implode('; ', $unsaid), 0, 1200) . ')'));
    bts_check(pu_text($open('a browser that stays signed in')['body']) === pu_text($normal['a browser that stays signed in']['body']) && pu_text($open('a commenter')['body']) === pu_text($normal['a commenter']['body']), 'Afterwards both browsers are still signed in');

    // Edit Profile, opened before the stored Profile can't be read.
    $stored = static fn(): array => [bts_pdo()->query("SELECT * FROM {$profiles} WHERE user_id = {$id}")->fetch(PDO::FETCH_ASSOC), bts_pdo()->query("SELECT display_name, bio, website, profile_visibility FROM {$users} WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC)];
    $before = $stored();
    $form = bts_form_fields($normal['a commenter, on Edit Profile']['body'], 'name="headline"');
    pu_without($site, 'user_profiles', static function () use ($site, $post, &$reader, $form, $open): void {
        $answer = $post($reader, ['section' => 'profile', 'display_name' => 'Another name', 'headline' => 'Another headline'] + $form);
        bts_check_same(pu_said($answer), 'Your Profile can\'t be read right now, so nothing was changed. Try again in a few minutes.', 'A save of Edit Profile while the stored Profile can\'t be read says');
        $shown = $answer['status'] === 200 && str_contains($answer['body'], 'name="headline"') ? bts_form_fields($answer['body'], 'name="headline"') : [];
        bts_check_same([$shown['display_name'] ?? '', $shown['headline'] ?? '', pu_detail($site, $answer['body'])], ['Another name', 'Another headline', []], 'Its page keeps what was typed, to be sent again');
        $answer = bts_request($site, '/profile-export.php', $reader, ['csrf_token' => $form['csrf_token']]);
        bts_check($answer['status'] === 302, 'A Profile export then leads back to Edit Profile (HTTP ' . $answer['status'] . ')');
        $answer = $open('a commenter, on Edit Profile');
        bts_check_same(pu_said($answer), 'Your Profile can\'t be read right now, so it was not exported. Try again in a few minutes.', 'Which says');
        bts_check($answer['status'] === 200 && !str_contains($answer['body'], 'name="headline"') && pu_detail($site, $answer['body']) === [], 'And has no Edit Profile form either (HTTP ' . $answer['status'] . ')');
    }, true);
    bts_check($stored() === $before, 'Nothing of the Profile changed');

    // The export with each table away. An account can make ten in an hour,
    // and here it makes one for each table.
    $wrong = [];
    foreach ($tables as $table) {
        bts_run($site, "\$pdo->exec('DELETE FROM `' . \$prefix . \"throttle_hits` WHERE bucket = 'profile_export'\"); bts_out(true);");
        pu_without($site, $table, static function () use ($site, $table, &$reader, $form, &$wrong): void {
            $answer = bts_request($site, '/profile-export.php', $reader, ['csrf_token' => $form['csrf_token']]);
            $expected = match ($table) {
                'posts', 'settings', 'users' => pu_not_unavailable($site, $answer, 503, false),
                'user_profiles' => $answer['status'] === 302 ? '' : 'HTTP ' . $answer['status'],
                default => $answer['status'] === 200 && str_starts_with($answer['body'], 'PK') ? '' : 'HTTP ' . $answer['status'],
            };
            if ($expected !== '') {
                $wrong[] = $table . ': ' . $expected;
            }
        }, true);
    }
    // The page that says why the last one wasn't made.
    $open('a commenter, on Edit Profile');
    bts_check($wrong === [], 'With each table away in turn, a Profile export downloads, or answers HTTP 503 with the notice, or leads back to Edit Profile' . ($wrong === [] ? '' : ' (' . substr(implode('; ', $wrong), 0, 900) . ')'));
    $guest = [];
    $answer = bts_request($site, '/profile-export.php', $guest, ['csrf_token' => 'none']);
    bts_check($answer['status'] === 302 && str_ends_with($answer['location'], '/account.php'), 'A visitor who asks for one is led to the account page (HTTP ' . $answer['status'] . ')');
}

// The cases change files the site runs, so nothing keeps them compiled.
$errorLog = bts_temp_dir('public-unavailable') . '/php-errors.log';
$site = pu_site($source, ['php_ini' => ['display_errors=1', 'error_reporting=-1', 'html_errors=0', 'log_errors=1', 'opcache.enable=0', 'error_log=' . $errorLog]]);

bts_section('While the database can\'t be read, every public address says so', static function () use ($site, $errorLog): void {
    pu_check_site($site, $errorLog);
});

bts_section('The owner stays signed in', static function () use ($site): void {
    $owner = bts_login($site);
    $remembered = bts_login($site, 'owner', BTS_OWNER_PASSWORD, ['remember' => true]);
    $open = static function (string $state, bool $unread) use ($site, &$owner, &$remembered): void {
        foreach (['/', '/stream/harbor-3/', '/account.php'] as $path) {
            $answer = bts_request($site, $path, $owner);
            bts_check(!$unread || $answer['status'] === 503, $state . ', the owner opens ' . $path . ' (HTTP ' . $answer['status'] . ')');
            bts_request($site, $path, $remembered);
        }
    };
    pu_unreachable($site, static fn() => $open('With the database unreachable', true));
    foreach (['posts', 'users'] as $table) {
        pu_without($site, $table, static fn() => $open('With the ' . $table . ' unreadable', true));
    }
    bts_check(bts_request($site, '/admin/', $owner)['status'] === 200, 'Afterwards the owner\'s browser is still signed in');
    bts_check(bts_request($site, '/admin/', $remembered)['status'] === 200, 'So is a browser that stays signed in');
});

bts_section('A notice waits for a page that can be shown', static function () use ($site): void {
    $owner = bts_login($site);
    // What was shared stays in the composer after that, until it is discarded.
    $waits = static function (string $failure, string $path, string $message, callable $fail, bool $stays = false) use ($site, &$owner): void {
        $status = 0;
        $fail(static function () use ($site, $path, &$owner, &$status): void {
            foreach ([1, 2] as $try) {
                $status = bts_request($site, $path, $owner)['status'];
            }
        });
        $next = bts_request($site, $path, $owner);
        $later = bts_request($site, $path, $owner);
        bts_check($status >= 500 && $next['status'] === 200 && substr_count($next['body'], $message) === 1, 'When ' . $path . ' fails twice, ' . $failure . ', the next page has the notice, once (HTTP ' . $status . ', then ' . substr_count($next['body'], $message) . ' times)');
        bts_check(substr_count($later['body'], $message) === ($stays ? 1 : 0), 'And the page after it ' . ($stays ? 'has it too' : 'does not'));
        if ($stays) {
            bts_request($site, '/admin/quick-post.php', $owner, bts_form_fields($later['body'], 'name="composer_discard"'));
            bts_check(!str_contains(bts_request($site, $path, $owner)['body'], $message), 'Until it is discarded');
        }
    };
    $post = static function (int $number) use ($site, &$owner): void {
        $form = bts_request($site, '/admin/stream-composer.php', $owner)['body'];
        $key = preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $form, $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
        bts_request($site, '/admin/quick-post.php', $owner, ['stream_body' => 'Post ' . $number . ' of the harbor.', 'csrf_token' => bts_token($form), 'composer_request_key' => $key, 'stream_submit_action' => 'publish', 'location_control_present' => '1', 'return_to' => '/']);
    };
    $post(1);
    $waits('because the likes can\'t be read', '/', 'Posted to the stream.', static fn(callable $open) => pu_without($site, 'stream_likes', $open));
    $post(2);
    $waits('at its end', '/', 'Posted to the stream.', static fn(callable $open) => pu_with_view_code($site, 'footer', 'throw new LogicException("detail for the log");', $open));
    $post(3);
    $waits('by an error that stops PHP', '/', 'Posted to the stream.', static fn(callable $open) => pu_with_view_code($site, 'footer', 'eval("function bms_version() {}");', $open));
    $id = (int)bts_row($site, 'posts', "slug = 'harbor-3'")['id'];
    bts_request($site, '/admin/pin.php', $owner, ['csrf_token' => bts_token(bts_request($site, '/admin/content.php', $owner)['body']), 'post_id' => (string)$id, 'action' => 'pin', 'return_to' => '/stream/harbor-3/']);
    $waits('because the likes can\'t be read', '/stream/harbor-3/', 'inned', static fn(callable $open) => pu_without($site, 'stream_likes', $open));
    // So does text shared from a phone, which the composer takes while Home
    // is still being made.
    bts_run($site, "bms_set_setting('pwa_enabled', '1');\nbms_set_setting('pwa_share_target_enabled', '1');\nbts_out(true);");
    $share = static function (bool $signedOut, string $words) use ($site, &$owner): void {
        $form = ['title' => '', 'text' => $words, 'url' => ''];
        if (!$signedOut) {
            bts_request($site, '/admin/share-target.php', $owner, $form);
            return;
        }
        $phone = [];
        $login = bts_request($site, '/admin/share-target.php', $phone, $form)['location'];
        parse_str((string)parse_url($login, PHP_URL_QUERY), $query);
        $signedIn = bts_sign_in($site, 'owner', BTS_OWNER_PASSWORD, ['path' => '/admin/login.php?return_to=' . rawurlencode((string)($query['return_to'] ?? ''))]);
        $owner = $signedIn['cookies'];
        bts_request($site, $signedIn['response']['location'], $owner);
    };
    $waits('at its end, after a share', '/?bms-shared=1', 'Kowalski shared words one', static function (callable $open) use ($site, $share): void {
        $share(false, 'Kowalski shared words one');
        pu_with_view_code($site, 'footer', 'throw new LogicException("detail for the log");', $open);
    }, true);
    $waits('by an error that stops PHP, after a share', '/?bms-shared=1', 'Kowalski shared words two', static function (callable $open) use ($site, $share): void {
        $share(false, 'Kowalski shared words two');
        pu_with_view_code($site, 'footer', 'eval("function bms_version() {}");', $open);
    }, true);
    $waits('after a share sent while signed out', '/?bms-shared=1', 'This text came from a share sent while signed out.', static function (callable $open) use ($site, $share): void {
        $share(true, 'Kowalski shared words three');
        pu_with_view_code($site, 'footer', 'throw new LogicException("detail for the log");', $open);
    }, true);
    bts_run($site, "bms_set_setting('pwa_share_target_enabled', '0');\nbms_set_setting('pwa_enabled', '0');\nbts_out(true);");
    // The sections below compare the site's pages with what they were.
    $prefix = bts_site($site)['prefix'];
    bts_pdo()->exec("UPDATE `{$prefix}posts` SET is_pinned = 0, pinned_at = NULL WHERE id = {$id}");
    bts_pdo()->exec("DELETE FROM `{$prefix}posts` WHERE content_body LIKE '%Post _ of the harbor.%'");
});

bts_section('The account page and the Profile export, with each table away in turn', static function () use ($site, $errorLog): void {
    pu_check_account($site, $errorLog, pu_tables($site));
});

bts_section('A site whose files are ahead of its migrations shows its pages', static function () use ($site, $errorLog): void {
    // What the migrations a public page meets first added, taken away again
    // with their names in the list of the ones that have run.
    $prefix = bts_site($site)['prefix'];
    $pdo = bts_pdo();
    $normal = pu_normal($site);
    $reader = bts_login($site, 'reader');
    $pdo->exec("RENAME TABLE `{$prefix}user_profiles` TO `{$prefix}user_profiles_away`");
    $pdo->exec("RENAME TABLE `{$prefix}throttle_hits` TO `{$prefix}throttle_hits_away`");
    $pdo->exec("ALTER TABLE `{$prefix}posts` DROP KEY stream_order, DROP KEY stream_order_all, DROP COLUMN sort_time, DROP COLUMN sort_file, DROP COLUMN sort_tie, DROP COLUMN in_sitemap, DROP COLUMN federation_withheld");
    $pdo->exec("ALTER TABLE `{$prefix}media` DROP KEY api_token_id, DROP COLUMN api_token_id");
    $pdo->exec("DELETE FROM `{$prefix}migrations` WHERE migration REGEXP '^(0015|0030|0033|0039|0043)_'");
    $pending = bts_run($site, 'bts_out(count(bms_pending_migration_names()));');
    bts_check($pending >= 5, $pending . ' migrations are waiting to run');
    foreach (PU_ROUTES as $name => [$path]) {
        $answer = pu_open($site, $path);
        $kept = $answer['status'] === $normal[$name]['status'] && !str_contains($answer['body'], PU_NOTICE)
            && substr_count($answer['body'], 'arbor') === substr_count($normal[$name]['body'], 'arbor');
        bts_check($kept, $path . ' shows what it did (HTTP ' . $answer['status'] . ')');
    }
    foreach (['/account.php' => 'A comment about the harbor.', '/account.php?section=profile' => 'name="headline"'] as $path => $text) {
        $answer = bts_request($site, $path, $reader);
        bts_check($answer['status'] === 200 && str_contains($answer['body'], $text) && pu_said($answer) === '', 'For a commenter signed in, so does ' . $path . ' (HTTP ' . $answer['status'] . ')');
    }
});
bts_site_stop($site);

bts_section('A database that takes the connection and says nothing', static function () use ($source): void {
    $errorLog = bts_temp_dir('public-silent') . '/php-errors.log';
    $site = pu_site($source, ['php_ini' => ['display_errors=1', 'error_reporting=-1', 'html_errors=0', 'log_errors=1', 'opcache.enable=0', 'error_log=' . $errorLog]]);
    $root = bts_site($site)['root'];
    $prefix = bts_site($site)['prefix'];
    // One second in place of thirty.
    $file = $root . '/_bonumark_stream/app/database.php';
    file_put_contents($file, preg_replace('/^const BMS_DATABASE_ANSWER_SECONDS = 30;$/m', 'const BMS_DATABASE_ANSWER_SECONDS = 1;', (string)file_get_contents($file)));
    $relay = bts_relay_start($site);
    $owner = bts_login($site);
    $reader = bts_login($site, 'reader');
    $normal = pu_normal($site);
    $relay['connections']();
    $ask = static function (string $path, array &$jar, ?array $form = null) use ($site, $relay): array {
        try {
            $answer = bts_request($site, $path, $jar, $form, ['timeout' => 12]);
        } catch (RuntimeException) {
            $answer = ['status' => 0, 'body' => '', 'headers' => [], 'location' => ''];
        }
        return $answer + ['tries' => $relay['connections']()];
    };

    $relay['say']('silent');
    $guest = [];
    bts_expect($ask('/', $guest)['status'] === 503, 'Home doesn\'t wait for it any longer than that');
    foreach (PU_ROUTES as $name => [$path, $plain]) {
        $guest = [];
        $before = strlen(pu_log($errorLog));
        $answer = $ask($path, $guest);
        $logged = pu_logged($errorLog, $before);
        $why = pu_not_unavailable($site, $answer, 503, $plain);
        bts_check($why === '' && $answer['tries'] === 1 && count($logged) === 1, $path . ' tries it once, and answers HTTP 503 with the notice and one line in the log (' . bts_show([$why, $answer['tries'], count($logged)]) . ')');
    }
    foreach (['/admin/', '/admin/content.php', '/admin/upgrade.php', '/admin/export.php', '/admin/login.php'] as $path) {
        $answer = $ask($path, $owner);
        bts_check($answer['status'] === 503 && $answer['tries'] === 1 && str_contains(html_entity_decode($answer['body'], ENT_QUOTES), 'The site\'s database can\'t be read.'), $path . ' tries it once too, and says that the database can\'t be read (' . bts_show([$answer['status'], $answer['tries']]) . ')');
    }
    $guest = [];
    $answer = $ask('/api/v1/status', $guest);
    bts_check($answer['status'] === 503 && $answer['tries'] === 1 && is_array(json_decode($answer['body'], true)), 'So does the Remote API, in JSON (' . bts_show([$answer['status'], $answer['tries'], $answer['body']]) . ')');
    $relay['say']('');
    bts_check(bts_request($site, '/admin/', $owner)['status'] === 200, 'Once it answers again, the owner is still signed in');

    // It stops at one statement of a page.
    $relay['connections']();
    $relay['say']('hold 6 ' . $prefix . 'comments');
    $guest = [];
    $answer = $ask('/stream/harbor-3/', $guest);
    bts_check(pu_not_unavailable($site, $answer, 503, false) === '' && $answer['tries'] === 1, 'A post whose comments don\'t come is a page that can\'t be made (' . bts_show([$answer['status'], $answer['tries']]) . ')');
    $answer = $ask('/admin/comments.php', $owner);
    bts_check($answer['status'] === 503 && $answer['tries'] === 1, 'Comments in the Admin says so as well (' . bts_show([$answer['status'], $answer['tries']]) . ')');

    // What takes long is waited for.
    $slow = static function (string $text) use ($relay): void {
        $relay['say']('hold 2 ' . $text);
    };
    $form = bts_form_fields(bts_request($site, '/admin/export.php', $owner)['body'], 'name="export_kind" value="database"');
    $slow($prefix . 'comments');
    $answer = $ask('/admin/export.php', $owner, $form);
    for ($step = 0; $step < 9 && $answer['status'] === 302; $step++) {
        $page = $ask('/admin/export.php', $owner);
        if (!str_contains($page['body'], 'value="continue"')) {
            break;
        }
        $answer = $ask('/admin/export.php', $owner, bts_form_fields($page['body'], 'value="continue"'));
    }
    $zip = bts_temp_file('export', '.zip');
    file_put_contents($zip, $answer['body']);
    $archive = new ZipArchive();
    $dump = $archive->open($zip) === true ? (string)$archive->getFromName((string)current(array_filter(array_map(static fn(int $index): string => (string)$archive->getNameIndex($index), range(0, max(0, $archive->numFiles - 1))), static fn(string $name): bool => str_ends_with($name, '.sql')))) : '';
    bts_check($answer['status'] === 200 && str_contains($dump, 'A comment about the harbor.'), 'A Database export waits for each table, and holds the comments (' . bts_show([$answer['status'], strlen($dump), pu_said($answer)]) . ')');
    $relay['say']('');
    $form = bts_form_fields(bts_request($site, '/admin/import.php', $owner)['body'], 'name="import_file"');
    $slow($prefix . 'import_');
    try {
        $answer = bts_request($site, '/admin/import.php', $owner, $form, ['files' => ['import_file' => ['slow.md', 'text/markdown', "---\ntitle: Slow\n---\n\nA slow import.\n"]], 'timeout' => 90]);
    } catch (RuntimeException) {
        $answer = ['status' => 0, 'body' => ''];
    }
    $relay['say']('');
    bts_check($answer['status'] === 200 && str_contains(bts_request($site, '/admin/import.php', $owner)['body'], 'A slow import.'), 'So does an import, whose preview is made (HTTP ' . $answer['status'] . ')');
    is_dir($root . '/_bonumark_stream/content/drafts') || mkdir($root . '/_bonumark_stream/content/drafts', 0755, true);
    file_put_contents($root . '/_bonumark_stream/content/drafts/slow-file.md', "---\ntitle: Slow file\nslug: slow-file\nstatus: draft\n---\n\nA slow file.\n");
    $form = bts_form_fields(bts_request($site, '/admin/import-markdown.php', $owner)['body'], 'type="submit"');
    $slow('INSERT INTO ' . $prefix . 'posts');
    $answer = $ask('/admin/import-markdown.php', $owner, $form);
    $relay['say']('');
    bts_check($answer['status'] < 400 && (int)bts_row($site, 'posts', 'slug = ?', ['slow-file'])['id'] > 0, 'So does an import from Markdown Folders (HTTP ' . $answer['status'] . ')');
    $form = bts_form_fields(bts_request($site, '/account.php?section=profile', $reader)['body'], 'profile-export.php');
    $slow($prefix . 'comments');
    $answer = $ask('/profile-export.php', $reader, $form);
    bts_check($answer['status'] === 200 && str_starts_with($answer['body'], 'PK'), 'So does a Profile export (' . bts_show([$answer['status'], pu_said($answer)]) . ')');
    // A migration the first Admin page after an upgrade finishes.
    bts_pdo()->exec("DELETE FROM `{$prefix}migrations` WHERE migration = '0033_posts_stream_order_fill.php'");
    $slow('SELECT GET_LOCK(');
    $answer = $ask('/admin/', $owner);
    $relay['say']('');
    bts_check($answer['status'] === 200 && bts_run($site, 'bts_out(bms_pending_migration_names());') === [], 'So does a migration (' . bts_show([$answer['status'], $answer['tries']]) . ')');

    // A change the database takes long to confirm is made whole: what comes after it, such as telling followers, is as well.
    bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/activitypub.php';
        foreach (['base_url' => 'https://stream.example', 'activitypub_enabled' => '1', 'activitypub_paused' => '0', 'activitypub_delivery_suspended' => '1'] as $key => $value) { bms_set_setting($key, $value); }
        bms_activitypub_create_signing_key();
        bts_out(true);
        PHP);
    $compose = static function (string $text, string $action, array $more = []) use ($site, &$owner): array {
        $form = bts_form_fields(bts_request($site, '/admin/stream-composer.php', $owner)['body'], 'name="stream_body"');
        bts_request($site, '/admin/quick-post.php', $owner, array_replace($form, ['stream_body' => $text, 'stream_submit_action' => $action], $more));
        return bts_row($site, 'posts', "post_type = 'stream'", [], 'id DESC');
    };
    // A database at its limit of connections takes no second one. What asks for one, to wait longer, goes on with the one it has.
    $relay['connections']();
    $relay['say']('take 2');
    $post = $compose('Made on the connection that is there.', 'publish');
    $relay['say']('');
    bts_check_same([trim((string)($post['content_body'] ?? '')), $post['status'] ?? '', $relay['connections']()], ['Made on the connection that is there.', 'published', 3], 'Where the database takes no other connection, a change is made on the one that is there: the post, and how often the composer and Post tried to connect');
    $out = (int)bts_pdo()->query("SELECT COUNT(*) FROM `{$prefix}posts` WHERE post_type = 'stream' AND status = 'published'")->fetchColumn();
    foreach (['markdown' => '#^markdown/posts/published/[^/]+\.md$#', 'static' => '#^static/stream/(?!page/)[^/]+/index\.html$#'] as $kind => $pattern) {
        $form = bts_form_fields(bts_request($site, '/admin/export.php', $owner)['body'], 'name="export_kind" value="' . $kind . '"');
        for ($step = 0; $step < 9; $step++) {
            $relay['say']('take 1');
            $answer = bts_request($site, '/admin/export.php', $owner, $form, ['timeout' => 90]);
            $relay['say']('');
            $page = bts_request($site, '/admin/export.php', $owner)['body'];
            if ($answer['status'] !== 302 || !str_contains($page, 'value="continue"')) {
                break;
            }
            $form = bts_form_fields($page, 'value="continue"');
        }
        $zip = bts_temp_file('export', '.zip');
        file_put_contents($zip, $answer['body']);
        $archive = new ZipArchive();
        $names = [];
        if (str_starts_with($answer['body'], 'PK') && $archive->open($zip) === true) {
            for ($index = 0; $index < $archive->numFiles; $index++) {
                $names[] = (string)$archive->getNameIndex($index);
            }
            $archive->close();
        }
        bts_check_same(count(preg_grep($pattern, $names)), $out, 'So is an export (' . $kind . '), which holds each of the ' . $out . ' posts that are out:');
    }
    file_put_contents($root . '/_bonumark_stream/content/drafts/full-house.md', "---\ntitle: Full house\nslug: full-house\nstatus: draft\n---\n\nA file for a busy day.\n");
    $form = bts_form_fields(bts_request($site, '/admin/import-markdown.php', $owner)['body'], 'type="submit"');
    $relay['say']('take 1');
    bts_request($site, '/admin/import-markdown.php', $owner, $form);
    $relay['say']('');
    bts_check((int)(bts_row($site, 'posts', 'slug = ?', ['full-house'])['id'] ?? 0) > 0, 'So is an import from Markdown Folders');
    $form = bts_form_fields(bts_request($site, '/account.php?section=profile', $reader)['body'], 'profile-export.php');
    $relay['say']('take 1');
    $answer = bts_request($site, '/profile-export.php', $reader, $form);
    $relay['say']('');
    bts_check($answer['status'] === 200 && str_starts_with($answer['body'], 'PK'), 'So is a Profile export (HTTP ' . $answer['status'] . ')');
    $told = static fn(array $post): array => array_map('strval', array_column(bts_pdo()->query("SELECT event_type FROM `{$prefix}activitypub_publication_events` WHERE post_id = " . (int)$post['id'] . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), 'event_type'));
    $public = $compose('Goes to Trash.', 'publish');
    $due = $compose('Goes out by itself.', 'schedule', ['stream_schedule_enabled' => '1', 'stream_scheduled_at' => gmdate('Y-m-d', time() + 172800) . 'T09:30']);
    bts_expect($told($public) === ['published'] && $due['status'] === 'scheduled', 'A post is out, and one is scheduled');
    bts_pdo()->exec("UPDATE `{$prefix}posts` SET scheduled_at = UTC_TIMESTAMP() - INTERVAL 5 MINUTE WHERE id = " . (int)$due['id']);
    $token = bts_token(bts_request($site, '/admin/theme.php', $owner)['body']);
    $slow('COMMIT');
    try {
        bts_request($site, '/admin/delete.php', $owner, ['csrf_token' => $token, 'type' => 'published', 'post_id' => (string)$public['id'], 'file' => $public['slug'] . '.md'], ['timeout' => 90]);
    } catch (RuntimeException) {
    }
    bts_pdo()->exec("UPDATE `{$prefix}settings` SET setting_value = IF(setting_key = 'scheduled_tasks_last_run_at', '0', '1') WHERE setting_key IN ('scheduled_tasks_last_run_at', 'scheduled_tasks_public_traffic_enabled')");
    $guest = [];
    try {
        bts_request($site, '/', $guest, null, ['timeout' => 90]);
    } catch (RuntimeException) {
    }
    $relay['say']('');
    $status = static fn(array $post): string => (string)bts_row($site, 'posts', 'id = ?', [$post['id']])['status'];
    bts_check_same([$status($public), $told($public)], ['trash', ['published', 'unpublished']], 'A post moved to Trash while the database takes long to confirm it is there, and followers hear of it:');
    bts_check_same([$status($due), $told($due)], ['published', ['published']], 'So is a due post that a visit publishes:');
    bts_site_stop($site);
});

bts_section('Under PHP-FPM behind Nginx, with display_errors locked on and output_buffering 0, every public address says so as well', static function () use ($source): void {
    if (bts_fpm_missing('Public pages under PHP-FPM', (string)getenv('BMS_PUBLIC_UNAVAILABLE_TEST_REQUIRE')) !== '') {
        return;
    }
    $site = pu_site($source, ['address' => bts_free_address(), 'serve' => false]);
    try {
        bts_fpm_serve($site, ['php_admin_flag[display_errors] = on', 'php_admin_value[output_buffering] = 0'], static function (string $log) use ($site): void {
            pu_check_site($site, $log);
            pu_check_account($site, $log, ['comments', 'media', 'password_reset_tokens', 'posts', 'remember_tokens', 'settings', 'user_profiles', 'users']);
        });
    } finally {
        bts_site_stop($site);
    }
});

bts_finish('Public pages unavailable HTTP regression test');
