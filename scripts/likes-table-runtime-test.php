<?php
/**
 * The likes table comes from the migrations (Work 64B).
 *
 * Migration 0001 creates stream_likes, and every installer from v0.5.0 on
 * runs it, so a like request uses the table and never creates it. The test
 * checks:
 *
 * - that no application code creates a table, apart from the migration
 *   runner's own ledger; that 0001 creates stream_likes with the columns
 *   and keys the like code uses; and that no migration drops, renames or
 *   changes it;
 * - with the v0.5.0, v0.5.42, v0.8.5 and v0.8.7 trees in the folder
 *   BMS_EDITOR_RECOVERY_BUILDS names (SKIP when it is not set), that each
 *   build's own installer creates stream_likes as this tree's does;
 * - on a disposable site, that a like is saved, and that when the table is
 *   missing a like is refused and the table is not created.
 *
 * Runs against a disposable install (scripts/fixtures/disposable-site.php).
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and
 * removed. Application files and the loopback HTTP server are temporary.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = dirname(__DIR__);
$pdo = bts_pdo();
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

/** The columns and keys of a table, as SHOW CREATE TABLE gives them, without the table's options. */
$shape = static function (string $table) use ($pdo): array {
    $create = (string)($pdo->query('SHOW CREATE TABLE `' . $table . '`')->fetch(PDO::FETCH_NUM)[1] ?? '');
    $lines = [];
    foreach (explode("\n", $create) as $line) {
        $line = rtrim(trim($line), ',');
        if (str_starts_with($line, '`') || str_starts_with($line, 'PRIMARY KEY') || str_starts_with($line, 'UNIQUE KEY') || str_starts_with($line, 'KEY')) {
            $lines[] = $line;
        }
    }
    sort($lines);
    return $lines;
};
$tableExists = static function (string $table) use ($pdo): bool {
    $statement = $pdo->prepare('SHOW TABLES LIKE ?');
    $statement->execute([$table]);
    return $statement->fetchColumn() !== false;
};

bts_section('Only the migrations create the likes table', static function () use ($source): void {
    $creates = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $relative = substr((string)$file, strlen($source) + 1);
        if (!str_ends_with($relative, '.php') || preg_match('#^(scripts|_bonumark_stream/migrations|\.git|media|sessions)/#', $relative) === 1) {
            continue;
        }
        $function = '';
        $tokens = token_get_all((string)file_get_contents((string)$file));
        foreach ($tokens as $index => $token) {
            if (!is_array($token)) {
                continue;
            }
            if ($token[0] === T_FUNCTION) {
                for ($next = $index + 1; isset($tokens[$next]); $next++) {
                    if (is_array($tokens[$next]) && $tokens[$next][0] === T_STRING) {
                        $function = $tokens[$next][1];
                        break;
                    }
                    if ($tokens[$next] === '(') {
                        break;
                    }
                }
            } elseif (in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true) && preg_match('/CREATE\s+(TEMPORARY\s+)?TABLE\s+(IF\s+NOT\s+EXISTS\s+)?([`{$\'"]|$)/i', $token[1]) === 1) {
                // A statement: a table name, quoted or built from a
                // variable, follows. Text that only mentions CREATE TABLE,
                // such as an export's description, is not one.
                $creates[] = $relative . ': ' . $function;
            }
        }
    }
    $creates = array_values(array_unique($creates));
    sort($creates);
    // The installer tries the database user's rights on a table of its own,
    // and drops it (scripts/installer-first-install-runtime-test.php).
    bts_check($creates === ['_bonumark_stream/app/database.php: bms_database_require_table_rights', '_bonumark_stream/app/database.php: bms_run_migrations'],
        'The only tables the application creates outside its migrations are the migration ledger and the installer\'s test table (' . implode('; ', $creates) . ')');

    $initial = (array)require $source . '/_bonumark_stream/migrations/0001_initial_schema.php';
    $likes = array_values(array_filter($initial, static fn($statement): bool => str_contains((string)$statement, '`{{prefix}}stream_likes`')));
    bts_check(count($likes) === 1 && str_starts_with((string)$likes[0], 'CREATE TABLE IF NOT EXISTS `{{prefix}}stream_likes`'), 'Migration 0001 creates stream_likes');
    foreach (['`post_id` BIGINT UNSIGNED NOT NULL', '`post_slug` VARCHAR(190) NOT NULL', '`visitor_hash` CHAR(64) NOT NULL', '`created_at` DATETIME NOT NULL', 'UNIQUE KEY `post_visitor` (`post_id`, `visitor_hash`)'] as $part) {
        bts_check(str_contains((string)($likes[0] ?? ''), $part), 'stream_likes has ' . $part);
    }
    $changes = [];
    foreach (glob($source . '/_bonumark_stream/migrations/*.php') ?: [] as $migration) {
        if (basename($migration) === '0001_initial_schema.php') {
            continue;
        }
        if (preg_match('/(DROP|RENAME|ALTER)\s+TABLE[^;"]*stream_likes`/i', (string)file_get_contents($migration)) === 1) {
            $changes[] = basename($migration);
        }
    }
    bts_check($changes === [], 'No later migration drops, renames or changes stream_likes (' . implode(', ', $changes) . ')');
});

