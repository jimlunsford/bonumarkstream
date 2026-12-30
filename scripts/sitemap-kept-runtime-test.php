<?php
/**
 * The sitemap is made once and kept for five minutes: HTTP regression test
 * (Work 76).
 *
 * Making sitemap.xml reads every post, so a finished document is kept in a
 * private folder and given to who asks next:
 *
 * - A second request makes nothing, and neither does one with anything else
 *   in its address, such as sitemap.xml?x=1, or a file the sitemap doesn't
 *   have. A document is kept for five minutes at most.
 * - One request at a time makes a document. Another one that comes then gets
 *   the document kept before, or waits for the new one.
 * - A post or a Page that is published, changed or withdrawn, and a Profile
 *   made private, renamed or removed, ends that at once: the next request
 *   gets a new document, also when the change comes while one is being made.
 * - Any other save of a Profile leaves the kept one: another text, name or
 *   picture, an account's details, and a Profile made public. It's in the
 *   next sitemap, five minutes later at most (Work 81B).
 * - Profiles listed again after they were left out start a new document, so
 *   one made private meanwhile is not in it, also when the save that made it
 *   private began before they were listed (Work 93). While they are left out,
 *   no Profile's change ends the kept document.
 * - A document made with a failed read is not kept.
 * - The kept files are private. Where none can be kept, each request has its
 *   document made, at most 30 in a minute for one network.
 * - The document is the one bms_render_xml_sitemap() makes from every
 *   record, its newest time included, which now comes from one query.
 *
 * Two requests meet the same way every time, with no timing: the test holds
 * the table of the Profiles, which only making the sitemap reads.
 *
 * BMS_SITEMAP_KEPT_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit. Requires BMS_DB_HOST,
 * BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and BMS_DB_DANGER_RESET=1. Only
 * random bms_t* tables, and a view in the place of one, are created and
 * removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = rtrim((string)getenv('BMS_SITEMAP_KEPT_TEST_SOURCE') ?: dirname(__DIR__), '/');

// The router hook lowers how many URLs a file of the sitemap holds, for
// requests that ask, so a small site has an index.
$hook = bts_temp_dir('sitemap-kept') . '/hook.php';
file_put_contents($hook, "<?php\nif (isset(\$_SERVER['HTTP_X_BMS_SITEMAP_LIMIT'])) {\n    define('BMS_SITEMAP_URL_LIMIT', (int)\$_SERVER['HTTP_X_BMS_SITEMAP_LIMIT']);\n}\n");
$site = bts_site_start(['source' => $source, 'timezone' => 'America/New_York', 'request_hook' => $hook, 'accounts' => ['reader' => 'commenter', 'walker' => 'commenter']]);
bts_run($site, <<<'PHP'
    $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
    for ($number = 1; $number <= 12; $number++) {
        bms_upsert_database_content(['slug' => 'harbor-' . $number, 'title' => 'Harbor ' . $number, 'description' => 'A post.', 'body' => 'The harbor, part ' . $number . '.', 'date' => '2026-03-01', 'stream_created_at' => sprintf('2026-03-01 09:%02d:00', $number), 'content_type' => 'stream', 'post_type' => 'stream'], $number === 12 ? 'drafts' : 'published', 'harbor-' . $number . '.md', $owner);
    }
    foreach (['about', 'lighthouse'] as $slug) {
        bms_upsert_database_content(['slug' => $slug, 'title' => ucfirst($slug), 'description' => 'A Page.', 'body' => 'About the harbor.', 'date' => '2026-03-01', 'stream_created_at' => '2026-03-01 08:00:00', 'content_type' => 'page', 'post_type' => 'page'], bms_section_for_content('page', 'published'), $slug . '.md', $owner);
    }
    bms_set_setting('sitemap_include_profiles', '1');
    bts_out(true);
    PHP);
$owner = bts_login($site);

/** Open an address as a visitor. */
function sk_open(string $site, string $path = '/sitemap.xml', array $options = []): array
{
    $jar = [];
    return bts_request($site, $path, $jar, null, $options);
}

/** The document as the install makes it now from every record, without keeping it. */
function sk_made_now(string $site): string
{
    return (string)bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/sitemap.php';\nbts_out(bms_render_xml_sitemap());");
}

/** Whether a sitemap lists the site's address $path. */
function sk_lists(array $answer, string $site, string $path): bool
{
    return str_contains($answer['body'], '<loc>' . bts_site($site)['base'] . $path . '</loc>');
}

/** The sitemap documents made so far: each is counted for the network that asked. */
function sk_made(string $site): int
{
    return (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . "throttle_hits` WHERE bucket = 'sitemap'")->fetchColumn();
}

/** The sitemap's edition, with that of the Profiles. */
function sk_edition(string $site): string
{
    return (string)bts_pdo()->query('SELECT GROUP_CONCAT(setting_value ORDER BY setting_key) FROM `' . bts_site($site)['prefix'] . "settings` WHERE setting_key IN ('sitemap_edition', 'sitemap_profiles_edition')")->fetchColumn();
}

