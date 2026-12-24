<?php
/**
 * A public page that can't be made: HTTP regression test (Work 76).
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
 * the log. The owner's sign-in outlasts a page that failed. A site whose
 * files are ahead of its migrations shows its pages as before.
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
    'sitemap_xsl' => ['/sitemap.xsl', true, []],
    'robots' => ['/robots.txt', true, []],
    'profile' => ['/profile/owner/', false, ['posts']],
    'comments' => ['/comments.php?slug=harbor-3', false, ['posts', 'comments']],
    'account' => ['/account.php', false, ['posts']],
];

/** A site with ten Stream Posts on a page, two pages of them, a Page, a comment and a like. */
function pu_site(string $source, array $options): string
{
    $site = bts_site_start($options + ['source' => $source, 'accounts' => ['reader' => 'commenter']]);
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

/** A page without what changes from one request to the next: form tokens. */
function pu_text(string $body): string
{
    return (string)preg_replace('/(name="csrf_token" value|data-csrf-token|data-csrf)="[^"]*"/', '$1=""', $body);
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
        'an error that stops PHP' => ['ini_set(\'memory_limit\', (string)(memory_get_usage(true) + 8 * 1048576)); $detail = []; while (true) { $detail[] = str_repeat(\'detail for the log\', 5); }', 'Allowed memory size of'],
    ];
    foreach ($failures as $label => [$code, $line]) {
        // The card on Home and the Stream, a post's and a Page's own view,
        // the search page, and the comments panel.
        foreach (['home' => 'home', 'stream, a post' => 'single', 'page' => 'page', 'search' => 'search', 'comments' => 'comments'] as $name => $view) {
            $path = PU_ROUTES[$name][0];
            pu_with_view_code($site, $view, $code, static function () use ($site, $log, $label, $line, $name, $path): void {
                $before = strlen(pu_log($log));
                $answer = pu_open($site, $path);
                $logged = array_values(array_filter(explode("\n", substr(pu_log($log), $before)), static fn(string $text): bool => $text !== '' && !str_starts_with($text, 'Stack trace') && !str_starts_with($text, '#') && !str_starts_with($text, '  thrown')));
                $why = pu_not_unavailable($site, $answer, 500, false);
                bts_check($why === '', 'After ' . $label . ', ' . $path . ' answers HTTP 500 with the notice' . ($why === '' ? '' : ' (' . $why . ')'));
                $line = sprintf($line, explode(',', $name)[0]);
                bts_check(count($logged) === 1 && str_contains($logged[0], $line), 'The error log keeps it in one line' . (count($logged) === 1 && str_contains($logged[0], $line) ? '' : ' (' . count($logged) . ' lines: ' . substr(implode(' / ', $logged), 0, 600) . ')'));
            });
        }
    }
    $after = pu_normal($site);
    $changed = array_keys(array_filter($after, static fn(array $answer, string $name): bool => $answer['status'] !== $normal[$name]['status'] || pu_text($answer['body']) !== pu_text($normal[$name]['body']), ARRAY_FILTER_USE_BOTH));
    bts_check($changed === [], 'Once everything can be read again, every address is as it was' . ($changed === [] ? '' : ' (' . implode('; ', $changed) . ' changed)'));
}

// The cases change files the site runs, so nothing keeps them compiled.
$errorLog = bts_temp_dir('public-unavailable') . '/php-errors.log';
$site = pu_site($source, ['php_ini' => ['display_errors=1', 'error_reporting=-1', 'html_errors=0', 'log_errors=1', 'opcache.enable=0', 'error_log=' . $errorLog]]);

bts_section('While the database can\'t be read, every public address says so', static function () use ($site, $errorLog): void {
    pu_check_site($site, $errorLog);
});

