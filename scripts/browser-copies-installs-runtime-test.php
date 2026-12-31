<?php
/**
 * Browser copies of two installs at one address (Work 68).
 *
 * While the browser is signed out, the Stream composer and Quick edit keep
 * the text in the browser, and when autosave fails, the editor keeps a copy
 * of the post there, each under a bonumark-autosave: key. Two installs at
 * one address, one at / and one at /blog, share the browser's storage: each
 * must put back only its own text, and signing out of one must delete only
 * its own copies.
 *
 * In Chrome, against two disposable installs served at one address, the
 * root and /blog, each with a post of the same id, in one browser:
 *
 * - each install's composer, and its Quick edit of that post, keeps the
 *   text typed while that install has signed the browser out, under a key
 *   that carries the install's base path: /:composer, /blog/:composer,
 *   /:quick-edit:<id> and /blog/:quick-edit:<id>;
 * - signed in again, each install's composer and Quick edit put back its
 *   own text, not the other install's;
 * - signing out of /blog deletes the copies /blog keeps, the composer's,
 *   Quick edit's and the editor's, and keeps every copy the root keeps, and
 *   the root stays signed in;
 * - signing out of the root then deletes the root's copies;
 * - the copies an earlier version's composer and Quick edit kept under keys
 *   with no path, which cannot be told apart, are left where they are by an
 *   install that keeps copies of its own, and deleted by a sign-out, as they
 *   always were;
 * - with no install keeping copies of its own, the first to open its
 *   composer and Quick edit, the root, puts an earlier version's copies
 *   back and keeps them under its own keys from then on, and /blog, opened
 *   next, has none to put back;
 * - the root install's editor opened through a second folder name, /alias,
 *   keeps its copy under that folder's path, and its page notes that the
 *   next sign-out deletes every copy: signing out of the root from its own
 *   Admin then deletes every copy, that one included;
 * - left open in a second tab while the root is signed out in the first,
 *   that page notes it again, so the copy its editor keeps after the
 *   sign-out goes at the next one, after the tab is closed.
 *
 * Throughout, another application's key stays.
 *
 * Where the web server runs a page from another folder than the base path
 * names, as when the base path was changed by hand, such as behind a proxy
 * that changes the path, or the page was opened through a second folder
 * name, the page marks the sign-out script data-every-copy: the editor's
 * keys carry the server's path, so the next sign-out deletes every copy, as
 * before (scripts/sign-out-copies-test.js).
 *
 * BMS_BROWSER_COPIES_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit. Requires Chrome and the
 * playwright-core module (NODE_PATH), and BMS_DB_* with
 * BMS_DB_DANGER_RESET=1. BMS_BROWSER_COPIES_REPORT optionally names a
 * directory to keep the browser log and results in.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_BROWSER_COPIES_TEST_SOURCE') ?: dirname(__DIR__);
$keepReport = (string)getenv('BMS_BROWSER_COPIES_REPORT') !== '';
$report = $keepReport ? (string)getenv('BMS_BROWSER_COPIES_REPORT') : sys_get_temp_dir() . '/bms-browser-copies-' . bin2hex(random_bytes(4));

bts_section('Browser copies of two installs at one address', static function () use ($source, $report): void {
    if (!bts_check(bts_node_module('playwright-core'), 'Node.js can load playwright-core (set NODE_PATH)')) {
        return;
    }

    // Two installs, one at the root and one in /blog, at the same address.
    $root = bts_site_start(['source' => $source, 'serve' => false]);
    $blog = bts_site_start(['source' => $source, 'path' => '/blog', 'address' => bts_site($root)['address'], 'serve' => false]);
    $installs = [];
    foreach (['root' => $root, 'blog' => $blog] as $name => $site) {
        $installs[$name] = bts_run($site, <<<'PHP'
            $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
            $body = "\nFirst paragraph of the " . $arguments['name'] . " post.\n";
            $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, 'Same Id Post', 'same-id-post', 'published', 'stream', '', ?, '{}', 'Stream', 'stream', 'content/published/same-id-post.md', NULL, '2026-01-05', NULL, ?, '2026-01-05 09:00:00', '2026-01-05 09:00:00', '2026-01-05 09:00:00')")
                ->execute([$owner, $body, hash('sha256', $body)]);
            bts_out(['postId' => (int)$pdo->lastInsertId(), 'cookie' => bms_session_cookie_name(), 'cookiePath' => bms_session_cookie_path()]);
            PHP, ['name' => $name]) + ['base' => bts_site($site)['base']];
    }
    bts_run($site = $root, "bms_set_setting('pwa_enabled', '1');\nbms_set_setting('pwa_share_target_enabled', '1');\nbts_out(true);");
    bts_check($installs['root']['postId'] === $installs['blog']['postId'] && $installs['root']['cookie'] !== $installs['blog']['cookie'], 'Each install has a post of the same id (' . $installs['root']['postId'] . ') and its own sign-in cookie (' . $installs['root']['cookie'] . ', ' . $installs['blog']['cookie'] . ')');

    // One server answers for both: /blog and below from the /blog install,
    // through its own router, the rest from the root install.
    if (!symlink(bts_site($blog)['root'], bts_site($root)['docroot'] . '/blog')) {
        throw new RuntimeException('Could not place the /blog install below the root install.');
    }
    $router = bts_temp_file('two-installs-router', '.php');
    file_put_contents($router, "<?php\n// Two disposable installs at one address: /blog and below from one, the rest from the other.\n"
        . "\$requested = rawurldecode((string)parse_url((string)\$_SERVER['REQUEST_URI'], PHP_URL_PATH));\n"
        . "\$router = \$requested === '/blog' || str_starts_with(\$requested, '/blog/') ? " . var_export(bts_site($blog)['router'], true) . ' : ' . var_export(bts_site($root)['router'], true) . ";\n"
        . "return require \$router;\n");
    $command = bts_site($root)['command'];
    $command[count($command) - 1] = $router;
    $address = bts_site($root)['address'];
    bts_start($command, bts_site($root)['root'] . '/http.log', bts_site($root)['root'], array_merge(getenv(), ['PHP_CLI_SERVER_WORKERS' => '4']), $address);
    if (!bts_wait_for_address($address)) {
        throw new RuntimeException('The server for the two installs did not start.');
    }
    // The root install answers at /alias too, a second folder name for it.
    if (!symlink(bts_site($root)['root'], bts_site($root)['docroot'] . '/alias')) {
        throw new RuntimeException('Could not give the root install a second folder name.');
    }

    @mkdir($report, 0700, true);
    $log = $report . '/browser.log';
    $run = bts_command(['node', __DIR__ . '/browser-copies-installs-browser-test.cjs', bts_site($root)['origin'], BTS_OWNER_PASSWORD, $report, (string)json_encode($installs, JSON_UNESCAPED_SLASHES)], $log, 240);
    @unlink(bts_site($root)['docroot'] . '/alias');
    $result = json_decode((string)@file_get_contents($report . '/results.json'), true) ?: [];
    $points = is_array($result['points'] ?? null) ? $result['points'] : [];
    $expected = ['signed-in', 'composers-kept', 'quick-edits-kept', 'root-restored', 'blog-restored', 'blog-signed-out', 'root-signed-out', 'root-after-earlier-copies', 'blog-after-earlier-copies', 'alias-kept', 'alias-signed-out', 'alias-open-signed-out', 'alias-closed-signed-out', 'kept-beside-share', 'share-posted', 'kept-posted', 'two-kept', 'token-read'];
    if (!bts_check($run['status'] === 0 && array_keys($points) === $expected, 'Chrome completed every step' . ($run['timed_out'] ? ', and was stopped after 240 seconds' : '') . ' (' . implode(', ', array_keys($points)) . ')')) {
        fwrite(STDOUT, (string)@file_get_contents($log));
    }

    $id = $installs['root']['postId'];
    $keys = [
        'root composer' => 'bonumark-autosave:/:composer',
        'blog composer' => 'bonumark-autosave:/blog/:composer',
        'root Quick edit' => 'bonumark-autosave:/:quick-edit:' . $id,
        'blog Quick edit' => 'bonumark-autosave:/blog/:quick-edit:' . $id,
        'root editor' => (string)($result['editorKeys']['root'] ?? 'missing'),
        'blog editor' => (string)($result['editorKeys']['blog'] ?? 'missing'),
    ];
    // The copies an earlier version kept, under keys with no path.
    $earlier = ['composer' => 'bonumark-autosave:composer', 'Quick edit' => 'bonumark-autosave:quick-edit:' . $id];
    $earlierTexts = ['composer' => 'An earlier version\'s composer text.', 'Quick edit' => 'An earlier version\'s Quick edit text.'];
    $texts = [
        'root composer' => 'Root composer text.', 'blog composer' => 'Blog composer text.',
        'root Quick edit' => 'Root Quick edit text.', 'blog Quick edit' => 'Blog Quick edit text.',
    ];
    /** The copies (bonumark-autosave: keys) at a point, with their values. */
    $copies = static function (string $point) use ($points): array {
        $local = is_array($points[$point]['local'] ?? null) ? $points[$point]['local'] : [];
        $found = array_filter($local, static fn($key): bool => str_starts_with((string)$key, 'bonumark-autosave:'), ARRAY_FILTER_USE_KEY);
        ksort($found);
        return $found;
    };
    $show = static fn(array $copies): string => $copies === [] ? 'none' : implode(', ', array_keys($copies));
    /** Whether the copy under $key holds $text. */
    $holds = static fn(array $copies, string $key, string $text): bool => isset($copies[$key]) && str_contains((string)$copies[$key], $text);

    bts_check(str_starts_with($keys['root editor'], 'bonumark-autosave:/admin/edit.php:') && str_starts_with($keys['blog editor'], 'bonumark-autosave:/blog/admin/edit.php:'), 'Each install\'s editor names the key its copy of the post goes under, with the path of its Admin page (' . $keys['root editor'] . ', ' . $keys['blog editor'] . ')');

    $kept = $copies('composers-kept');
    foreach (['root composer', 'blog composer'] as $copy) {
        bts_check(str_starts_with((string)($points['composers-kept']['notices'][$copy] ?? ''), 'You are signed out, so this was not posted.') && str_contains((string)($points['composers-kept']['notices'][$copy] ?? ''), 'this browser keeps your text'), 'Signed out of its install, the ' . $copy . ' says the browser keeps the text ("' . ($points['composers-kept']['notices'][$copy] ?? '') . '")');
        bts_check($holds($kept, $keys[$copy], $texts[$copy]), 'The ' . $copy . '\'s text is kept under ' . $keys[$copy] . ' (' . $show($kept) . ')');
    }
    $kept = $copies('quick-edits-kept');
    foreach (['root Quick edit', 'blog Quick edit'] as $copy) {
        bts_check(str_starts_with((string)($points['quick-edits-kept']['notices'][$copy] ?? ''), 'You are signed out, so your edit was not saved.') && str_contains((string)($points['quick-edits-kept']['notices'][$copy] ?? ''), 'this browser keeps it'), 'Signed out of its install, the ' . $copy . ' says the browser keeps the edit ("' . ($points['quick-edits-kept']['notices'][$copy] ?? '') . '")');
        bts_check($holds($kept, $keys[$copy], $texts[$copy]), 'The ' . $copy . '\'s text is kept under ' . $keys[$copy] . ' (' . $show($kept) . ')');
    }
    bts_check($holds($kept, $keys['root composer'], $texts['root composer']) && $holds($kept, $keys['blog composer'], $texts['blog composer']), 'Both composers\' texts are still kept once both Quick edits have kept theirs');

    foreach (['root' => 'blog', 'blog' => 'root'] as $install => $other) {
        $seen = is_array($points[$install . '-restored'] ?? null) ? $points[$install . '-restored'] : [];
        $label = $install === 'root' ? 'the root install' : 'the /blog install';
        bts_check(($seen['composer'] ?? '') === $texts[$install . ' composer'] && str_starts_with((string)($seen['composerNote'] ?? ''), 'Restored the text you were writing'), 'Signed in again, ' . $label . '\'s composer puts back its own text, not the other install\'s ("' . ($seen['composer'] ?? '') . '")');
        $quick = (string)($seen['quickEdit'] ?? '');
        bts_check(($seen['quickEditOpen'] ?? false) === true && str_contains($quick, $texts[$install . ' Quick edit']) && !str_contains($quick, $texts[$other . ' Quick edit']) && str_contains($quick, 'First paragraph of the ' . $install . ' post.'), 'Signed in again, ' . $label . '\'s Quick edit of post ' . $id . ' opens with its own edit, not the other install\'s ("' . trim(preg_replace('/\s+/', ' ', $quick) ?? '') . '")');
    }

    $before = $copies('blog-restored');
    bts_check(count(array_intersect_key($before, array_flip(array_merge(array_values($keys), array_values($earlier))))) === 8 && $holds($before, $earlier['composer'], $earlierTexts['composer']) && $holds($before, $earlier['Quick edit'], $earlierTexts['Quick edit']), 'Before signing out, the browser holds both installs\' copies and the two an earlier version kept, which neither install, keeping copies of its own, took over (' . $show($before) . ')');
    $after = $copies('blog-signed-out');
    $rootKeys = [$keys['root composer'], $keys['root Quick edit'], $keys['root editor']];
    $blogKeys = [$keys['blog composer'], $keys['blog Quick edit'], $keys['blog editor']];
    bts_check(($points['blog-signed-out']['blogSignedIn'] ?? true) === false, 'Signing out from the /blog install\'s Admin signs the browser out of /blog');
    bts_check(array_intersect($blogKeys, array_keys($after)) === [], 'Signing out of /blog deletes the copies /blog keeps: its composer\'s, Quick edit\'s and editor\'s (' . $show($after) . ')');
    bts_check(array_values(array_intersect($rootKeys, array_keys($after))) === $rootKeys && ($after[$keys['root composer']] ?? null) === ($before[$keys['root composer']] ?? 'missing'), 'Signing out of /blog keeps every copy the root install keeps (' . $show($after) . ')');
    bts_check(($points['blog-signed-out']['rootSignedIn'] ?? false) === true, 'Signing out of /blog keeps the browser signed in to the root install');
    bts_check(array_intersect(array_values($earlier), array_keys($after)) === [], 'A sign-out deletes the copies an earlier version kept under keys with no path, ' . implode(' and ', $earlier));
    $after = $copies('root-signed-out');
    bts_check(($points['root-signed-out']['rootSignedIn'] ?? true) === false && $after === [], 'Signing out of the root install then deletes its copies (' . $show($after) . ')');

    // An earlier version's copies again, with no install keeping copies of
    // its own: the root, opened first, takes them over.
    $seen = is_array($points['root-after-earlier-copies'] ?? null) ? $points['root-after-earlier-copies'] : [];
    bts_check(($seen['composer'] ?? '') === $earlierTexts['composer'] && str_starts_with((string)($seen['composerNote'] ?? ''), 'Restored the text you were writing'), 'With no copy of its own, the root install\'s composer puts back the text an earlier version kept under ' . $earlier['composer'] . ' ("' . ($seen['composer'] ?? '') . '")');
    bts_check(($seen['quickEditOpen'] ?? false) === true && str_contains((string)($seen['quickEdit'] ?? ''), $earlierTexts['Quick edit']) && str_starts_with((string)($seen['quickEditStatus'] ?? ''), 'Restored the edit you were writing'), 'With no copy of its own, the root install\'s Quick edit of post ' . $id . ' opens with the edit an earlier version kept under ' . $earlier['Quick edit'] . ' ("' . trim(preg_replace('/\s+/', ' ', (string)($seen['quickEdit'] ?? '')) ?? '') . '", "' . ($seen['quickEditStatus'] ?? '') . '")');
    $took = $copies('root-after-earlier-copies');
    $rootOwn = [$keys['root composer'], $keys['root Quick edit']];
    sort($rootOwn);
    bts_check(array_keys($took) === $rootOwn && $holds($took, $keys['root composer'], $earlierTexts['composer']) && $holds($took, $keys['root Quick edit'], $earlierTexts['Quick edit']), 'The root install keeps them under its own keys from then on, and the keys with no path are gone (' . $show($took) . ')');
    $seen = is_array($points['blog-after-earlier-copies'] ?? null) ? $points['blog-after-earlier-copies'] : [];
    bts_check(($seen['composer'] ?? 'missing') === '' && ($seen['composerNote'] ?? 'missing') === '' && ($seen['quickEditOpen'] ?? true) === false && !str_contains((string)($seen['quickEdit'] ?? $earlierTexts['Quick edit']), $earlierTexts['Quick edit']), 'The /blog install, opened next, puts back neither: its composer opens empty and its Quick edit stays closed');
    bts_check($copies('blog-after-earlier-copies') === $took, 'The root install still keeps both once /blog has opened its composer and Quick edit (' . $show($copies('blog-after-earlier-copies')) . ')');

    // The root install opened through a second folder name, /alias.
    $aliasKey = (string)($result['editorKeys']['alias'] ?? 'missing');
    $kept = $copies('alias-kept');
    $note = 'bonumark-sign-out-every-copy:/';
    bts_check(str_starts_with($aliasKey, 'bonumark-autosave:/alias/admin/edit.php:') && isset($kept[$aliasKey]) && ($points['alias-kept']['local'][$note] ?? null) === '1',
        'Opened through a second folder name, /alias, the root install\'s editor keeps its copy under that folder\'s path, and its page notes that the next sign-out deletes every copy (' . $aliasKey . '; ' . $show($kept) . ')');
    $after = $copies('alias-signed-out');
    bts_check(($points['alias-signed-out']['rootSignedIn'] ?? true) === false && $after === [] && !array_key_exists($note, (array)($points['alias-signed-out']['local'] ?? [])),
        'Signing out of the root from its own Admin then deletes every copy, the one under /alias included, and the note (' . $show($after) . ')');
    $kept = $copies('alias-open-signed-out');
    bts_check(($points['alias-open-signed-out']['rootSignedIn'] ?? true) === false && ($points['alias-open-signed-out']['noted'] ?? false) === true && array_keys($kept) === [$aliasKey],
        'With the editor through /alias left open in a second tab, signing out of the root in the first deletes the note, that tab\'s page notes it again, and its editor keeps a copy (' . $show($kept) . ')');
    $after = $copies('alias-closed-signed-out');
    bts_check(($points['alias-closed-signed-out']['rootSignedIn'] ?? true) === false && $after === [] && !array_key_exists($note, (array)($points['alias-closed-signed-out']['local'] ?? [])),
        'With that tab closed, signing in to the root and out again deletes that copy and the note (' . $show($after) . ')');

    foreach ($expected as $point) {
        bts_check(($points[$point]['local']['another-application:setting'] ?? null) === 'keep me', 'At ' . $point . ', another application\'s key is untouched');
    }

    // Kept texts beside others.
    $seen = static fn(string $point): array => [(string)($points[$point]['composer'] ?? '(missing)'), (string)($points[$point]['composerNote'] ?? '(missing)')];
    bts_check_same($seen('kept-beside-share'), ['Shared from the phone.', 'This browser still keeps a text you wrote while you were signed out. It comes back once this one is posted or discarded.'], 'A composer holding a share says that a kept text waits');
    bts_check($seen('share-posted')[0] === 'Written while signed out.' && $holds($copies('share-posted'), $keys['root composer'], 'Written while signed out.'), 'Posting the share keeps the other text, which comes back ("' . $seen('share-posted')[0] . '")');
    bts_check($seen('kept-posted')[0] === '' && !isset($copies('kept-posted')[$keys['root composer']]), 'Once it is posted, edited, its copy is gone (' . $show($copies('kept-posted')) . ')');
    bts_check($holds($copies('two-kept'), $keys['root composer'], 'First kept text.') && $holds($copies('two-kept'), $keys['root composer'], 'Second shared text.'), 'A second kept text joins the first (' . ($copies('two-kept')[$keys['root composer']] ?? 'none') . ')');
    bts_check(($points['token-read']['notice'] ?? false) === true, 'A notice waits past a script that reads an Admin page for its form token');

    $pageErrors = array_values(array_filter(explode("\n", (string)@file_get_contents($log)), static fn(string $line): bool => str_starts_with($line, 'PAGE ERROR')));
    bts_check($pageErrors === [], 'No page reported a script error (' . ($pageErrors === [] ? 'none' : implode(' | ', $pageErrors)) . ')');
});