/** Start over: nothing kept, and no document counted. */
function sk_start_over(string $site): void
{
    bts_run($site, "if (function_exists('bms_sitemap_changed')) { bms_sitemap_changed(); }\n\$pdo->exec('DELETE FROM `' . \$prefix . \"throttle_hits` WHERE bucket = 'sitemap'\");\nbts_out(true);");
}

/** The kept files, by name. */
function sk_files(string $site): array
{
    return glob(bts_site($site)['root'] . '/_bonumark_stream/tmp/sitemap/*') ?: [];
}

/** Make the kept files $seconds older. */
function sk_age(string $site, int $seconds): int
{
    $aged = 0;
    foreach (sk_files($site) as $file) {
        $text = preg_replace_callback('/^\{"begun":(\d+)/', static fn(array $match): string => '{"begun":' . ((int)$match[1] - $seconds), (string)file_get_contents($file), 1, $count);
        file_put_contents($file, $text);
        $aged += $count;
    }
    return $aged;
}

/** Rename a post's slug straight in the database, which no one notes, so a document made after it shows. */
function sk_rename_unnoted(string $site, string $from, string $to): void
{
    bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . 'posts` SET slug = ? WHERE slug = ?')->execute([$to, $from]);
}

/** Send a request without waiting for its answer. @return resource */
function sk_send(string $site, string $path)
{
    $address = bts_site($site)['address'];
    $socket = stream_socket_client('tcp://' . $address, $number, $error, 10);
    if ($socket === false) {
        throw new RuntimeException('Could not connect to the test site: ' . $error);
    }
    fwrite($socket, "GET {$path} HTTP/1.0\r\nHost: {$address}\r\nUser-Agent: Bonumark Disposable Site Regression\r\nConnection: close\r\n\r\n");
    return $socket;
}

/** What a sent request answered: its status and its body. */
function sk_read($socket): array
{
    stream_set_timeout($socket, 60);
    [$head, $body] = array_pad(explode("\r\n\r\n", (string)stream_get_contents($socket), 2), 2, '');
    fclose($socket);
    preg_match('/^HTTP\/\S+\s+(\d{3})/', $head, $status);
    return ['status' => (int)($status[1] ?? 0), 'body' => $body];
}

/**
 * Run $meanwhile while the table of the Profiles is held, so a request that
 * makes the sitemap waits for it.
 */