bts_section('The owner stays signed in', static function () use ($site): void {
    $owner = bts_login($site);
    $remembered = bts_login($site, 'owner', BTS_OWNER_PASSWORD, ['fields' => ['remember_me' => '1']]);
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

bts_section('A site whose files are ahead of its migrations shows its pages', static function () use ($site, $errorLog): void {
    // What the migrations a public page meets first added, taken away again
    // with their names in the list of the ones that have run.
    $prefix = bts_site($site)['prefix'];
    $pdo = bts_pdo();
    $normal = pu_normal($site);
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
});
bts_site_stop($site);

/** A program on PATH or in the usual system folders, or ''. */
function pu_binary(array $names): string
{
    $folders = array_unique(array_merge(array_filter(explode(PATH_SEPARATOR, (string)getenv('PATH'))), ['/usr/sbin', '/usr/local/sbin', '/sbin', '/usr/bin', '/usr/local/bin']));
    foreach ($names as $name) {
        foreach ($folders as $folder) {
            $path = rtrim($folder, '/') . '/' . $name;
            if (is_file($path) && is_executable($path)) {
                return $path;
            }
        }
    }
    return '';
}

/** A PHP-FPM that loads pdo_mysql, this PHP's version first, or ''. */
function pu_php_fpm(): string
{
    foreach (array_unique(['php-fpm' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, 'php-fpm', 'php-fpm8.5', 'php-fpm8.4', 'php-fpm8.3', 'php-fpm8.2', 'php-fpm8.1']) as $name) {
        $binary = pu_binary([$name]);
        if ($binary !== '' && str_contains((string)shell_exec(escapeshellarg($binary) . ' -m 2>/dev/null'), 'pdo_mysql')) {
            return $binary;
        }
    }
    return '';
}

/** fastcgi_params from the system's Nginx, or the parameters PHP needs. */
function pu_fastcgi_params(string $directory): void
{
    if (is_file('/etc/nginx/fastcgi_params')) {
        copy('/etc/nginx/fastcgi_params', $directory . '/fastcgi_params');
        return;
    }
    $params = '';
    foreach (['QUERY_STRING' => '$query_string', 'REQUEST_METHOD' => '$request_method', 'CONTENT_TYPE' => '$content_type', 'CONTENT_LENGTH' => '$content_length', 'SCRIPT_NAME' => '$fastcgi_script_name', 'REQUEST_URI' => '$request_uri', 'DOCUMENT_URI' => '$document_uri', 'DOCUMENT_ROOT' => '$document_root', 'SERVER_PROTOCOL' => '$server_protocol', 'REQUEST_SCHEME' => '$scheme', 'GATEWAY_INTERFACE' => 'CGI/1.1', 'SERVER_SOFTWARE' => 'nginx', 'REMOTE_ADDR' => '$remote_addr', 'REMOTE_PORT' => '$remote_port', 'SERVER_ADDR' => '$server_addr', 'SERVER_PORT' => '$server_port', 'SERVER_NAME' => '$server_name', 'REDIRECT_STATUS' => '200'] as $key => $value) {
        $params .= "fastcgi_param {$key} {$value};\n";
    }
    file_put_contents($directory . '/fastcgi_params', $params);
}

bts_section('Under PHP-FPM behind Nginx, with display_errors locked on and output_buffering 0, every public address says so as well', static function () use ($source): void {
    $isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
    $fpm = pu_php_fpm();
    $nginx = pu_binary(['nginx']);
    if ($fpm === '' || $nginx === '') {
        $missing = $fpm === '' ? 'PHP-FPM with pdo_mysql' : 'Nginx';
        if (getenv('BMS_PUBLIC_UNAVAILABLE_TEST_REQUIRE') === '1') {
            bts_check(false, $missing . ' is installed');
        } else {
            bts_skip('Public pages under PHP-FPM', $missing . ' is not installed');
        }
        return;
    }
    fwrite(STDOUT, 'PHP-FPM is ' . $fpm . ', ' . trim((string)strtok((string)shell_exec(escapeshellarg($fpm) . ' -v 2>/dev/null'), "\n")) . ".\n");
    $directory = bts_temp_dir('public-unavailable-servers');
    chmod($directory, 0755);
    $address = bts_free_address();
    $site = pu_site($source, ['address' => $address, 'serve' => false]);
    $socket = $directory . '/pool.sock';
    $sessions = bts_site($site)['root'] . '/sessions';
    $log = $directory . '/pool-php-error.log';
    file_put_contents($directory . '/php-fpm.conf', "[global]\npid = {$directory}/php-fpm.pid\nerror_log = {$directory}/php-fpm.log\ndaemonize = no\n"
        . "\n[pool]\n" . ($isRoot ? "user = root\ngroup = root\n" : '')
        . "listen = {$socket}\nlisten.mode = 0666\npm = ondemand\npm.max_children = 4\npm.process_idle_timeout = 30s\ncatch_workers_output = yes\nclear_env = no\n"
        . "php_admin_value[session.save_path] = {$sessions}\nphp_admin_value[error_log] = {$log}\nphp_admin_flag[log_errors] = on\nphp_admin_value[error_reporting] = -1\n"
        . "php_admin_flag[display_errors] = on\nphp_admin_value[output_buffering] = 0\n");
    $example = (string)file_get_contents($source . '/docs/server/bonumark-stream-nginx.conf');
    if (preg_match('/^server \{.*^\}/ms', $example, $block) !== 1) {
        throw new RuntimeException('The shipped Nginx example has no server block.');
    }
    $server = str_replace(['listen 80;', 'server_name example.com;', 'root /var/www/example.com;', 'fastcgi_pass unix:/run/php/php8.3-fpm.sock;'],
        ['listen ' . $address . ';', 'server_name 127.0.0.1;', 'root ' . bts_site($site)['docroot'] . ';', 'fastcgi_pass unix:' . $socket . ';'], $block[0]);
    pu_fastcgi_params($directory);
    $temp = '';
    foreach (['client_body', 'proxy', 'fastcgi', 'uwsgi', 'scgi'] as $kind) {
        @mkdir($directory . '/nginx-' . $kind, 0777, true);
        $temp .= "{$kind}_temp_path {$directory}/nginx-{$kind};\n";
    }
    $types = is_file('/etc/nginx/mime.types') ? "include /etc/nginx/mime.types;\n" : "types { text/html html; text/css css; text/javascript js; }\n";
    file_put_contents($directory . '/nginx.conf', ($isRoot ? "user root;\n" : '') . "worker_processes 1;\ndaemon off;\npid {$directory}/nginx.pid;\nerror_log {$directory}/nginx-error.log warn;\n"
        . "events { worker_connections 256; }\nhttp {\n{$types}default_type application/octet-stream;\naccess_log {$directory}/nginx-access.log;\n{$temp}{$server}\n}\n");
    $processes = [];
    try {
        $processes[] = bts_start(array_merge([$fpm, '-d', 'opcache.enable=0', '-y', $directory . '/php-fpm.conf', '-F'], $isRoot ? ['-R'] : []), $directory . '/php-fpm.out', $directory, null, $directory . '/php-fpm.conf');
        $processes[] = bts_start([$nginx, '-e', $directory . '/nginx-startup.log', '-c', $directory . '/nginx.conf', '-p', $directory], $directory . '/nginx.out', $directory, null, $directory . '/nginx.conf');
        for ($attempt = 0; $attempt < 100 && !file_exists($socket); $attempt++) {
            usleep(100000);
        }
        bts_expect(bts_wait_for_address($address, 10.0), 'Nginx serves the site');
        pu_check_site($site, $log);
    } finally {
        foreach (array_reverse($processes) as $process) {
            bts_stop($process);
        }
        bts_site_stop($site);
    }
});

bts_finish('Public pages unavailable HTTP regression test');