bts_section('Each installer from v0.5.0 on creates the likes table', static function () use ($source, $pdo, $shape, $tableExists): void {
    $trees = ['this tree' => $source];
    $builds = rtrim((string)getenv('BMS_EDITOR_RECOVERY_BUILDS'), '/');
    if ($builds !== '') {
        foreach (['v0.5.0', 'v0.5.42', 'v0.8.5', 'v0.8.7'] as $version) {
            $trees[$version] = $builds . '/' . $version;
        }
    } else {
        bts_skip('Earlier builds', 'set BMS_EDITOR_RECOVERY_BUILDS to the folder that holds the v0.5.0, v0.5.42, v0.8.5 and v0.8.7 trees');
    }
    $expected = null;
    foreach ($trees as $name => $tree) {
        if (!is_file($tree . '/_bonumark_stream/app/database.php')) {
            bts_check(false, $name . ': the tree is at ' . $tree);
            continue;
        }
        $prefix = 'bms_t' . bin2hex(random_bytes(4)) . '_';
        bts_track('tables', $prefix);
        // The build's own installer, in a process of its own: bms_install_schema() runs every migration it has.
        $script = bts_temp_file('install', '.php');
        file_put_contents($script, "<?php\nrequire " . var_export($tree . '/_bonumark_stream/app/database.php', true) . ";\n"
            . "\$pdo = new PDO('mysql:host=' . getenv('BMS_DB_HOST') . ';dbname=' . getenv('BMS_DB_NAME') . ';charset=utf8mb4', (string)getenv('BMS_DB_USER'), (string)getenv('BMS_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);\n"
            . "bms_install_schema(\$pdo, " . var_export($prefix, true) . ");\necho 'installed';\n");
        $run = bts_capture([PHP_BINARY, $script], null, 300, null, $tree);
        $installed = $run['status'] === 0 && str_ends_with(trim($run['stdout']), 'installed');
        bts_check($installed, $name . ': its installer ran' . ($installed ? '' : ' (' . trim(substr($run['stdout'] . ' ' . $run['stderr'], -300)) . ')'));
        $table = $prefix . 'stream_likes';
        $has = $installed && $tableExists($table);
        bts_check($has, $name . ': its installer created stream_likes');
        if ($has) {
            $expected ??= $shape($table);
            bts_check($shape($table) === $expected, $name . ': with the columns and keys this tree\'s installer gives it');
        }
        bts_drop_tables($prefix);
        bts_release_tables($prefix);
    }
});

bts_section('A like uses the table and never creates it', static function () use ($pdo, $tableExists): void {
    $site = bts_site_start(['config' => ['site_name' => 'Likes Table Fixture', 'site_tagline' => 'Likes']]);
    $prefix = bts_site($site)['prefix'];
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $pdo->prepare('INSERT INTO `' . $prefix . 'posts` (author_id,title,slug,status,post_type,description,content_body,category,category_slug,date_published,created_at,updated_at,published_at) VALUES (?,?,?,?,?,?,?,?,?,UTC_DATE(),UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP())')
            ->execute([$owner, 'Likes fixture', 'likes-fixture', 'published', 'stream', 'Likes fixture', 'A post to like.', 'Stream', 'stream']);
        bts_out(true);
        PHP);
    $likes = static fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}stream_likes`")->fetchColumn();

    $jar = [];
    $response = bts_request($site, '/stream-like.php', $jar, ['slug' => 'likes-fixture']);
    $json = json_decode($response['body'], true);
    bts_check($response['status'] === 200 && !empty($json['ok']) && !empty($json['data']['liked']) && $likes() === 1, 'A like is saved (HTTP ' . $response['status'] . ')');

    $pdo->exec("RENAME TABLE `{$prefix}stream_likes` TO `{$prefix}stream_likes_away`");
    try {
        $other = [];
        $refused = bts_request($site, '/stream-like.php', $other, ['slug' => 'likes-fixture']);
        $json = json_decode($refused['body'], true);
        bts_check($refused['status'] === 503 && empty($json['ok']) && ($json['message'] ?? '') === 'Could not process like request.', 'Without the table, a like is refused (HTTP ' . $refused['status'] . ', ' . (string)($json['message'] ?? '') . ')');
        bts_check(!$tableExists($prefix . 'stream_likes'), 'The like request did not create the table');
        $log = (string)@file_get_contents(bts_site($site)['root'] . '/http.log');
        bts_check(preg_match('/\[like-endpoint\]: Like could not be saved\. \| Caused by PDOException: /', $log) === 1, 'The log gives the database\'s reason with the failure');
        $status = bts_request($site, '/stream-like.php?slugs=likes-fixture', $other);
        bts_check(!$tableExists($prefix . 'stream_likes'), 'Reading likes did not create it either (HTTP ' . $status['status'] . ')');
        // Like any table the migrations create, the Stream needs it: the
        // page is not expected to show, only not to create the table.
        $page = bts_request($site, '/', $other);
        bts_check(!$tableExists($prefix . 'stream_likes'), 'Showing the Stream did not create it either (HTTP ' . $page['status'] . ')');
    } finally {
        // The table set aside goes back, in place of any the requests made.
        $pdo->exec("DROP TABLE IF EXISTS `{$prefix}stream_likes`");
        $pdo->exec("RENAME TABLE `{$prefix}stream_likes_away` TO `{$prefix}stream_likes`");
    }
    $again = [];
    $response = bts_request($site, '/stream-like.php', $again, ['slug' => 'likes-fixture']);
    bts_check($response['status'] === 200 && $likes() === 2, 'With the table back, a like is saved again (HTTP ' . $response['status'] . ')');
});

bts_finish('Likes table test');