function sk_holding_profiles(string $site, callable $meanwhile): mixed
{
    $holder = new PDO('mysql:host=' . getenv('BMS_DB_HOST') . ';dbname=' . getenv('BMS_DB_NAME') . ';charset=utf8mb4', (string)getenv('BMS_DB_USER'), (string)getenv('BMS_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $holder->exec('LOCK TABLES `' . bts_site($site)['prefix'] . 'user_profiles` WRITE');
    try {
        return $meanwhile(static function () use ($holder): void {
            $holder->exec('UNLOCK TABLES');
        });
    } finally {
        $holder->exec('UNLOCK TABLES');
    }
}

/**
 * The site's connections that wait, once $expected of them do, or after 5
 * seconds: how many wait for the table of the Profiles, making a sitemap,
 * and how many for another request to finish one.
 */
function sk_waiting(string $site, int $expected): array
{
    $table = bts_site($site)['prefix'] . 'user_profiles';
    $until = microtime(true) + 5;
    do {
        $making = 0;
        $waiting = 0;
        foreach (bts_pdo()->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC) as $process) {
            $info = (string)($process['Info'] ?? '');
            $making += str_contains($info, $table) && str_starts_with($info, 'SELECT') ? 1 : 0;
            $waiting += str_contains($info, "GET_LOCK('bms_sitemap_") ? 1 : 0;
        }
        if ($making + $waiting >= $expected) {
            break;
        }
        usleep(30000);
    } while (microtime(true) < $until);
    return ['making' => $making, 'waiting' => $waiting];
}

bts_section('A finished sitemap is given to every request for five minutes', static function () use ($site): void {
    sk_start_over($site);
    $first = sk_open($site);
    bts_check($first['status'] === 200 && $first['body'] === sk_made_now($site), 'The sitemap is the document made from every record (HTTP ' . $first['status'] . ')');
    bts_check(bts_header($first, 'Content-Type') === 'application/xml; charset=UTF-8' && bts_header($first, 'Cache-Control') === 'public, max-age=300', 'Its headers let caches keep it for five minutes (' . bts_header($first, 'Cache-Control') . ')');
    sk_rename_unnoted($site, 'harbor-3', 'renamed-3');
    foreach (['/sitemap.xml', '/sitemap.xml?x=1', '/sitemap.xml?page=1', '/sitemap.xml?page=1&nothing=2', '/index.php?__bonumark_route=sitemap&y=3'] as $path) {
        $again = sk_open($site, $path);
        bts_check($again['status'] === 200 && $again['body'] === $first['body'], $path . ' gets the document that is kept');
    }
    foreach (['/sitemap.xml?page=2', '/sitemap.xml?page=77', '/sitemap.xml?page=0', '/sitemap.xml?page=x', '/sitemap.xml?page%5B%5D=1'] as $path) {
        bts_check(sk_open($site, $path)['status'] === 404, $path . ' names no file of the sitemap: HTTP 404');
    }
    bts_check(sk_made($site) === 1, 'Those ' . (1 + 5 + 5) . ' requests had one document made (' . sk_made($site) . ')');

    sk_age($site, 290);
    bts_check(sk_open($site)['body'] === $first['body'], 'A document made 290 seconds ago is still given out');
    bts_check(sk_age($site, 11) === 1, 'The kept document says when it was begun');
    $later = sk_open($site);
    bts_check($later['status'] === 200 && sk_lists($later, $site, '/stream/renamed-3/') && !sk_lists($later, $site, '/stream/harbor-3/'), 'One made 301 seconds ago is not: the next request has a new one made');
    sk_rename_unnoted($site, 'renamed-3', 'harbor-3');

    sk_start_over($site);
    $missing = sk_open($site, '/sitemap.xml?page=5');
    $more = sk_open($site, '/sitemap.xml?page=6');
    bts_check($missing['status'] === 404 && $more['status'] === 404 && sk_made($site) <= 1, 'Asking first for files the sitemap doesn\'t have has one document made at most (' . sk_made($site) . ')');
});

bts_section('The kept files are private', static function () use ($site): void {
    sk_open($site);
    $files = sk_files($site);
    bts_check(count($files) === 1, 'One file is kept (' . count($files) . ')');
    clearstatcache();
    $modes = array_map(static fn(string $path): string => decoct(fileperms($path) & 0777), array_merge([dirname($files[0] ?? '/x/y')], $files));
    bts_check($modes === ['700', '600'], 'Only the site\'s own user can open the folder and the file (' . implode(', ', $modes) . ')');
    $path = '/_bonumark_stream/tmp/sitemap/' . basename($files[0] ?? 'none');
    bts_check(sk_open($site, $path)['status'] === 403, 'The file has no public address (HTTP ' . sk_open($site, $path)['status'] . ')');
});

bts_section('Where the server\'s cron runs as another user, the daily cleanup leaves the folder alone', static function () use ($site): void {
    sk_open($site);
    $root = bts_site($site)['root'];
    $folder = $root . '/_bonumark_stream/tmp/sitemap';
    $asRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
    if ($asRoot) {
        // Another user can read the site, but not this folder.
        chmod(dirname($root), 0755);
        bts_capture(['chmod', '-R', 'a+rX', $root]);
    }
    chmod($folder, $asRoot ? 0700 : 0);
    try {
        $cleanup = (array)bts_run($site, <<<'PHP'
            require_once __DIR__ . '/_bonumark_stream/app/temporary-files.php';
            $said = [];
            set_error_handler(static function (int $level, string $message) use (&$said): bool {
                // One the code expects, and silences, is not shown.
                if ((error_reporting() & $level) !== 0) {
                    $said[] = $message;
                }
                return true;
            });
            if ($arguments['root']) {
                posix_seteuid(65534);
            }
            $there = is_dir(bms_sitemap_kept_folder());
            $removed = bms_sweep_stale_temporary_files(time() + 2 * 86400);
            if ($arguments['root']) {
                posix_seteuid(0);
            }
            bts_out(['there' => $there, 'removed' => $removed['sitemap_files'], 'said' => $said]);
            PHP, ['root' => $asRoot]);
    } finally {
        chmod($folder, 0700);
    }
    bts_check($cleanup === ['there' => true, 'removed' => 0, 'said' => []], 'It finds the folder, removes nothing from it, and gives no warning (' . json_encode($cleanup) . ')');
});

bts_section('One request at a time makes the sitemap', static function () use ($site): void {
    sk_start_over($site);
    [$seen, $first, $second] = sk_holding_profiles($site, static function (callable $release) use ($site): array {
        $first = sk_send($site, '/sitemap.xml');
        sk_waiting($site, 1);
        $second = sk_send($site, '/sitemap.xml?x=2');
        $seen = sk_waiting($site, 2);
        $release();
        return [$seen, sk_read($first), sk_read($second)];
    });
    bts_check($seen === ['making' => 1, 'waiting' => 1], 'Of two requests that come together, one makes the sitemap and one waits for it (' . $seen['making'] . ' making, ' . $seen['waiting'] . ' waiting)');
    bts_check($first['status'] === 200 && $second['status'] === 200 && $first['body'] === $second['body'] && $first['body'] === sk_made_now($site) && sk_made($site) === 1, 'Both get the same document, made once (' . sk_made($site) . ')');

    // Older than five minutes, with nothing changed since.
    $older = sk_open($site)['body'];
    sk_age($site, 301);
    sk_rename_unnoted($site, 'harbor-4', 'renamed-4');
    [$meanwhile, $still, $new] = sk_holding_profiles($site, static function (callable $release) use ($site): array {
        $new = sk_send($site, '/sitemap.xml');
        sk_waiting($site, 1);
        $meanwhile = sk_open($site, '/sitemap.xml', ['timeout' => 8]);
        $still = sk_waiting($site, 1);
        $release();
        return [$meanwhile, $still, sk_read($new)];
    });
    bts_check($meanwhile['status'] === 200 && $meanwhile['body'] === $older && $still['making'] === 1, 'While a new one is made, a request gets the older one at once');
    bts_check($new['status'] === 200 && sk_lists($new, $site, '/stream/renamed-4/') && sk_open($site)['body'] === $new['body'], 'The new one is given out once it is finished');
    sk_rename_unnoted($site, 'renamed-4', 'harbor-4');
});

bts_section('A change ends it at once', static function () use ($site, $owner): void {
    $id = static fn(string $slug): int => (int)bts_row($site, 'posts', 'slug = ?', [$slug])['id'];
    $admin = static function (string $path, array $fields) use ($site, $owner): int {
        $jar = $owner;
        $token = bts_token(bts_request($site, '/admin/content.php', $jar)['body']);
        return bts_request($site, $path, $jar, ['csrf_token' => $token] + $fields)['status'];
    };
    $edit = static function (string $path, string $marker, array $fields) use ($site, $owner): int {
        $jar = $owner;
        $form = bts_form_fields(bts_request($site, $path, $jar)['body'], $marker);
        return bts_request($site, $path, $jar, array_merge($form, $fields))['status'];
    };
    $check = static function (string $what, string $path, bool $listed) use ($site): void {
        $answer = sk_open($site);
        bts_check($answer['status'] === 200 && sk_lists($answer, $site, $path) === $listed && $answer['body'] === sk_made_now($site), 'At the next request after ' . $what . ', the sitemap ' . ($listed ? 'lists' : 'doesn\'t list') . ' ' . $path);
        // The next change is made while this document is kept.
        sk_open($site);
    };
    sk_open($site);
    $post = $id('harbor-12');
    $admin('/admin/publish.php', ['type' => 'draft', 'return' => 'content', 'post_id' => (string)$post]);
    $check('a draft is published', '/stream/harbor-12/', true);
    $edit('/admin/quick-edit.php?id=' . $post, 'name="stream_title"', ['stream_title' => 'A new title']);
    $check('a post is changed', '/stream/harbor-12/', true);
    $admin('/admin/unpublish.php', ['post_id' => (string)$post]);
    $check('a post is moved to Drafts', '/stream/harbor-12/', false);
    $admin('/admin/delete.php', ['type' => 'published', 'post_id' => (string)$id('harbor-11')]);
    $check('a post is moved to Trash', '/stream/harbor-11/', false);
    $trash = (int)(bts_pdo()->query('SELECT id FROM `' . bts_site($site)['prefix'] . "trash` ORDER BY id DESC LIMIT 1")->fetchColumn() ?: 0);
    $jar = $owner;
    bts_request($site, '/admin/restore.php', $jar, ['csrf_token' => bts_token(bts_request($site, '/admin/content.php?status=trash', $jar)['body']), 'trash_id' => (string)$trash, 'id' => (string)$trash]);
    $check('the post is restored', '/stream/harbor-11/', true);
    $edit('/admin/page-edit.php?id=' . $id('about'), 'name="page_title"', ['page_slug' => 'about-the-harbor', 'slug' => 'about-the-harbor', 'confirm_slug_change' => '1']);
    $check('a Page gets another address', '/pages/about-the-harbor/', true);
    $check('a Page gets another address', '/pages/about/', false);
    $admin('/admin/page-delete.php', ['type' => 'published', 'post_id' => (string)$id('lighthouse')]);
    $check('a Page is moved to Trash', '/pages/lighthouse/', false);
    bts_run($site, <<<'PHP'
        $pdo->exec('UPDATE `' . $prefix . "posts` SET status = 'scheduled', markdown_path = 'content/scheduled/harbor-12.md', scheduled_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE, published_at = NULL WHERE slug = 'harbor-12'");
        require_once __DIR__ . '/_bonumark_stream/app/scheduler.php';
        bts_out(bms_run_due_scheduled_posts());
        PHP);
    $check('a scheduled post is published', '/stream/harbor-12/', true);

    // The Profiles the sitemap lists.
    $account = static function (string $username, array $fields) use ($site, $owner): void {
        $jar = $owner;
        $path = '/admin/user-edit.php?id=' . (int)bts_row($site, 'users', 'username = ?', [$username])['id'];
        $form = bts_form_fields(bts_request($site, $path, $jar)['body'], 'value="update_account"');
        bts_request($site, $path, $jar, array_merge($form, ['current_password' => BTS_OWNER_PASSWORD], $fields));
    };
    $check('that', '/profile/reader', true);
    $reader = bts_login($site, 'reader', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
    $form = bts_form_fields(bts_request($site, '/account.php?section=profile', $reader)['body'], 'value="profile"');
    bts_request($site, '/account.php?section=profile', $reader, array_merge($form, ['profile_visibility' => 'private']));
    $check('a reader makes their Profile private', '/profile/reader', false);
    $account('walker', ['username' => 'stroller']);
    $check('an account is renamed', '/profile/walker', false);
    $account('stroller', ['status' => 'inactive']);
    $check('an account is made inactive', '/profile/stroller', false);
});

bts_section('A Profile\'s save ends it only when it takes the Profile out', static function () use ($site, $owner): void {
    $edition = static fn(): string => sk_edition($site);
    $reader = bts_login($site, 'reader', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
    $profile = static function (array $fields) use ($site, &$reader): array {
        $form = bts_form_fields(bts_request($site, '/account.php?section=profile', $reader)['body'], 'value="profile"');
        return bts_request($site, '/account.php?section=profile', $reader, array_merge($form, $fields));
    };
    $admin = static function (array $fields) use ($site, $owner): void {
        $jar = $owner;
        $path = '/admin/user-edit.php?id=' . (int)bts_row($site, 'users', "username IN ('reader', 'rower')")['id'];
        $form = bts_form_fields(bts_request($site, $path, $jar)['body'], 'value="update_account"');
        bts_request($site, $path, $jar, array_merge($form, ['current_password' => BTS_OWNER_PASSWORD], $fields));
    };
    $stored = static fn(): array => array_map(strval(...), array_intersect_key(bts_row($site, 'users', "username IN ('reader', 'rower')"), array_flip(['username', 'display_name', 'bio', 'status', 'profile_visibility'])));
    $kept = sk_open($site);
    bts_expect(!sk_lists($kept, $site, '/profile/reader') && $stored()['profile_visibility'] === 'private', 'A sitemap is kept without a private Profile');
    $before = $edition();
    $stays = static function (string $what, string $field, string $value) use ($site, $edition, $before, $kept, $stored): void {
        bts_check($stored()[$field] === $value && $edition() === $before && sk_open($site)['body'] === $kept['body'], 'After ' . $what . ', the kept sitemap is given out still');
    };
    $profile(['bio' => 'Hidden.']);
    $stays('a private Profile is saved', 'bio', 'Hidden.');
    $profile(['profile_visibility' => 'public']);
    $stays('it is made public', 'profile_visibility', 'public');
    sk_start_over($site);
    bts_expect(sk_lists($kept = sk_open($site), $site, '/profile/reader'), 'The next sitemap lists it');
    $before = $edition();
    $stays = static function (string $what, string $field, string $value) use ($site, $edition, $before, $kept, $stored): void {
        bts_check($stored()[$field] === $value && $edition() === $before && sk_open($site)['body'] === $kept['body'], 'After ' . $what . ', the kept sitemap is given out still');
    };
    $profile(['bio' => 'I row.', 'display_name' => 'Reader Rows']);
    $stays('its text and name change', 'bio', 'I row.');
    $form = bts_form_fields(bts_request($site, '/account.php', $reader)['body'], 'name="username"');
    bts_request($site, '/account.php', $reader, $form);
    $stays('the account\'s details are saved as they are', 'username', 'reader');
    $admin(['display_name' => 'Reader Rests']);
    $stays('Admin changes the account\'s name', 'display_name', 'Reader Rests');
    $gone = static function (string $what, string $path) use ($site, $edition, &$before): void {
        $answer = sk_open($site);
        bts_check($edition() !== $before && $answer['status'] === 200 && !sk_lists($answer, $site, $path) && $answer['body'] === sk_made_now($site), 'After ' . $what . ', the next request\'s sitemap doesn\'t list ' . $path);
        $before = $edition();
    };
    $profile(['profile_visibility' => 'private']);
    $gone('it is made private', '/profile/reader');
    $profile(['profile_visibility' => 'public']);
    sk_start_over($site);
    bts_expect(sk_lists(sk_open($site), $site, '/profile/reader'), 'Public again, it is listed');
    $form = bts_form_fields(bts_request($site, '/account.php', $reader)['body'], 'name="username"');
    bts_request($site, '/account.php', $reader, array_merge($form, ['username' => 'rower', 'current_password' => BTS_OWNER_PASSWORD]));
    $gone('the member takes another username', '/profile/reader');
    // Made private in one tab at the moment another tab has made it public:
    // what counts is the Profile as the save finds it once its turn comes.
    // The form is one from before a form carried the mark of its Profile,
    // which would stop this save: scripts/edit-profile-runtime-test.php.
    bts_run($site, "\$pdo->exec('UPDATE `' . \$prefix . \"users` SET profile_visibility = 'private' WHERE username = 'rower'\"); bts_out(true);");
    $form = bts_form_fields(bts_request($site, '/account.php?section=profile', $reader)['body'], 'value="profile"');
    $before = $edition();
    $other = bts_pdo();
    $other->beginTransaction();
    $other->exec('UPDATE `' . bts_site($site)['prefix'] . "users` SET profile_visibility = 'public' WHERE username = 'rower'");
    $sent = bts_send($site, '/account.php?section=profile', $reader, array_merge(array_diff_key($form, ['profile_mark' => '']), ['profile_visibility' => 'private']));
    usleep(700000);
    $other->commit();
    bts_answer($sent);
    bts_check($stored()['profile_visibility'] === 'private' && $edition() !== $before, 'One made private just after another tab made it public ends the kept sitemap');
    $before = $edition();
    $profile(['profile_visibility' => 'public']);
    sk_start_over($site);
    // And while a sitemap that lists it is being made.
    $made = sk_holding_profiles($site, static function (callable $release) use ($site): array {
        $making = sk_send($site, '/sitemap.xml');
        sk_waiting($site, 1);
        bts_run($site, <<<'PHP'
            require_once __DIR__ . '/_bonumark_stream/app/auth.php';
            $user = $pdo->query('SELECT * FROM `' . $prefix . "users` WHERE username = 'rower'")->fetch(PDO::FETCH_ASSOC);
            $_SESSION = ['user_id' => (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn()];
            $pdo->beginTransaction();
            $listed = function_exists('bms_sitemap_listed_profile') ? bms_sitemap_listed_profile((int)$user['id']) : null;
            $pdo->exec('UPDATE `' . $prefix . "users` SET profile_visibility = 'private' WHERE username = 'rower'");
            $listed === null ? bms_sitemap_profile_changed() : bms_sitemap_profile_changed((int)$user['id'], $listed);
            $pdo->commit();
            bts_out(true);
            PHP);
        $release();
        return sk_read($making);
    });
    bts_check($made['status'] === 200, 'A Profile is made private while a request makes the sitemap (HTTP ' . $made['status'] . ')');
    $gone('that', '/profile/rower');
});

bts_section('Profiles taken back into the sitemap start a new one', static function () use ($site, $owner): void {
    $edition = static fn(): string => sk_edition($site);
    $reading = static function (bool $profiles) use ($site, $owner): void {
        $jar = $owner;
        $form = bts_form_fields(bts_request($site, '/admin/settings-reading.php', $jar)['body'], 'name="sitemap_include_profiles"');
        unset($form['sitemap_include_profiles']);
        bts_request($site, '/admin/settings-reading.php', $jar, $form + ($profiles ? ['sitemap_include_profiles' => '1'] : []));
    };
    $visibility = static function (string $value) use ($site): void {
        $jar = bts_login($site, 'rower', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
        $form = bts_form_fields(bts_request($site, '/account.php?section=profile', $jar)['body'], 'value="profile"');
        bts_request($site, '/account.php?section=profile', $jar, array_merge($form, ['profile_visibility' => $value]));
    };
    $visibility('public');
    sk_start_over($site);
    bts_expect(sk_lists(sk_open($site), $site, '/profile/rower'), 'A sitemap is kept that lists a public Profile');
    $before = $edition();
    $reading(true);
    bts_check($edition() === $before, 'Saving Reading Settings without changing whether Profiles are listed makes no new sitemap');
    $reading(false);
    $visibility('private');
    $reading(true);
    $answer = sk_open($site);
    bts_check($answer['status'] === 200 && !sk_lists($answer, $site, '/profile/rower'),
        'A Profile made private while Profiles were left out is not listed when they are listed again (HTTP ' . $answer['status'] . ')');

    // The member's save is under way while Profiles are left out, and ends once
    // the owner has listed them and a visitor has had the sitemap (Work 93).
    $visibility('public');
    $reading(false);
    $kept = sk_open($site);
    $jar = bts_login($site, 'rower', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
    $form = bts_form_fields(bts_request($site, '/account.php?section=profile', $jar)['body'], 'value="profile"');
    $holder = bts_pdo();
    $holder->beginTransaction();
    // Its last write, of the Profile's own row, waits for this.
    $holder->query('SELECT user_id FROM `' . bts_site($site)['prefix'] . 'user_profiles` WHERE user_id = ' . (int)bts_row($site, 'users', "username = 'rower'")['id'] . ' FOR UPDATE')->fetchAll();
    $sent = bts_send($site, '/account.php?section=profile', $jar, array_merge($form, ['profile_visibility' => 'private']));
    $waits = bts_wait_for_rows($site, 1, ['user_profiles']);
    $reading(true);
    $meanwhile = sk_open($site);
    $holder->commit();
    bts_answer($sent);
    $after = sk_open($site);
    bts_check($waits && !sk_lists($kept, $site, '/profile/rower') && sk_lists($meanwhile, $site, '/profile/rower'), 'While a member\'s save waits, the owner lists Profiles, and a sitemap with the public Profile is kept');
    bts_check($after['status'] === 200 && !sk_lists($after, $site, '/profile/rower'), 'Once the save has made it private, the next request\'s sitemap doesn\'t list it');

    // While Profiles are left out, no Profile's change ends the kept sitemap.
    $reading(false);
    sk_start_over($site);
    $kept = sk_open($site);
    sk_rename_unnoted($site, 'harbor-5', 'harbor-five');
    foreach (['public', 'private'] as $value) {
        $visibility($value);
    }
    bts_check(sk_open($site)['body'] === $kept['body'], 'While Profiles are left out, one made public and private again leaves the kept sitemap');
    sk_rename_unnoted($site, 'harbor-five', 'harbor-5');
    $reading(true);
});

bts_section('A change made while the sitemap is being made is in the next one', static function () use ($site): void {
    sk_start_over($site);
    $made = sk_holding_profiles($site, static function (callable $release) use ($site): array {
        $making = sk_send($site, '/sitemap.xml');
        sk_waiting($site, 1);
        bts_run($site, <<<'PHP'
            require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
            $page = bms_find_database_content_by_slug_status('harbor-7', 'published', 'stream');
            bms_delete_content_file('published', basename((string)$page['markdown_path']));
            bts_out(true);
            PHP);
        $release();
        return sk_read($making);
    });
    bts_check($made['status'] === 200 && (string)bts_row($site, 'posts', 'slug LIKE ?', ['%harbor-7%'])['status'] === 'trash', 'The post is moved to Trash while a request makes the sitemap (HTTP ' . $made['status'] . ')');
    $next = sk_open($site);
    bts_check($next['status'] === 200 && !sk_lists($next, $site, '/stream/harbor-7/') && sk_lists($next, $site, '/stream/harbor-8/'), 'The next request\'s sitemap doesn\'t list it');
    bts_check(sk_open($site)['body'] === $next['body'] && $next['body'] === sk_made_now($site), 'It is the one that is kept');
});

bts_section('A sitemap made with a failed read is not kept', static function () use ($site): void {
    $prefix = bts_site($site)['prefix'];
    $pdo = bts_pdo();
    foreach (['users', 'user_profiles'] as $table) {
        sk_start_over($site);
        $pdo->exec("RENAME TABLE `{$prefix}{$table}` TO `{$prefix}{$table}_away`");
        try {
            $pdo->exec("CREATE TABLE `{$prefix}{$table}_gone` LIKE `{$prefix}{$table}_away`");
            $pdo->exec("CREATE VIEW `{$prefix}{$table}` AS SELECT * FROM `{$prefix}{$table}_gone`");
            $pdo->exec("DROP TABLE `{$prefix}{$table}_gone`");
            $failed = sk_open($site);
        } finally {
            $pdo->exec("DROP VIEW IF EXISTS `{$prefix}{$table}`");
            $pdo->exec("DROP TABLE IF EXISTS `{$prefix}{$table}_gone`");
            $pdo->exec("RENAME TABLE `{$prefix}{$table}_away` TO `{$prefix}{$table}`");
        }
        $files = sk_files($site);
        bts_check($failed['status'] === 503 && !str_contains($failed['body'], '<urlset'), 'While the ' . ($table === 'users' ? 'accounts' : 'Profiles') . ' can\'t be read, the sitemap answers HTTP 503 (HTTP ' . $failed['status'] . ')');
        $next = sk_open($site);
        bts_check($next['status'] === 200 && $next['body'] === sk_made_now($site) && array_filter($files, static fn(string $file): bool => !str_ends_with($file, '.xml')) === [], 'Once they can, the next request gets the whole sitemap');
    }
});

bts_section('An index and its files are kept the same way', static function () use ($site): void {
    sk_start_over($site);
    $limit = ['headers' => ['X-Bms-Sitemap-Limit: 5']];
    preg_match_all('#<url>.*?</url>#s', sk_made_now($site), $entries);
    $files = (int)ceil(count($entries[0]) / 5);
    $index = sk_open($site, '/sitemap.xml', $limit);
    preg_match_all('#<loc>([^<]+)</loc>#', $index['body'], $listed);
    bts_check(str_contains($index['body'], '<sitemapindex') && $listed[1] === array_map(static fn(int $file): string => bts_site($site)['base'] . '/sitemap.xml?page=' . $file, range(1, $files)), 'With more URLs than a file holds, sitemap.xml is an index of ' . $files . ' files');
    $parts = [];
    for ($file = 1; $file <= $files; $file++) {
        $parts[$file] = sk_open($site, '/sitemap.xml?page=' . $file, $limit);
    }
    $urls = [];
    foreach ($parts as $part) {
        preg_match_all('#<url>.*?</url>#s', $part['body'], $found);
        $urls = array_merge($urls, $found[0]);
    }
    bts_check($files > 2 && $urls === $entries[0], 'The files hold every URL once, in order');
    sk_rename_unnoted($site, 'harbor-5', 'renamed-5');
    $same = true;
    for ($file = 1; $file <= $files; $file++) {
        $same = $same && sk_open($site, '/sitemap.xml?page=' . $file . '&again=1', $limit)['body'] === $parts[$file]['body'];
    }
    bts_check($same && sk_open($site, '/sitemap.xml?again=1', $limit)['body'] === $index['body'], 'A second request for each gets the one that is kept');
    bts_check(sk_open($site, '/sitemap.xml?page=' . ($files + 1), $limit)['status'] === 404 && sk_open($site, '/sitemap.xml?page=900', $limit)['status'] === 404, 'A file past the last one answers HTTP 404');
    bts_check(sk_made($site) === $files + 1, 'The index and its files were made once each (' . sk_made($site) . ')');
    sk_rename_unnoted($site, 'renamed-5', 'harbor-5');
});

bts_section('Where the sitemap can\'t be kept', static function () use ($site): void {
    // A file in the folder's place, so nothing can be written there.
    $folder = bts_site($site)['root'] . '/_bonumark_stream/tmp/sitemap';
    foreach (sk_files($site) as $file) {
        unlink($file);
    }
    if (is_dir($folder)) {
        rmdir($folder);
    }
    file_put_contents($folder, 'in the way');
    try {
        sk_start_over($site);
        $expected = sk_made_now($site);
        $first = sk_open($site);
        bts_check($first['status'] === 200 && $first['body'] === $expected && bts_header($first, 'Content-Type') === 'application/xml; charset=UTF-8', 'Each request still gets the whole sitemap (HTTP ' . $first['status'] . ')');
        $answers = [];
        for ($request = 2; $request <= 32; $request++) {
            $answers[] = sk_open($site, '/sitemap.xml?x=' . $request);
        }
        $statuses = array_count_values(array_column($answers, 'status'));
        $refused = end($answers);
        bts_check($statuses === [200 => 29, 429 => 2], 'One network has 30 made in a minute; the next requests answer HTTP 429 (' . json_encode($statuses) . ')');
        bts_check((int)bts_header($refused, 'Retry-After') >= 1 && (int)bts_header($refused, 'Retry-After') <= 60 && str_contains(bts_header($refused, 'Cache-Control'), 'no-store') && !str_contains($refused['body'], '<'), 'They say when to ask again, and no cache keeps that answer (Retry-After ' . bts_header($refused, 'Retry-After') . ')');
        $other = sk_open($site, '/sitemap.xml', ['bind' => '127.0.0.9']);
        bts_check($other['status'] === 200 && $other['body'] === $expected, 'Another network gets the sitemap (HTTP ' . $other['status'] . ')');
    } finally {
        unlink($folder);
    }
});

bts_section('The newest time comes from one query, and is the one of every record', static function () use ($site): void {
    $result = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/sitemap.php';
        // Posts and Pages of every kind a site can hold: published now or
        // from a schedule, before and after the cutover to UTC, with and
        // without each date, and with dates of their own in the front matter.
        $columns = 'author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at';
        $insert = $pdo->prepare('INSERT INTO `' . $prefix . "posts` ({$columns}) VALUES (1, ?, ?, ?, ?, '', 'Text.', ?, 'Stream', 'stream', ?, NULL, ?, ?, 'x', ?, ?, ?)");
        $seed = 76;
        $next = static function (int $limit) use (&$seed): int {
            $seed = ($seed * 1103515245 + 12345) % 2147483648;
            return intdiv($seed, 65536) % $limit;
        };
        $time = static fn(): string => gmdate('Y-m-d H:i:s', gmmktime(0, 0, 0, 2, 20, 2026) + $next(40 * 86400));
        $differ = [];
        $selects = [];
        for ($round = 0; $round < 60; $round++) {
            $pdo->exec('DELETE FROM `' . $prefix . 'posts`');
            bms_set_setting('stream_published_at_utc_cutover', ['1970-01-01 00:00:00', '2026-03-08 07:00:00', '2026-06-01 00:00:00'][$next(3)]);
            for ($number = 0, $count = 1 + $next(6); $number < $count; $number++) {
                $published = $next(4) === 0 ? null : $time();
                $scheduled = $next(3) === 0 ? $time() : null;
                $front = [];
                if ($next(2) === 0) {
                    $front['stream_created_at'] = $next(2) === 0 ? $time() : str_replace(' ', 'T', $time()) . '-07:00';
                }
                if ($next(2) === 0) {
                    $front['scheduled_at'] = $next(2) === 0 && $published !== null ? $published : $time();
                }
                $insert->execute(['Row ' . $number, 'row-' . $number, $next(8) === 0 ? 'draft' : 'published', $next(3) === 0 ? 'page' : 'stream', json_encode($front), 'content/published/row-' . $number . '.md', $next(3) === 0 ? null : substr($time(), 0, 10), $scheduled, $time(), $time(), $published]);
            }
            $newest = bms_sitemap_latest_from_database();
            $records = array_merge(bms_list_content_records('published'), bms_list_page_records('published'));
            $expected = bms_sitemap_latest_lastmod($records);
            if ($records !== [] && $newest !== $expected) {
                $differ[] = $newest . ' for ' . $expected;
            }
        }
        // 450 ordinary posts, and the statements the newest time takes.
        $pdo->exec('DELETE FROM `' . $prefix . 'posts`');
        for ($number = 0; $number < 450; $number++) {
            $insert->execute(['Row ' . $number, 'row-' . $number, 'published', 'stream', '{}', 'content/published/row-' . $number . '.md', '2026-03-01', null, $time(), $time(), $time()]);
        }
        bms_stream_published_at_utc_cutover();
        bms_site_timezone_name();
        $sent = static fn(): int => (int)$pdo->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(PDO::FETCH_NUM)[1] + (int)$pdo->query("SHOW SESSION STATUS LIKE 'Com_stmt_execute'")->fetch(PDO::FETCH_NUM)[1];
        $before = $sent();
        $statement = $pdo->prepare('SELECT 1');
        $statement->execute();
        $statement->fetchAll();
        $one = $sent() - $before;
        $before = $sent();
        bms_sitemap_latest_from_database();
        bts_out(['differ' => array_slice($differ, 0, 5), 'rounds' => $round, 'queries' => intdiv($sent() - $before, max(1, $one))]);
        PHP);
    bts_check(($result['differ'] ?? null) === [], 'Over ' . ($result['rounds'] ?? 0) . ' sets of posts it is the newest time of every record' . (($result['differ'] ?? []) === [] ? '' : ' (' . implode('; ', $result['differ']) . ')'));
    bts_check(($result['queries'] ?? 0) === 1, 'With 450 posts it takes one query (' . ($result['queries'] ?? 0) . ')');
});

bts_site_stop($site);
bts_finish('Kept sitemap HTTP regression test');
