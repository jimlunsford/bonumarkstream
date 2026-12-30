<?php
/**
 * Failure-atomic Page restoration against a disposable database and HTTP fixture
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

copy(__DIR__ . '/fixtures/page-restore-test-support.php', $root . '/_bonumark_stream/app/page-restore-test-support.php');
$databasePath = $root . '/_bonumark_stream/app/database.php';
$database = (string)file_get_contents($databasePath);
$database = str_replace('<?php', "<?php\nrequire_once __DIR__ . '/page-restore-test-support.php';", $database);
$database = str_replace(['$pdo = new PDO($dsn, ', 'return new PDO(bms_db_dsn($db), '], ['$pdo = new BmsPageRestoreTestPDO($dsn, ', 'return new BmsPageRestoreTestPDO(bms_db_dsn($db), '], $database);
file_put_contents($databasePath, $database);
require $root . '/_bonumark_stream/app/database.php';
$pdo = bms_db();
// However the test ends, release its own transaction first: it would keep
// the harness from dropping the tables. The harness then stops the workers.
bts_on_cleanup(static function () use ($pdo): void {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
});
$migrationCount = (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}migrations`")->fetchColumn();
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
$trashRow = static function (int $id) use ($pdo, $prefix): ?array {
    $s = $pdo->prepare("SELECT * FROM `{$prefix}trash` WHERE id=?"); $s->execute([$id]); return $s->fetch() ?: null;
};
$activeRow = static function (string $slug, string $status) use ($pdo, $prefix): ?array {
    $s = $pdo->prepare("SELECT * FROM `{$prefix}posts` WHERE post_type='page' AND slug=? AND status=?"); $s->execute([$slug, $status]); return $s->fetch() ?: null;
};
$seed = static function (string $slug, string $status = 'draft') use ($pdo, $prefix): array {
    $meta = ['title' => 'Recover ' . $slug, 'slug' => $slug, 'status' => $status, 'content_type' => 'page', 'date' => '2024-02-29', 'description' => 'Original SEO description.', 'seo_title' => 'Original search title', 'robots' => 'noindex,follow', 'tags' => ['Saved tag'], 'category' => 'Page', 'featured_media' => 'media/synthetic.jpg', 'media_gallery' => ['media/synthetic.jpg', 'media/second.jpg'], 'location_name' => 'Synthetic place', 'custom_recovery_key' => ['nested' => 'Preserve this metadata']];
    $body = "  Original **recoverable** body.\n\n![Saved image](media/synthetic.jpg)\n";
    $encoded = json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $s = $pdo->prepare("INSERT INTO `{$prefix}trash` (title,slug,original_status,original_filename,trash_filename,markdown_path,post_type,content_body,content_front_matter,content_source,content_hash,original_author_id,deleted_by,deleted_at) VALUES (?,?,?,?,?,?,'page',?,?,'database',?,2,1,'2026-11-20 12:00:00')");
    $s->execute([$meta['title'], $slug, 'page_' . $status, $slug . '.md', 'trash-' . $slug . '.md', 'content/pages/trash/' . $slug . '.md', $body, $encoded, hash('sha256', $body . "\n" . $encoded)]);
    return ['id' => (int)$pdo->lastInsertId(), 'slug' => $slug, 'status' => $status, 'meta' => $meta, 'body' => $body];
};
$verifyRestored = static function (array $f) use ($activeRow, $trashRow, $pdo, $prefix): array {
    $row = $activeRow($f['slug'], $f['status']);
    bts_expect($row !== null && $trashRow($f['id']) === null, 'Successful restoration replaces one Trash entry with one active Page');
    bts_expect($row['content_body'] === $f['body'], 'Complete body survives without trimming or reconstruction');
    $meta = json_decode($row['content_front_matter'], true);
    foreach ($f['meta'] as $k => $v) { bts_expect(($meta[$k] ?? null) === $v, 'Stored front matter preserved: ' . $k); }
    bts_expect((int)$row['author_id'] === 2 && $row['date_published'] === '2024-02-29', 'Original author and content date preserved');
    bts_expect($row['markdown_path'] === 'content/pages/' . ($f['status'] === 'published' ? 'published' : 'drafts') . '/' . $f['slug'] . '.md', 'Restoration preserves status and virtual path');
    bts_expect(($f['status'] === 'published') === ($row['published_at'] !== null), 'Draft versus Published timestamp behavior preserved');
    bts_expect($row['content_source'] === 'database' && $row['storage_mode'] === 'database', 'Restoration remains database-first');
    $s = $pdo->prepare("SELECT t.name FROM `{$prefix}terms` t JOIN `{$prefix}post_terms` pt ON pt.term_id=t.id WHERE pt.post_id=? ORDER BY t.name"); $s->execute([$row['id']]);
    bts_expect($s->fetchAll(PDO::FETCH_COLUMN) === ['Page', 'Saved tag'], 'Category and tag relationships restored');
    return $row;
};
// Unrelated active content and recovery records participate in every snapshot.
$stream = bms_parse_markdown_string("---\ntitle: Untouched Stream\nslug: untouched-stream\nstatus: draft\n---\nUnrelated Stream content.\n");
bms_upsert_database_content($stream, 'drafts', 'untouched-stream.md', 1);
$unrelatedTrash = $seed('unrelated-page');
$unrelatedBefore = $trashRow($unrelatedTrash['id']);
$streamBefore = $pdo->query("SELECT * FROM `{$prefix}posts` WHERE post_type='stream'")->fetchAll();

foreach (['draft', 'published'] as $status) {
    $f = $seed('http-restore-' . $status, $status);
    $response = bts_request($site, '/admin/page-restore.php', $owner, ['trash_id' => $f['id'], 'csrf_token' => $csrf]);
    bts_expect($response['status'] === 302 && str_contains($response['location'], 'status=' . $status), 'HTTP restoration redirects to the correct Page list');
    $verifyRestored($f);
    $listing = bts_request($site, '/admin/pages.php?status=' . $status, $owner);
    bts_expect(str_contains($listing['body'], $f['meta']['title']) && str_contains($listing['body'], 'Restored page'), 'Normal Admin workflow discovers restored Page and success feedback');
    if ($status === 'published') {
        $public = bts_request($site, '/page.php?slug=' . $f['slug'], $owner);
        bts_expect($public['status'] === 200 && str_contains($public['body'], 'recoverable'), 'Published Page resolves through the public route');
    }
    $before = $snapshot();
    $repeat = bts_request($site, '/admin/page-restore.php', $owner, ['trash_id' => $f['id'], 'csrf_token' => $csrf]);
    $said = bts_request($site, '/admin/pages.php?status=trash', $owner)['body'];
    bts_expect($repeat['status'] === 302 && $snapshot() === $before && str_contains($said, 'This Page is no longer in Trash: it was restored or deleted for good meanwhile.'), 'Repeated restoration cannot create a duplicate, and says that the Page has left Trash');
}

foreach ([false, true] as $nested) {
    $faults = ['lock-before', 'insert-before', 'insert-after', 'insert-false', 'insert-noop', 'terms-after', 'creation-savepoint-false', 'creation-release-false', 'delete-before', 'delete-after', 'delete-false', 'delete-noop'];
    $faults = array_merge($faults, $nested ? ['savepoint-false', 'release-false'] : ['begin-false', 'commit-throw', 'commit-false']);
    foreach ($faults as $fault) {
        $f = $seed(($nested ? 'nested-' : 'owned-') . $fault);
        $beforeOuter = $snapshot();
        if ($nested) {
            $pdo->beginTransaction();
            $pdo->exec("UPDATE `{$prefix}settings` SET setting_value='Caller-owned write' WHERE setting_key='site_tagline'");
        }
        $before = $snapshot(); $original = $trashRow($f['id']);
        BmsPageRestoreTestPDO::$fault = $fault; $error = null;
        try { bms_restore_page_trash_item($f['id']); } catch (Throwable $e) { $error = $e; }
        bts_expect($error !== null && BmsPageRestoreTestPDO::$fault === '', ($nested ? 'Nested ' : 'Owned ') . $fault . ': injected boundary reached and no success reported');
        bts_expect($snapshot() === $before && $trashRow($f['id']) === $original, $fault . ': complete recoverable Trash and all database state preserved');
        bts_expect($pdo->inTransaction() === $nested, $fault . ': correct transaction ownership preserved');
        bts_expect($activeRow($f['slug'], 'draft') === null, $fault . ': no partial active Page');
        if ($nested) { $pdo->rollBack(); bts_expect($snapshot() === $beforeOuter, $fault . ': caller rollback remains effective'); }
        bms_restore_page_trash_item($f['id']);
        bts_expect($activeRow($f['slug'], 'draft') !== null && $trashRow($f['id']) === null, $fault . ': retry restores exactly once');
    }
}
$f = $seed('caller-success'); $before = $snapshot();
$pdo->beginTransaction();
$pdo->exec("UPDATE `{$prefix}settings` SET setting_value='Outer sentinel' WHERE setting_key='site_tagline'");
bms_restore_page_trash_item($f['id']);
bts_expect($pdo->inTransaction() && $activeRow($f['slug'], 'draft') !== null && $trashRow($f['id']) === null, 'Successful nested restoration leaves commit ownership with caller');
$pdo->rollBack();
bts_expect($snapshot() === $before, 'Caller rollback reverses successful nested restoration and outer write');

foreach (['draft', 'published'] as $status) {
    $f = $seed('collision-' . $status, $status);
    $competitor = bms_parse_markdown_string("---\ntitle: Existing competitor\nslug: " . $f['slug'] . "\nstatus: " . $status . "\ncontent_type: page\n---\nExisting content.\n");
    bms_sync_page_metadata($competitor, 'pages/' . ($status === 'published' ? 'published' : 'drafts'), $f['slug'] . '.md', 1);
    $before = $snapshot(); $error = null;
    try { bms_restore_page_trash_item($f['id']); } catch (Throwable $e) { $error = $e; }
    bts_expect($error !== null && str_contains($error->getMessage(), 'already uses this slug') && $snapshot() === $before, $status . ': slug conflict preserves competitor and Trash exactly');
}

// Native database failure, through the unchanged HTTP handler and logging.
$f = $seed('native-write-failure'); $before = $snapshot(); $offset = filesize($root . '/http.log');
$pdo->exec("ALTER TABLE `{$prefix}posts` RENAME COLUMN storage_mode TO restore_test_unavailable_column");
try {
    $response = bts_request($site, '/admin/page-restore.php', $owner, ['trash_id' => $f['id'], 'csrf_token' => $csrf]);
} finally {
    $pdo->exec("ALTER TABLE `{$prefix}posts` RENAME COLUMN restore_test_unavailable_column TO storage_mode");
}
$listing = bts_request($site, '/admin/pages.php?status=trash', $owner);
bts_expect($response['status'] === 302 && str_contains($response['location'], 'status=trash') && str_contains($listing['body'], 'Page restore failed.'), 'Native write failure retains HTTP error feedback');
bts_expect($snapshot() === $before, 'Native write failure preserves all database state');
clearstatcache();
$log = substr((string)file_get_contents($root . '/http.log'), $offset);
bts_expect(str_contains($log, 'Bonumark Stream admin error') && str_contains($log, 'storage_mode'), 'Native write failure reaches existing application error logging');
bms_restore_page_trash_item($f['id']);
bts_expect($activeRow($f['slug'], 'draft') !== null && $trashRow($f['id']) === null, 'Retry succeeds after native SQL failure');

$f = $seed('protected-restore'); $before = $snapshot();
foreach (['guest', 'commenter', 'missing-csrf', 'invalid-csrf', 'get'] as $actor) {
    $cookies = $actor === 'guest' ? [] : ($actor === 'commenter' ? $sessions['commenter'] : $owner);
    $form = ['trash_id' => $f['id']];
    if ($actor !== 'missing-csrf') { $form['csrf_token'] = $actor === 'invalid-csrf' ? 'invalid' : $csrf; }
    $response = bts_request($site, '/admin/page-restore.php', $cookies, $actor === 'get' ? null : $form);
    bts_expect($response['status'] === ($actor === 'guest' ? 302 : 403), $actor . ': cannot restore Page');
    bts_expect($snapshot() === $before, $actor . ': all Page, Trash and Stream state unchanged');
}

$startWorker = static function (string $action, string $value, string $isolation) use ($root): array {
    $marker = $root . '/worker-' . bin2hex(random_bytes(4));
    $log = $marker . '.log';
    $env = array_merge(getenv(), ['BMS_RESTORE_WORKER_MARKER' => $marker]);
    $worker = bts_start([PHP_BINARY, $root . '/_bonumark_stream/app/page-restore-test-support.php', '--worker', $root, $action, $value, $isolation], $log, $root, $env, '--worker', $log . '.err');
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
// The test reads a worker's marker as soon as it is there, so the worker
// writes it whole. Here a worker is paused right after it opens its marker
// for writing and before it writes, through a stream wrapper the test gives
// it, and the marker is read then: it is not there yet, or it is whole.
$pauseHook = $root . '/marker-pause-hook.php';
file_put_contents($pauseHook, <<<'PHP'
<?php
// Test-only: bmspause://<path> is <path>, and the first time a file is
// opened for writing through it, the worker stops once the file is made,
// before anything is written, until the test lets it go.
final class BtsMarkerPause
{
    public $context;
    private static bool $paused = false;
    private $handle;

    private static function path(string $url): string
    {
        return substr($url, strlen('bmspause://'));
    }

    public function stream_open(string $url, string $mode, int $options, ?string &$opened): bool
    {
        $this->handle = fopen(self::path($url), $mode);
        if ($this->handle === false) {
            return false;
        }
        if (!self::$paused && strpbrk($mode, 'waxc+') !== false) {
            self::$paused = true;
            touch((string)getenv('BTS_MARKER_PAUSED'));
            $until = microtime(true) + 5;
            while (!is_file((string)getenv('BTS_MARKER_RESUME')) && microtime(true) < $until) {
                usleep(5000);
            }
        }
        return true;
    }

    public function stream_write(string $data): int
    {
        return (int)fwrite($this->handle, $data);
    }

    public function stream_read(int $count): string|false
    {
        return fread($this->handle, $count);
    }

    public function stream_eof(): bool
    {
        return feof($this->handle);
    }

    public function stream_flush(): bool
    {
        return fflush($this->handle);
    }

    public function stream_stat(): array|false
    {
        return fstat($this->handle);
    }

    public function stream_close(): void
    {
        fclose($this->handle);
    }

    public function url_stat(string $url, int $flags): array|false
    {
        return file_exists(self::path($url)) ? stat(self::path($url)) : false;
    }

    public function rename(string $from, string $to): bool
    {
        return rename(self::path($from), self::path($to));
    }

    public function unlink(string $url): bool
    {
        return unlink(self::path($url));
    }
}
stream_wrapper_register('bmspause', BtsMarkerPause::class);
PHP);
$marker = $root . '/worker-' . bin2hex(random_bytes(4));
$pauseEnv = array_merge(getenv(), ['BMS_RESTORE_WORKER_MARKER' => 'bmspause://' . $marker, 'BTS_MARKER_PAUSED' => $marker . '-paused', 'BTS_MARKER_RESUME' => $marker . '-resume']);
$worker = ['marker' => $marker, 'log' => $marker . '.log', 'process' => bts_start([PHP_BINARY, '-d', 'auto_prepend_file=' . $pauseHook, $root . '/_bonumark_stream/app/page-restore-test-support.php', '--worker', $root, 'create-late', 'marker-written-whole', 'REPEATABLE READ'], $marker . '.log', $root, $pauseEnv, '--worker', $marker . '.log.err')];
$deadline = microtime(true) + 5;
while (!is_file($marker . '-paused')) {
    if (microtime(true) > $deadline) { throw new RuntimeException('The paused worker never opened its marker: ' . file_get_contents($marker . '.log.err')); }
    usleep(5000);
}
$readWhilePaused = is_file($marker) ? (string)file_get_contents($marker) : null;
touch($marker . '-resume');
bts_check($readWhilePaused === null || is_array(json_decode($readWhilePaused, true)), 'A worker\'s marker read while the worker writes it is not there yet, or whole (' . ($readWhilePaused === null ? 'not there' : bts_show($readWhilePaused)) . ')');
$deadline = microtime(true) + 5;
while (!is_file($marker) || !is_array(json_decode((string)file_get_contents($marker), true))) {
    if (microtime(true) > $deadline) { throw new RuntimeException('The paused worker never wrote its marker.'); }
    usleep(5000);
}
bts_check(json_decode((string)file_get_contents($marker), true)['phase'] === 'creation-checked', 'The marker the paused worker wrote names its phase');
touch($marker . '.continue');
$result = $finishWorker($worker);
bts_check($result['ok'] && $activeRow('marker-written-whole', 'draft') !== null, 'The paused worker goes on once let go and creates its Page');
foreach (['REPEATABLE READ', 'READ COMMITTED'] as $isolation) {
    $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL ' . $isolation);
    $suffix = strtolower(str_replace(' ', '-', $isolation));
    foreach (['commit', 'rollback'] as $completion) {
        $f = $seed('same-trash-' . $suffix . '-' . $completion);
        $pdo->beginTransaction();
        bms_restore_page_trash_item($f['id']);
        $worker = $startWorker('restore', (string)$f['id'], $isolation);
        $awaitBlocked($worker, 'SELECT ');
        $completion === 'commit' ? $pdo->commit() : $pdo->rollBack();
        $result = $finishWorker($worker);
        bts_expect($result['ok'] === ($completion === 'rollback') && !$result['transaction_open'], $isolation . ' same Trash: second request follows first transaction outcome');
        $verifyRestored($f);
        fwrite(STDOUT, json_encode(['isolation' => $isolation, 'race' => 'same-trash-' . $completion, 'second_result' => $result['ok']]) . "\n");
    }
    // Commit a competitor after the friendly collision read, before INSERT.
    $f = $seed('creator-first-' . $suffix); $original = $trashRow($f['id']); $before = $snapshot();
    BmsPageRestoreTestPDO::$beforeInsert = static function () use ($startWorker, $finishWorker, $f, $isolation): void {
        $result = $finishWorker($startWorker('create', $f['slug'], $isolation));
        bts_expect($result['ok'], 'Competing Page committed on a separate connection before restoration INSERT');
    };
    $error = null;
    try { bms_restore_page_trash_item($f['id']); } catch (Throwable $e) { $error = $e; }
    $competing = $activeRow($f['slug'], 'draft'); $after = $snapshot();
    bts_expect($error instanceof PDOException && $error->getCode() === '23000', $isolation . ': unique key rejects concurrent conflicting creation');
    bts_expect($trashRow($f['id']) === $original && $competing['title'] === 'Competing Page' && trim($competing['content_body']) === 'Independent competing body.', 'Concurrent creator wins without losing Trash or overwriting competing content');
    foreach ($before as $table => $rows) { bts_expect(array_diff($rows, $after[$table]) === [], 'Concurrent creation preserves every original row: ' . $table); }
    bts_expect(count($after['posts']) === count($before['posts']) + 1 && !$pdo->inTransaction(), 'Failed restoration adds no second active Page and closes its transaction');
    // A normal creator can pass its check before restore commits, then
    // reach the actual write afterwards. Its new-page intent must survive.
    $f = $seed('late-creator-' . $suffix);
    $pdo->beginTransaction(); bms_restore_page_trash_item($f['id']);
    $saved = $activeRow($f['slug'], 'draft');
    $worker = $startWorker('create-late', $f['slug'], $isolation);
    $deadline = microtime(true) + 3;
    while (!is_file($worker['marker'])) {
        if (microtime(true) > $deadline) { throw new RuntimeException('Creator did not pass its initial checks.'); }
        usleep(10000);
    }
    bts_expect(json_decode((string)file_get_contents($worker['marker']), true)['phase'] === 'creation-checked', 'Concurrent New Page request passes checks before restore commit');
    $pdo->commit(); touch($worker['marker'] . '.continue');
    $result = $finishWorker($worker);
    bts_expect(!$result['ok'] && str_contains($result['error'], 'Duplicate entry'), $isolation . ': late creator rejects the newly restored identity instead of upserting it');
    bts_expect($activeRow($f['slug'], 'draft') === $saved && $trashRow($f['id']) === null, 'Late creator cannot overwrite restored content or metadata');
    // Reverse ordering: the competitor must wait for the restoration INSERT.
    $f = $seed('restorer-first-' . $suffix);
    $pdo->beginTransaction(); bms_restore_page_trash_item($f['id']);
    $saved = $activeRow($f['slug'], 'draft');
    $worker = $startWorker('create', $f['slug'], $isolation);
    $awaitBlocked($worker, 'INSERT INTO ');
    $pdo->commit(); $result = $finishWorker($worker);
    bts_expect(!$result['ok'] && !$result['transaction_open'] && str_contains($result['error'], 'Duplicate entry'), $isolation . ': competing creator cannot replace an already-inserted restoration');
    bts_expect($activeRow($f['slug'], 'draft') === $saved && $trashRow($f['id']) === null, 'Winning restoration remains complete and unchanged');
    fwrite(STDOUT, json_encode(['isolation' => $isolation, 'race' => 'competing-creation-both-orders', 'protected' => true]) . "\n");
}
// Two Pages restored at the same moment. Each holds the gap its old id lies
// in, and waits for the other to insert there, so the database ends one of
// the two: that one is tried again.
$free = (int)$pdo->query("SELECT MAX(id) FROM `{$prefix}posts`")->fetchColumn() + 1000;
$together = [];
foreach (['first', 'second'] as $place => $name) {
    $together[$name] = $seed('together-' . $name);
    $pdo->prepare("UPDATE `{$prefix}trash` SET post_id = ? WHERE id = ?")->execute([$free + $place, $together[$name]['id']]);
}
$worker = null;
BmsPageRestoreTestPDO::$beforeInsert = static function () use (&$worker, $startWorker, $awaitBlocked, $together): void {
    $worker = $startWorker('restore', (string)$together['second']['id'], 'REPEATABLE READ');
    $awaitBlocked($worker, 'INSERT INTO ');
};
$pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
$error = null;
try { bms_restore_page_trash_item($together['first']['id']); } catch (Throwable $e) { $error = $e; }
$result = $finishWorker($worker);
bts_check($error === null && $result['ok'] && !$pdo->inTransaction() && !$result['transaction_open'], 'Two Pages restored at the same moment both come back (' . ($error !== null ? $error->getMessage() : '') . ($result['error'] ?? '') . ')');
if ($error === null && $result['ok']) {
    foreach (['first', 'second'] as $place => $name) {
        bts_expect((int)$verifyRestored($together[$name])['id'] === $free + $place, 'Each has its own id again');
    }
}
$pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');


bts_expect($trashRow($unrelatedTrash['id']) === $unrelatedBefore, 'Unrelated recovery identity and content remain intact');
bts_expect($pdo->query("SELECT * FROM `{$prefix}posts` WHERE post_type='stream'")->fetchAll() === $streamBefore, 'Unrelated Stream Posts remain unchanged');
bts_expect((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}migrations`")->fetchColumn() === $migrationCount, 'Restoration introduces no schema migration');
bts_expect((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}activitypub_deliveries`")->fetchColumn() === 0, 'Restoration sends no federation deliveries');

bts_finish('Page restoration regression');