bts_section('Off its base path, signing out deletes every copy', static function () use ($source): void {
    // The editor's copies carry the path the web server gives its Admin
    // page, and the composer's and Quick edit's the install's base path.
    // Where the base path was changed by hand to name another folder, the
    // pages a sign-out lands on say so, and assets/sign-out.js deletes every
    // copy, as before copies carried a path (scripts/sign-out-copies-test.js
    // checks the script).
    $site = bts_site_start(['source' => $source]);
    $owner = bts_login($site);
    /** The attributes of each page's sign-out script, after its address. */
    $attributes = static function (bool $admin) use ($site, &$owner): array {
        $found = [];
        $pages = ['the sign-in page' => '/admin/login.php', 'the account page' => '/account.php'] + ($admin ? ['an Admin page' => '/admin/index.php'] : []);
        foreach ($pages as $page => $path) {
            $signedOut = [];
            $response = $page === 'an Admin page' ? bts_request($site, $path, $owner) : bts_request($site, $path, $signedOut);
            $found[$page] = preg_match('#<script src="[^"]*assets/sign-out\.js[^"]*"([^>]*)>#', (string)$response['body'], $match) === 1 ? trim($match[1]) : 'missing';
        }
        return $found;
    };
    $at = $attributes(true);
    bts_check($at === ['the sign-in page' => 'defer', 'the account page' => 'defer', 'an Admin page' => 'defer'],
        'At its base path, the sign-in page, the account page and the Admin load the sign-out script with no data-every-copy (' . bts_show($at) . ')');
    $settings = '`' . bts_site($site)['prefix'] . 'settings`';
    bts_pdo()->exec('INSERT INTO ' . $settings . " (setting_key, setting_value, updated_at) VALUES ('base_path', '/elsewhere', NOW()) ON DUPLICATE KEY UPDATE setting_value = '/elsewhere', updated_at = NOW()");
    $off = $attributes(false);
    bts_check($off === ['the sign-in page' => 'data-every-copy="/elsewhere/" defer', 'the account page' => 'data-every-copy defer'],
        'With a base path that names another folder, the sign-in page and the account page, where a sign-out lands, mark it data-every-copy, and the sign-in page, which loads it from its own folder, names the site\'s (' . bts_show($off) . ')');
});

if (!$keepReport) {
    bts_remove_tree($report);
}
bts_finish('Browser copies of two installs test');
