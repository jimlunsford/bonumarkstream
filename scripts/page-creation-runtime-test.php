<?php
/**
 * Failure-atomic Page creation against a disposable database and HTTP fixture
 * (scripts/fixtures/disposable-site.php).
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 * Application files, sessions and the loopback HTTP server are temporary.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$site = bts_site_start([
    'timezone' => 'America/Indiana/Indianapolis',
    'config' => ['site_name' => 'Page Lifecycle Fixture', 'site_tagline' => 'Saved tagline', 'site_admin_email' => 'saved@example.test'],
    'accounts' => ['commenter' => 'commenter'],
    'serve' => false,
]);
$base = bts_site($site)['base'];
$prefix = bts_site($site)['prefix'];
$root = bts_site($site)['root'];

copy(__DIR__ . '/fixtures/page-creation-test-support.php', $root . '/_bonumark_stream/app/page-creation-test-support.php');
$databasePath = $root . '/_bonumark_stream/app/database.php';
$database = (string)file_get_contents($databasePath);
$database = str_replace('<?php', "<?php\nrequire_once __DIR__ . '/page-creation-test-support.php';", $database);
$database = str_replace(['$pdo = new PDO($dsn, ', 'return new PDO(bms_db_dsn($db), '], ['$pdo = new BmsPageCreationTestPDO($dsn, ', 'return new BmsPageCreationTestPDO(bms_db_dsn($db), '], $database);
file_put_contents($databasePath, $database);
require $root . '/_bonumark_stream/app/database.php';
$pdo = bms_db();
// However the test ends, end its own open transaction first, such as one a
// failed check leaves: the harness drops the tables from another connection.
bts_on_cleanup(static function () use ($pdo): void {
    BmsPageCreationTestPDO::$cleanupFault = '';
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
});
bts_server_launch($site);
bts_expect(bts_site_answers($site), 'Isolated loopback server starts');
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

$guest = [];
$sessions = [];
foreach (['owner', 'commenter'] as $username) {
    $login = bts_sign_in($site, $username);
    bts_expect($login['response']['status'] === 302, ucfirst($username) . ' fixture authenticates through real login');
    $sessions[$username] = $login['cookies'];
}

require_once $root . '/_bonumark_stream/app/pages.php';
$_SESSION['bms_logged_in'] = true;
$_SESSION['bms_user_id'] = 1;
$_SESSION['bms_install'] = bms_session_install_fingerprint();
$owner = $sessions['owner'];
$csrf = bts_token(bts_request($site, '/admin/pages.php', $owner)['body']);
$snapshot = static function () use ($pdo, $prefix): array {
    $out = [];
    foreach (['posts', 'trash', 'terms', 'post_terms', 'revisions', 'settings', 'media'] as $table) {
        // The scheduled-task check runs on the owner's Admin page loads, at
        // most once every 30 seconds, and records its own run in these five
        // settings, and each write to a post stores a new sitemap_edition.
        // Every other setting must stay as it was.
        $where = $table === 'settings' ? " WHERE setting_key NOT IN ('scheduled_tasks_last_run_at', 'scheduled_tasks_last_source', 'scheduled_tasks_last_status', 'scheduled_tasks_last_message', 'scheduled_posts_last_due_check', 'sitemap_edition')" : '';
        $rows = array_map('serialize', $pdo->query("SELECT * FROM `{$prefix}{$table}`" . $where)->fetchAll());
        sort($rows); $out[$table] = $rows;
    }
    return $out;
};
$activeRow = static function (string $slug, string $status) use ($pdo, $prefix): ?array {
    $s = $pdo->prepare("SELECT * FROM `{$prefix}posts` WHERE post_type='page' AND slug=? AND status=?"); $s->execute([$slug, $status]); return $s->fetch() ?: null;
};

$negative = in_array('--baseline', $argv, true);
$fields = static fn(string $slug, string $status): array => ['page_title' => 'Page ' . $slug, 'page_slug' => $slug, 'body_markdown' => 'Synthetic **body**.', 'page_date' => '2024-02-29', 'csrf_token' => $csrf, 'page_submit_action' => $status === 'published' ? 'publish' : 'draft'];
$makePage = static fn(string $slug, string $status): array => bms_parse_markdown_string("---\ntitle: Page $slug\nslug: $slug\nstatus: $status\ncontent_type: page\ncategory: New category $slug\ntags: Existing tag, New tag $slug\ndate: 2024-02-29\ncustom_key: preserved\n---\nSynthetic **body**.\n");
bms_get_or_create_term('tag', 'Existing tag');
foreach (['draft', 'published'] as $status) {
    foreach (['runtime', 'http'] as $entry) {
        $slug = 'failure-' . $entry . '-' . $status;
        $before = $snapshot();
        if ($entry === 'runtime') {
            BmsPageCreationTestPDO::$fault = 'terms-after';
            $error = null;
            try { bms_insert_new_page($makePage($slug, $status), $status === 'draft' ? 'pages/drafts' : 'pages/published', $slug . '.md', 1); } catch (Throwable $e) { $error = $e; }
            bts_expect($error !== null && BmsPageCreationTestPDO::$fault === '', 'Runtime injection reached after first association and reports failure');
            $response = ['error' => $error->getMessage()];
        } else {
            file_put_contents($root . '/_bonumark_stream/app/creation-fault', 'terms-after');
            $response = bts_request($site, '/admin/page-new.php', $owner, $fields($slug, $status));
            // The form comes back with what was sent (Work 85A).
            $back = (string)parse_url($response['location'], PHP_URL_PATH) . '?' . (string)parse_url($response['location'], PHP_URL_QUERY);
            $returned = $negative ? $response : bts_request($site, $back, $owner);
            bts_expect($returned['status'] === 200 && str_contains($returned['body'], 'Page creation failed.') && ($negative ? $response['location'] === '' : $response['status'] === 302 && str_contains($back, '/admin/page-new.php?typed=') && str_contains($returned['body'], 'Synthetic **body**.')), 'Real New Page handler reports failure without success');
            bts_expect(!is_file($root . '/_bonumark_stream/app/creation-fault'), 'HTTP fault consumed in disposable PDO');
        }
        $after = $snapshot();
        $row = $activeRow($slug, $status);
        $delta = [];
        foreach ($before as $table => $rows) { $delta[$table] = array_values(array_diff($after[$table], $rows)); }
        fwrite(STDOUT, json_encode(['mode' => $negative ? 'baseline' : 'corrected', 'entry' => $entry, 'status' => $status, 'failure' => 'after category association', 'before_counts' => array_map('count', $before), 'after_counts' => array_map('count', $after), 'surviving_changes' => $delta, 'response' => array_diff_key($response, ['body' => true])], JSON_UNESCAPED_SLASHES) . "\n");
        bts_expect($negative ? $row !== null && $before !== $after : $row === null && $before === $after, $negative ? 'Baseline defect demonstrated: partial Page and term work survives' : 'Complete rollback preserves all pre-operation state');
        $retry = bts_request($site, '/admin/page-new.php', $owner, $fields($slug, $status));
        // The Page editor's address names the Page by its id (Work 65F); the baseline's named its file.
        $created = $activeRow($slug . ($negative ? '-2' : ''), $status);
        $named = $negative ? str_contains($retry['location'], 'file=' . $slug . '-2.md') : str_ends_with($retry['location'], '/admin/page-edit.php?id=' . (int)($created['id'] ?? 0));
        bts_expect($retry['status'] === 302 && $created !== null && $named, $negative ? 'Baseline HTTP retry creates a suffixed Page and leaves the partial original' : 'Retry succeeds after complete rollback');
        fwrite(STDOUT, json_encode(['retry' => $slug, 'http_status' => $retry['status'], 'location' => $retry['location']]) . "\n");
    }
}
if (!$negative) {
    $observer = new PDO('mysql:host=' . getenv('BMS_DB_HOST') . ';dbname=' . getenv('BMS_DB_NAME') . ';charset=utf8mb4', getenv('BMS_DB_USER'), getenv('BMS_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    $visible = static function (string $slug) use ($observer, $prefix): int {
        $s = $observer->prepare("SELECT COUNT(*) FROM `{$prefix}posts` WHERE slug=?"); $s->execute([$slug]); return (int)$s->fetchColumn();
    };
    $sentinel = static function () use ($observer, $prefix): string { return (string)$observer->query("SELECT setting_value FROM `{$prefix}settings` WHERE setting_key='site_tagline'")->fetchColumn(); };
    foreach (['draft','published'] as $status) {
        $slug = 'fidelity-' . $status; $page = $makePage($slug, $status);
        $section = $status === 'draft' ? 'pages/drafts' : 'pages/published';
        $id = bms_insert_new_page($page, $section, $slug . '.md', 2);
        $row = $activeRow($slug, $status);
        bts_expect($id === (int)$row['id'] && $visible($slug) === 1 && !$pdo->inTransaction(), $status . ': strict identity committed and independently visible');
        bts_expect($row['content_body'] === $page['body'] && json_decode($row['content_front_matter'], true) === bms_content_front_matter_for_database($page), $status . ': body and complete front matter fidelity');
        bts_expect((int)$row['author_id'] === 2 && $row['date_published'] === '2024-02-29' && ($row['published_at'] !== null) === ($status === 'published') && $row['created_at'] !== '' && $row['updated_at'] !== '', $status . ': author, date and timestamp semantics');
        $s = $pdo->prepare("SELECT t.name FROM `{$prefix}terms` t JOIN `{$prefix}post_terms` pt ON pt.term_id=t.id WHERE pt.post_id=? ORDER BY t.name"); $s->execute([$id]);
        $names = ['New category ' . $slug, 'Existing tag', 'New tag ' . $slug]; sort($names);
        bts_expect($s->fetchAll(PDO::FETCH_COLUMN) === $names, $status . ': existing and new category/tag associations');
        // Duplicate INSERT IGNORE legitimately reports zero affected rows.
        bms_sync_post_terms($id, array_replace($page, ['tags' => ['Existing tag', 'Existing tag']]));
        bts_expect((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}post_terms` WHERE post_id=$id")->fetchColumn() === 2, 'Duplicate association remains a valid INSERT IGNORE outcome');
        $listing = bts_request($site, '/admin/pages.php?status=' . $status, $owner);
        $edit = bts_request($site, '/admin/page-edit.php?id=' . $id, $owner);
        bts_expect(str_contains($listing['body'], $page['title']) && $edit['status'] === 200 && str_contains($edit['body'], 'Synthetic'), $status . ': Admin discovery and editing');
        $public = bts_request($site, '/page.php?slug=' . $slug, $guest);
        bts_expect($status === 'published' ? $public['status'] === 200 && str_contains($public['body'], 'Synthetic') : $public['status'] === 404, $status . ': public visibility contract');
    }
    foreach ([false,true] as $nested) {
        foreach (['draft','published'] as $status) {
            $faults = ['insert-before','insert-after','insert-false','lookup-prepare-false','lookup-false','lookup-fetch-false','lookup-throw','term-false','term-after','clear-false','terms-after','association-false','association-after'];
            $faults = array_merge($faults, $nested ? ['savepoint-false','release-false'] : ['begin-false','commit-false','commit-throw']);
            foreach ($faults as $fault) {
                $slug = ($nested ? 'nested-' : 'owned-') . $status . '-' . $fault;
                $section = $status === 'draft' ? 'pages/drafts' : 'pages/published';
                $page = $makePage($slug, $status); $oldSentinel = $sentinel();
                if ($nested) { $pdo->beginTransaction(); $pdo->exec("UPDATE `{$prefix}settings` SET setting_value='$slug' WHERE setting_key='site_tagline'"); }
                $before = $snapshot(); BmsPageCreationTestPDO::$fault = $fault; $error = null; BmsPageCreationTestPDO::$reached = []; BmsPageCreationTestPDO::$savepoints = [];
                try { bms_insert_new_page($page, $section, $slug . '.md', 1); } catch (Throwable $e) { $error = $e; }
                bts_expect($error !== null && BmsPageCreationTestPDO::$reached === [$fault], "$slug: intended failure boundary reached, no success");
                bts_expect($snapshot() === $before && $visible($slug) === 0, "$slug: all operation writes rolled back, unrelated/shared state preserved");
                bts_expect($pdo->inTransaction() === $nested, "$slug: correct transaction ownership");
                if ($nested) {
                    if ($fault !== 'savepoint-false') {
                        $missing = null;
                        try { $pdo->exec('ROLLBACK TO SAVEPOINT ' . end(BmsPageCreationTestPDO::$savepoints)); } catch (PDOException $e) { $missing = $e; }
                        bts_expect($missing !== null && ($missing->errorInfo[1] ?? 0) === 1305, "$slug: operation savepoint was released during cleanup");
                    }
                    bts_expect($sentinel() === $oldSentinel, "$slug: outer sentinel not yet visible to independent connection");
                    $pdo->commit();
                    bts_expect($sentinel() === $slug, "$slug: caller can commit its earlier sentinel after recoverable failure");
                }
                $id = bms_insert_new_page($page, $section, $slug . '.md', 1);
                bts_expect($id > 0 && $visible($slug) === 1 && !$pdo->inTransaction(), "$slug: same valid operation retries successfully");
            }
        }
    }
    $before = $snapshot(); $pdo->beginTransaction(); BmsPageCreationTestPDO::$savepoints = [];
    bms_insert_new_page($makePage('outer-success', 'draft'), 'pages/drafts', 'outer-success.md', 1);
    bts_expect($pdo->inTransaction() && $activeRow('outer-success','draft') !== null && $visible('outer-success') === 0, 'Nested success leaves caller open and uncommitted');
    bms_insert_new_page($makePage('outer-success-second', 'draft'), 'pages/drafts', 'outer-success-second.md', 1);
    bts_expect(count(array_unique(BmsPageCreationTestPDO::$savepoints)) === 2, 'Nested operations use unique savepoint names');
    foreach (BmsPageCreationTestPDO::$savepoints as $savepoint) {
        $missing = null;
        try { $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint); } catch (PDOException $e) { $missing = $e; }
        bts_expect($missing !== null && ($missing->errorInfo[1] ?? 0) === 1305, 'Successful operation releases its savepoint before returning');
    }
    $pdo->rollBack();
    bts_expect($snapshot() === $before && $visible('outer-success') === 0, 'Caller rollback reverses successful creation including all terms');
    foreach (['rollback-false','rollback-savepoint-false','cleanup-release-false'] as $cleanup) {
        $nested = $cleanup !== 'rollback-false'; $before = $snapshot();
        if ($nested) { $pdo->beginTransaction(); }
        BmsPageCreationTestPDO::$fault = 'terms-after'; BmsPageCreationTestPDO::$cleanupFault = $cleanup; BmsPageCreationTestPDO::$reached = []; $error = null;
        try { bms_insert_new_page($makePage($cleanup,'draft'), 'pages/drafts', $cleanup . '.md', 1); } catch (Throwable $e) { $error = $e; }
        bts_expect($error !== null && $error->getPrevious() !== null && str_contains($error->getPrevious()->getMessage(), 'Page creation cleanup failed:') && $error->getPrevious()->getPrevious() !== null && str_contains($error->getPrevious()->getPrevious()->getMessage(), 'terms-after') && in_array($cleanup, BmsPageCreationTestPDO::$reached, true), "$cleanup: original error and reached cleanup failure remain observable");
        bts_expect(str_starts_with($error->getMessage(), 'Page creation failed. Its changes') && str_ends_with($error->getMessage(), 'Check Pages before trying again.') && !str_contains($error->getMessage(), 'terms-after'), "$cleanup: the owner-facing message names no internal failure");
        bts_expect($pdo->inTransaction(), "$cleanup: no false commit after cleanup failure");
        $pdo->rollBack(); bts_expect($snapshot() === $before, "$cleanup: explicit caller recovery rolls back uncertain cleanup");
    }
    $before = $snapshot(); $pdo->beginTransaction();
    $pdo->exec("UPDATE `{$prefix}settings` SET setting_value='Will be invalidated' WHERE setting_key='site_tagline'");
    BmsPageCreationTestPDO::$fault = 'transaction-lost'; $error = null;
    try { bms_insert_new_page($makePage('invalidated','draft'), 'pages/drafts', 'invalidated.md', 1); } catch (Throwable $e) { $error = $e; }
    bts_expect($error !== null && str_contains($error->getMessage(), 'verify its outcome') && $error->getPrevious() !== null && !$pdo->inTransaction() && $snapshot() === $before, 'Transaction-wide rollback is reported without claiming caller sentinel preservation');
    foreach (['guest','commenter','missing-csrf','invalid-csrf'] as $actor) {
        $cookies = $actor === 'guest' ? [] : ($actor === 'commenter' ? $sessions['commenter'] : $owner);
        $form = $fields('protected-' . $actor, 'published');
        if ($actor === 'missing-csrf') { unset($form['csrf_token']); }
        if ($actor === 'invalid-csrf') { $form['csrf_token'] = 'invalid'; }
        $before = $snapshot(); $response = bts_request($site, '/admin/page-new.php', $cookies, $form);
        bts_expect($response['status'] === ($actor === 'guest' ? 302 : 403) && $snapshot() === $before, "$actor: rejected without writes");
    }
    $before = $snapshot();
    // Use a disposable column rename, not a trigger that needs SUPER
    // on binary-logged MySQL. This still fails the real association SQL.
    $pdo->exec("ALTER TABLE `{$prefix}post_terms` RENAME COLUMN is_primary TO creation_test_unavailable_column");
    try {
        $response = bts_request($site, '/admin/page-new.php', $owner, $fields('native-association-failure','published'));
    } finally {
        $pdo->exec("ALTER TABLE `{$prefix}post_terms` RENAME COLUMN creation_test_unavailable_column TO is_primary");
    }
    $returned = bts_request($site, (string)parse_url($response['location'], PHP_URL_PATH) . '?' . (string)parse_url($response['location'], PHP_URL_QUERY), $owner);
    bts_expect($response['status'] === 302 && str_contains($returned['body'], 'Page creation failed.') && $snapshot() === $before, 'Native database association failure reaches HTTP error feedback and rolls back all writes');
    $retry = bts_request($site, '/admin/page-new.php', $owner, $fields('native-association-failure','published'));
    $created = $activeRow('native-association-failure', 'published');
    bts_expect($retry['status'] === 302 && $created !== null && str_ends_with($retry['location'], '/admin/page-edit.php?id=' . (int)$created['id']), 'Native database failure retries successfully with original slug');
    foreach (['page_title','body_markdown'] as $key) {
        $before = $snapshot(); $form = $fields('invalid-form','draft'); $form[$key] = '';
        $response = bts_request($site, '/admin/page-new.php', $owner, $form);
        bts_expect($response['status'] === 302 && str_contains($response['location'], 'page-new.php') && $snapshot() === $before, "$key: existing required-field validation without writes");
    }
    $startWorker = static function (array $page, string $isolation) use ($root): array {
        $marker = $root . '/worker-' . bin2hex(random_bytes(4));
        $log = $marker . '.log';
        $env = array_merge(getenv(), ['BMS_CREATION_WORKER_MARKER' => $marker]);
        $worker = bts_start([PHP_BINARY, $root . '/_bonumark_stream/app/page-creation-test-support.php', '--worker', $root, base64_encode(json_encode($page)), $isolation], $log, $root, $env, '--worker', $log . '.err');
        return ['process' => $worker, 'marker' => $marker, 'log' => $log];
    };
    $finishWorker = static function (array $worker): array {
        if (bts_wait($worker['process'], 8) === null) { throw new RuntimeException('Worker did not complete.'); }
        $text = trim((string)file_get_contents($worker['log']));
        $result = json_decode($text, true);
        if (!is_array($result)) { throw new RuntimeException('Worker returned no result: ' . $text . file_get_contents($worker['log'] . '.err')); }
        return $result;
    };
    $awaitBlocked = static function (array $worker, string $verb) use ($pdo): void {
        $deadline = microtime(true) + 3; $info = '';
        do {
            if (is_file($worker['marker'])) {
                $marker = json_decode((string)file_get_contents($worker['marker']), true);
                if (is_array($marker)) {
                    $s = $pdo->prepare('SELECT INFO FROM information_schema.PROCESSLIST WHERE ID=?');
                    $s->execute([$marker['connection']]); $info = (string)$s->fetchColumn();
                    if (str_starts_with($info, $verb)) { break; }
                }
            }
            if (microtime(true) > $deadline) { throw new RuntimeException('Independent worker never reached its blocked database statement.'); }
            usleep(10000);
        } while (true);
        usleep(100000);
        bts_expect(proc_get_status($worker['process'])['running'], 'Independent connection remains blocked until transaction completes');
        fwrite(STDOUT, json_encode(['concurrent_wait' => $verb, 'statement' => $info]) . "\n");
    };

    foreach (['REPEATABLE READ','READ COMMITTED'] as $isolation) {
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL ' . $isolation);
        $suffix = strtolower(str_replace(' ', '-', $isolation));
        foreach (['draft','published'] as $status) {
            foreach (['commit','rollback'] as $completion) {
                $slug = 'race-' . $suffix . '-' . $status . '-' . $completion;
                $page = $makePage($slug, $status); $section = $status === 'draft' ? 'pages/drafts' : 'pages/published';
                $pdo->beginTransaction(); bms_insert_new_page($page, $section, $slug . '.md', 1);
                $saved = $activeRow($slug, $status); $before = $snapshot();
                $worker = $startWorker($page, $isolation); $awaitBlocked($worker, 'INSERT INTO ');
                $completion === 'commit' ? $pdo->commit() : $pdo->rollBack();
                $result = $finishWorker($worker);
                bts_expect($result['ok'] === ($completion === 'rollback') && !$result['transaction_open'], "$slug: competing creator follows first transaction outcome");
                bts_expect($visible($slug) === 1, "$slug: exactly one committed identity");
                if ($completion === 'commit') { bts_expect($activeRow($slug,$status) === $saved && $snapshot() === $before, "$slug: loser leaves winner and all unrelated data intact"); }
                else { bts_expect((int)$activeRow($slug,$status)['id'] === $result['id'], "$slug: waiting creator owns surviving identity after first rollback"); }
                fwrite(STDOUT, json_encode(['isolation' => $isolation, 'race' => $slug, 'worker' => $result]) . "\n");
            }
        }
        $slug = 'shared-existing-' . $suffix;
        $a = array_replace($makePage($slug . '-a','draft'), ['category' => 'Shared category', 'tags' => ['Existing tag']]);
        $b = array_replace($makePage($slug . '-b','draft'), ['category' => 'Shared category', 'tags' => ['Existing tag']]);
        bms_get_or_create_term('category','Shared category');
        $pdo->beginTransaction(); bms_insert_new_page($a, 'pages/drafts', $a['slug'] . '.md',1);
        $result = $finishWorker($startWorker($b,$isolation));
        fwrite(STDOUT, json_encode(['shared_existing_result' => $result]) . "\n");
        if ($result['ok']) {
            bts_expect($visible($b['slug']) === 1 && $visible($a['slug']) === 0, "$suffix: independent Pages share existing terms during overlap");
            $pdo->commit();
        } else {
            bts_expect(str_contains($result['error'], '1205') && !$result['transaction_open'] && $visible($b['slug']) === 0, "$suffix: shared-term lock timeout rolls losing operation back completely");
            $pdo->commit();
            $beforeRetry = $snapshot();
            $result = $finishWorker($startWorker($b,$isolation));
            bts_expect($result['ok'], "$suffix: shared-term timeout retries after winning caller commits");
            $afterRetry = $snapshot(); foreach ($beforeRetry as $table => $rows) { bts_expect(array_diff($rows,$afterRetry[$table]) === [], "$suffix: shared-term retry preserves $table"); }
        }
        bts_expect($visible($a['slug']) === 1 && $visible($b['slug']) === 1, "$suffix: both independent shared-term Pages ultimately commit");
        // Term lookup sees absence; another connection creates it before our
        // INSERT, which then uses that one (Work 76).
        $slug = 'shared-new-' . $suffix;
        $a = array_replace($makePage($slug . '-a','draft'), ['category' => $slug, 'tags' => ['Existing tag']]);
        $before = $snapshot();
        BmsPageCreationTestPDO::$beforeTermInsert = static function () use ($observer,$prefix,$slug): void {
            $statement = $observer->prepare("INSERT INTO `{$prefix}terms` (term_type,name,slug,created_at,updated_at) VALUES ('category',?,?,NOW(),NOW())");
            $statement->execute([$slug,$slug]);
            bts_expect((int)$observer->lastInsertId() > 0, 'Separate connection commits shared new term between lookup and insert');
        };
        $id = bms_insert_new_page($a, 'pages/drafts', $a['slug'] . '.md',1);
        bts_expect(BmsPageCreationTestPDO::$beforeTermInsert === null && !$pdo->inTransaction() && $visible($a['slug']) === 1, "$suffix: a Page whose new category another connection adds first is created");
        $after = $snapshot(); foreach ($before as $table => $rows) { bts_expect(array_diff($rows,$after[$table]) === [], "$suffix: shared-term race preserves original $table rows"); }
        $primary = $observer->prepare("SELECT t.slug FROM `{$prefix}post_terms` pt INNER JOIN `{$prefix}terms` t ON t.id = pt.term_id WHERE pt.post_id = ? AND pt.is_primary = 1");
        $primary->execute([$id]);
        bts_expect(count($after['terms']) === count($before['terms']) + 1 && $primary->fetchAll(PDO::FETCH_COLUMN) === [$slug], "$suffix: the Page has the category the other connection added, and there is one of it");
    }
    $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    foreach (['draft','published'] as $status) { bms_insert_new_page($makePage('cross-status-contract',$status), $status === 'draft' ? 'pages/drafts' : 'pages/published', 'cross-status-contract.md',1); }
    bts_expect($visible('cross-status-contract') === 2, 'Helper preserves existing type/slug/status uniqueness, no cross-status constraint added');

    if (getenv('BMS_CREATION_BROWSER_REPORT')) {
        $report = (string)getenv('BMS_CREATION_BROWSER_REPORT');
        $browserExit = bts_command(['node', __DIR__ . '/page-creation-browser-test.cjs', $root, $base, $report, BTS_OWNER_PASSWORD], $root . '/browser.log')['status'];
        fwrite(STDOUT, (string)file_get_contents($root . '/browser.log'));
        bts_expect($browserExit === 0, 'Real browser submission and feedback verification passes');
        foreach (['draft','published'] as $status) {
            bts_expect($visible('browser-' . $status) === 1 && $visible('browser-' . $status . '-2') === 0, $status . ': browser retry leaves exactly one requested identity');
        }
    } else {
        bts_skip('optional browser', 'BMS_CREATION_BROWSER_REPORT is unset.');
    }

}
bts_finish('Page creation ' . ($negative ? 'baseline reproduction' : 'regression'));
