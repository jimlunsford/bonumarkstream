<?php
/**
 * Exports continued after a stopped step: runtime regression test (Work 66A).
 *
 * An export is built in steps, and each step saves where it stopped. The
 * Markdown part writes a list of the documents beside the ZIP, and the
 * private database copy is written beside it too, a table and a batch of
 * rows at a time. A step that is stopped part way, at PHP's time limit or by
 * a crash, leaves those files longer than the saved state says. Here:
 *
 * - A Database export whose step is stopped while it writes the private SQL
 *   is continued, and its private SQL is the one a Database export built in
 *   one step writes: every row once.
 * - A Full export whose steps are stopped while they write the Markdown list
 *   and while they write the private SQL is continued, and holds the entries
 *   a Full export built in one step holds, in the same order, with the same
 *   contents.
 * - A Full export in which every step is stopped just before it saves where
 *   it is, and done again, holds the same entries: no part repeats what it
 *   wrote, and no part finds what it needs gone.
 * - A post that goes out, is made or is moved to Drafts between two steps, at
 *   whichever step, is in the export once: as Markdown, which its revisions
 *   name, and in the static copy (Work 93).
 *
 * A stopped step is a process that runs a step and is killed once the file
 * it writes has grown past what the saved state names. The install holds 30
 * published Stream Posts, 300 drafts, 2 Pages, media, revisions, a stored
 * content version, and 5,000 rows in a table only the private SQL reads, so
 * each of those parts is still running when its step is stopped.
 *
 * Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

if (!function_exists('posix_kill')) {
    bts_skip('Exports continued after a stopped step', 'the posix extension, which stops a step part way, is not loaded.');
    bts_finish('Export resume test');
}

/** The program that runs an export's steps inside the install. */
function export_resume_worker(): string
{
    return <<<'PHP'
        <?php
        declare(strict_types=1);
        if (PHP_SAPI !== 'cli') {
            exit;
        }
        require __DIR__ . '/_bonumark_stream/app/database.php';
        require_once __DIR__ . '/_bonumark_stream/app/export-builder.php';
        bms_apply_site_timezone();
        $command = (string)($argv[1] ?? '');
        $argument = (string)($argv[2] ?? '');
        $answer = static function (array $value): never {
            echo json_encode($value, JSON_UNESCAPED_SLASHES), "\n";
            exit(0);
        };
        if ($command === 'start') {
            $answer(['token' => bms_export_job_start($argument)['token']]);
        }
        $job = bms_export_job_load($argument);
        if ($job === null) {
            fwrite(STDERR, "There is no such export.\n");
            exit(1);
        }
        $phase = static fn(array $job): string => bms_export_job_phases((string)$job['kind'])[(int)$job['phase']] ?? 'finish';
        switch ($command) {
            case 'finish':
                // One step with all the time it needs.
                $job = bms_export_job_step($job, microtime(true) + 600);
                $answer(['done' => (bool)$job['done'], 'steps' => (int)$job['steps']]);
            case 'until':
                // A unit of work a step, until part $argv[3] has saved where it is.
                $steps = 0;
                while (!$job['done'] && !($phase($job) === (string)($argv[3] ?? '') && $job['cursor'] !== [])) {
                    $job = bms_export_job_step($job, 0.0);
                    $steps++;
                }
                $answer(['phase' => $phase($job), 'steps' => $steps]);
            case 'twice':
                // A unit of work a step, each step first stopped just before
                // it saves where it is: its state file is a folder then, which
                // the new state cannot replace. Then the step is done again.
                $state = bms_export_job_directory($argument) . '/state.json';
                $stopped = 0;
                $parts = [];
                while (!$job['done']) {
                    rename($state, $state . '.kept');
                    mkdir($state);
                    touch($state . '/blocked');
                    $reason = '';
                    try {
                        bms_export_job_step($job, 0.0);
                    } catch (RuntimeException $e) {
                        $reason = $e->getMessage();
                    } finally {
                        unlink($state . '/blocked');
                        rmdir($state);
                        rename($state . '.kept', $state);
                    }
                    if ($reason !== 'Could not save the export progress.') {
                        fwrite(STDERR, 'A step did not stop at its save: ' . ($reason !== '' ? $reason : 'it saved') . "\n");
                        exit(1);
                    }
                    $stopped++;
                    $before = $phase($job);
                    $job = bms_export_job_step($job, 0.0);
                    if ($phase($job) !== $before || $job['done']) {
                        $parts[] = $before;
                    }
                }
                $answer(['stopped' => $stopped, 'parts' => $parts]);
            case 'cut':
                // A step with all the time it needs, which the test stops.
                bms_export_job_step($job, microtime(true) + 600);
                $answer(['finished' => true]);
            case 'delete':
                bms_export_job_delete($job);
                $answer(['deleted' => true]);
        }
        fwrite(STDERR, "Unknown command.\n");
        exit(1);
        PHP;
}

/** Run the worker and return its answer. */
function export_resume_run(string $site, string ...$arguments): array
{
    $result = bts_capture([PHP_BINARY, '-d', 'display_errors=stderr', bts_site($site)['root'] . '/export-resume-worker.php', ...$arguments], null, 600, null, bts_site($site)['root']);
    $answer = json_decode(trim((string)$result['stdout']), true);
    if ((int)$result['status'] !== 0 || !is_array($answer)) {
        // A step stopped on purpose leaves warnings before the reason.
        $text = (string)$result['stderr'] . "\n" . (string)$result['stdout'];
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text))));
        $reason = preg_match('/Uncaught [A-Za-z\\\\]+: (.+?) in \//', $text, $match) === 1 ? $match[1] : (string)(end($lines) ?: 'no answer');
        throw new RuntimeException('The export worker failed (' . $arguments[0] . '): ' . $reason);
    }
    return $answer;
}

/** The folder of export $token. */
function export_resume_folder(string $site, string $token): string
{
    return bts_site($site)['root'] . '/_bonumark_stream/tmp/exports/export-' . $token;
}

/**
 * Run a step of export $token and kill it once $file in the export's folder
 * holds $more bytes past what it held when the step started.
 *
 * @return array{state_kept:bool,before:int,after:int,killed:bool}
 */
function export_resume_cut(string $site, string $token, string $file, int $more): array
{
    $folder = export_resume_folder($site, $token);
    $path = $folder . '/' . $file;
    clearstatcache();
    $before = is_file($path) ? (int)filesize($path) : 0;
    $state = (string)file_get_contents($folder . '/state.json');
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', bts_site($site)['root'] . '/export-resume-worker.php', 'cut', $token], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, bts_site($site)['root']);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start a step.');
    }
    fclose($pipes[0]);
    $pid = (int)proc_get_status($process)['pid'];
    $killed = false;
    $until = microtime(true) + 120;
    while (microtime(true) < $until && proc_get_status($process)['running']) {
        clearstatcache(true, $path);
        if (is_file($path) && (int)filesize($path) >= $before + $more) {
            $killed = posix_kill($pid, 9);
            break;
        }
        usleep(200);
    }
    for ($wait = 0; $wait < 500 && proc_get_status($process)['running']; $wait++) {
        usleep(10000);
    }
    proc_close($process);
    clearstatcache();
    return [
        'state_kept' => (string)file_get_contents($folder . '/state.json') === $state,
        'before' => $before,
        'after' => is_file($path) ? (int)filesize($path) : 0,
        'killed' => $killed,
    ];
}

/** Every entry of an export's ZIP, in order, with times of generation made equal. @return array<string,string> */
function export_resume_entries(string $site, string $token): array
{
    $zip = new ZipArchive();
    if ($zip->open(export_resume_folder($site, $token) . '/export.zip', ZipArchive::CHECKCONS) !== true) {
        throw new RuntimeException('The export does not open with a consistency check.');
    }
    $entries = [];
    for ($index = 0; $index < $zip->numFiles; $index++) {
        $bytes = $zip->getFromIndex($index);
        if (!is_string($bytes)) {
            throw new RuntimeException('An entry of the export cannot be read: ' . $zip->getNameIndex($index));
        }
        $bytes = preg_replace('/("generated_at": )"[^"]+"/', '$1"T"', $bytes) ?? $bytes;
        $entries[(string)$zip->getNameIndex($index)] = preg_replace('/^(-- )?Generated: .*$/m', '$1Generated: T', $bytes) ?? $bytes;
    }
    $zip->close();
    return $entries;
}

/** The entries of $entries that differ from $reference, or are missing or extra, by name. @return list<string> */
function export_resume_differences(array $entries, array $reference): array
{
    $different = [];
    foreach ($reference as $name => $bytes) {
        if (($entries[$name] ?? null) !== $bytes) {
            $different[] = $name;
        }
    }
    foreach (array_diff(array_keys($entries), array_keys($reference)) as $name) {
        $different[] = $name . ' (extra)';
    }
    if ($different === [] && array_keys($entries) !== array_keys($reference)) {
        $different[] = 'the order of the entries';
    }
    return $different;
}

/** INSERT lines of a private SQL copy that appear more than once. @return list<string> */
function export_resume_repeated_rows(string $sql): array
{
    $counts = array_count_values(array_filter(explode("\n", $sql), static fn(string $line): bool => str_starts_with($line, 'INSERT INTO ')));
    return array_keys(array_filter($counts, static fn(int $count): bool => $count > 1));
}

/** How many items manifest.json lists, and how many of them more than once. @return array{items:int,repeated:int} */
function export_resume_manifest_items(string $json): array
{
    $items = array_map(static fn($item): string => (string)($item['path'] ?? ''), (array)(json_decode($json, true)['items'] ?? []));
    return ['items' => count($items), 'repeated' => count($items) - count(array_unique($items))];
}

$site = bts_site_start();
file_put_contents(bts_site($site)['root'] . '/export-resume-worker.php', export_resume_worker());

$seeded = (array)bts_run($site, <<<'PHP'
    $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
    $digits = '(SELECT 0 AS d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
    $sequence = '(SELECT a.d + 10 * b.d + 100 * c.d + 1000 * e.d AS n FROM ' . $digits . ' a CROSS JOIN ' . $digits . ' b CROSS JOIN ' . $digits . ' c CROSS JOIN ' . $digits . ' e) seq';
    $time = "DATE_ADD('2024-01-01 00:00:00', INTERVAL seq.n * 3607 SECOND)";
    $insert = 'INSERT INTO `' . $prefix . 'posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, content_hash, created_at, updated_at, published_at) ';
    $columns = "CONCAT('Post ', seq.n), CONCAT('post-', seq.n), ?, 'stream', '', CONCAT('Post number ', seq.n, ' has [a link](https://example.com/', seq.n, '). ', REPEAT('A sentence of an ordinary post. ', 4)), "
        . "CONCAT('{\"stream_created_at\":\"', DATE_FORMAT(" . $time . ", '%Y-%m-%d %H:%i:%s'), '\"}'), 'Stream', 'stream', CONCAT('content/', ?, '/post-', seq.n, '.md'), ";
    // Published posts 0 to 29, drafts 30 to 329.
    $pdo->prepare($insert . 'SELECT ?, ' . $columns . "CONCAT('stream/post-', seq.n, '/index.html'), DATE(" . $time . '), SHA2(seq.n, 256), ' . $time . ', ' . $time . ', ' . $time . ' FROM ' . $sequence . ' WHERE seq.n < 30')
        ->execute([$owner, 'published', 'published']);
    $pdo->prepare($insert . 'SELECT ?, ' . $columns . 'NULL, DATE(' . $time . '), SHA2(seq.n, 256), ' . $time . ', ' . $time . ', NULL FROM ' . $sequence . ' WHERE seq.n >= 30 AND seq.n < 330')
        ->execute([$owner, 'draft', 'drafts']);
    $page = $pdo->prepare($insert . "VALUES (?, ?, ?, ?, 'page', '', ?, '{}', 'Page', 'page', ?, NULL, '2024-02-01', 'x', '2024-02-01 00:00:00', '2024-02-01 00:00:00', ?)");
    $page->execute([$owner, 'About', 'about', 'published', 'The about Page.', 'content/pages/published/about.md', '2024-02-01 00:00:00']);
    $page->execute([$owner, 'Unfinished', 'unfinished', 'draft', 'A draft Page.', 'content/pages/drafts/unfinished.md', null]);
    $pdo->exec('INSERT INTO `' . $prefix . "terms` (term_type, name, slug, created_at, updated_at) VALUES ('category', 'Stream', 'stream', UTC_TIMESTAMP(), UTC_TIMESTAMP()), ('tag', 'kept', 'kept', UTC_TIMESTAMP(), UTC_TIMESTAMP())");
    $pdo->exec('INSERT INTO `' . $prefix . 'post_terms` (post_id, term_id, is_primary) SELECT p.id, t.id, t.term_type = \'category\' FROM `' . $prefix . 'posts` p CROSS JOIN `' . $prefix . "terms` t WHERE p.post_type = 'stream'");
    $pdo->exec('INSERT INTO `' . $prefix . 'revisions` (post_id, slug, title, status, original_filename, markdown_path, content_body, content_front_matter, content_source, content_hash, author_id, created_at) '
        . "SELECT id, slug, title, status, '', markdown_path, CONCAT('An earlier text of ', title, '.'), content_front_matter, 'database', content_hash, author_id, created_at FROM `" . $prefix . "posts` WHERE slug IN ('post-1', 'post-2', 'post-40')");
    // Rows only the private SQL reads.
    $pdo->exec('INSERT INTO `' . $prefix . 'throttle_hits` (bucket, key_one, key_two, key_three, succeeded, hit_at, expires_at) '
        . "SELECT 'export-test', SHA2(CONCAT('one-', seq.n), 256), SHA2(CONCAT('two-', seq.n), 256), SHA2(CONCAT('three-', seq.n), 256), 0, '2026-01-01 00:00:00', '2099-01-01 00:00:00' FROM " . $sequence . ' WHERE seq.n < 5000');
    @mkdir(bms_public_path('media/2026/01'), 0755, true);
    $image = imagecreatetruecolor(80, 60);
    imagejpeg($image, bms_public_path('media/2026/01/photo.jpg'), 85);
    file_put_contents(bms_public_path('media/2026/01/notes.txt'), str_repeat("Plain text media.\n", 200));
    $pdo->prepare('INSERT INTO `' . $prefix . "media` (filename, original_filename, public_path, mime_type, file_size, alt_text, caption, uploaded_by, file_hash, privacy_status, privacy_note, privacy_checked_at, created_at, updated_at) VALUES ('photo.jpg', 'IMG_1.JPG', 'media/2026/01/photo.jpg', 'image/jpeg', ?, 'A photo', 'A caption', ?, ?, 'cleaned', '', UTC_TIMESTAMP(), '2025-03-01 00:00:00', '2025-03-01 00:00:00')")
        ->execute([filesize(bms_public_path('media/2026/01/photo.jpg')), $owner, hash_file('sha256', bms_public_path('media/2026/01/photo.jpg'))]);
    @mkdir(bms_content_path('versions/post-1'), 0755, true);
    file_put_contents(bms_content_path('versions/post-1/20240101-000000.md'), "An earlier version.\n");
    $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute(['stream_posts_per_page', '10']);
    bms_stream_sort_keys_fill($pdo, '`' . $prefix . 'posts`');
    bts_out([
        'posts' => (int)$pdo->query('SELECT COUNT(*) FROM `' . $prefix . 'posts`')->fetchColumn(),
        'hits' => (int)$pdo->query('SELECT COUNT(*) FROM `' . $prefix . 'throttle_hits`')->fetchColumn(),
    ]);
    PHP);
bts_check((int)($seeded['posts'] ?? 0) === 332 && (int)($seeded['hits'] ?? 0) === 5000, 'The install holds 332 posts and Pages and 5,000 rows only the private SQL reads');

/** An export of $kind built in one step, its entries in order. @return array<string,string> */
$oneStep = static function (string $kind) use ($site): array {
    $token = (string)export_resume_run($site, 'start', $kind)['token'];
    $finished = export_resume_run($site, 'finish', $token);
    bts_check(($finished['done'] ?? false) === true && (int)($finished['steps'] ?? 0) === 1, 'A ' . ucfirst($kind) . ' export built in one step finishes');
    $entries = export_resume_entries($site, $token);
    export_resume_run($site, 'delete', $token);
    return $entries;
};

$databaseReference = [];
$fullReference = [];
bts_section('Exports built in one step', static function () use ($oneStep, &$databaseReference, &$fullReference): void {
    $databaseReference = $oneStep('database');
    $fullReference = $oneStep('full');
    $sql = $fullReference['database/bonumark.sql'] ?? '';
    bts_check(substr_count($sql, "\nINSERT INTO ") > 5000 && export_resume_repeated_rows($sql) === [] && ($databaseReference['database/bonumark.sql'] ?? null) === $sql, 'Both carry the same private SQL, each row once (' . substr_count($sql, "\nINSERT INTO ") . ' rows)');
    $manifest = export_resume_manifest_items($fullReference['markdown/manifest.json'] ?? '{}');
    bts_check($manifest['items'] === 332 && $manifest['repeated'] === 0, 'The Full export\'s manifest lists each of the 332 posts and Pages once');
});

bts_section('A Database export stopped while it writes the private SQL', static function () use ($site, $databaseReference): void {
    $token = (string)export_resume_run($site, 'start', 'database')['token'];
    export_resume_run($site, 'until', $token, 'database');
    $cut = export_resume_cut($site, $token, 'database.sql', 16384);
    bts_check($cut['killed'] && $cut['state_kept'] && $cut['after'] >= $cut['before'] + 16384, 'A step stopped part way through the private SQL saved nothing, and wrote ' . number_format($cut['after'] - $cut['before']) . ' bytes past what the saved state names');
    $finished = export_resume_run($site, 'finish', $token);
    bts_check(($finished['done'] ?? false) === true, 'Continuing the export finishes it');
    $entries = export_resume_entries($site, $token);
    $sql = $entries['database/bonumark.sql'] ?? '';
    $repeated = export_resume_repeated_rows($sql);
    bts_check($repeated === [], 'The private SQL has each row once (' . count($repeated) . ' repeated' . ($repeated ? ', such as ' . substr($repeated[0], 0, 60) : '') . ')');
    $different = export_resume_differences($entries, $databaseReference);
    bts_check($different === [], 'The export holds the entries of a Database export built in one step, with the same contents' . ($different ? '; differ: ' . implode(', ', array_slice($different, 0, 5)) : ''));
    export_resume_run($site, 'delete', $token);
});

bts_section('A Full export stopped while it writes the Markdown list and the private SQL', static function () use ($site, $fullReference): void {
    $token = (string)export_resume_run($site, 'start', 'full')['token'];
    export_resume_run($site, 'until', $token, 'markdown');
    $cut = export_resume_cut($site, $token, 'manifest-items.json', 4096);
    bts_check($cut['killed'] && $cut['state_kept'] && $cut['after'] >= $cut['before'] + 4096, 'A step stopped part way through the Markdown documents saved nothing, and listed ' . number_format($cut['after'] - $cut['before']) . ' bytes of documents past what the saved state names');
    $until = export_resume_run($site, 'until', $token, 'database');
    bts_check(($until['phase'] ?? '') === 'database', 'Continued a unit at a time, the export reaches the private SQL after ' . (int)($until['steps'] ?? 0) . ' steps');
    $cut = export_resume_cut($site, $token, 'database.sql', 16384);
    bts_check($cut['killed'] && $cut['state_kept'] && $cut['after'] >= $cut['before'] + 16384, 'A step stopped part way through the private SQL saved nothing, and wrote ' . number_format($cut['after'] - $cut['before']) . ' bytes past what the saved state names');
    $finished = export_resume_run($site, 'finish', $token);
    bts_check(($finished['done'] ?? false) === true, 'Continuing the export finishes it');
    $entries = export_resume_entries($site, $token);
    $manifest = export_resume_manifest_items($entries['markdown/manifest.json'] ?? '{}');
    bts_check($manifest['items'] === 332 && $manifest['repeated'] === 0, 'The manifest lists each of the 332 posts and Pages once (' . $manifest['items'] . ' items, ' . $manifest['repeated'] . ' repeated)');
    $repeated = export_resume_repeated_rows($entries['database/bonumark.sql'] ?? '');
    bts_check($repeated === [], 'The private SQL has each row once (' . count($repeated) . ' repeated)');
    $different = export_resume_differences($entries, $fullReference);
    bts_check($different === [], 'The export holds the ' . count($fullReference) . ' entries of a Full export built in one step, in the same order, with the same contents' . ($different ? '; differ: ' . implode(', ', array_slice($different, 0, 5)) : ''));
    export_resume_run($site, 'delete', $token);
});

bts_section('A Full export whose every step stops just before it saves', static function () use ($site, $fullReference): void {
    $token = (string)export_resume_run($site, 'start', 'full')['token'];
    try {
        $twice = export_resume_run($site, 'twice', $token);
    } catch (RuntimeException $e) {
        bts_check(false, 'Each step, stopped before it saves and done again, goes on: ' . $e->getMessage());
        return;
    }
    $parts = (array)($twice['parts'] ?? []);
    bts_check((int)($twice['stopped'] ?? 0) > 332 && count($parts) === 16, 'Each of the ' . number_format((int)($twice['stopped'] ?? 0)) . ' steps, including the last of each of the ' . count($parts) . ' parts, was stopped just before it saved and done again');
    $entries = export_resume_entries($site, $token);
    $different = export_resume_differences($entries, $fullReference);
    bts_check($different === [], 'The export holds the ' . count($fullReference) . ' entries of a Full export built in one step, in the same order, with the same contents' . ($different ? '; differ: ' . implode(', ', array_slice($different, 0, 5)) : ''));
    export_resume_run($site, 'delete', $token);
    $left = glob(bts_site($site)['root'] . '/_bonumark_stream/tmp/exports/*') ?: [];
    bts_check($left === [], 'Nothing is left in the export folder');
});

bts_section('Posts that go out while a Full export is built', static function (): void {
    $site = bts_site_start(['serve' => false]);
    $report = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        require_once __DIR__ . '/_bonumark_stream/app/pages.php';
        require_once __DIR__ . '/_bonumark_stream/app/export-builder.php';
        $_SESSION = [];
        bms_set_setting('stream_posts_per_page', '2');
        $owner = (int)$pdo->query('SELECT MIN(id) FROM `' . $prefix . 'users`')->fetchColumn();
        $posts = '`' . $prefix . 'posts`';
        $at = static fn(int $minutes): string => gmdate('Y-m-d H:i:s', time() - $minutes * 60);
        $write = static function (string $slug, string $status, ?string $published, string $type = 'stream') use ($pdo, $posts, $owner, $at): int {
            $pdo->prepare("INSERT INTO {$posts} (author_id, title, slug, status, post_type, description, content_body, content_front_matter, published_at, scheduled_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, '', ?, ?, ?, ?, ?, ?)")
                ->execute([$owner, 'About ' . $slug, $slug, $status, $type, 'Words of ' . $slug . '.', json_encode(['title' => 'About ' . $slug, 'slug' => $slug, 'content_type' => $type]), $published, $status === 'scheduled' ? gmdate('Y-m-d H:i:s', time() + 86400) : null, $at(900), $at(900)]);
            return (int)$pdo->lastInsertId();
        };
        foreach ([1, 2, 3, 4, 5] as $n) {
            $write('out-' . $n, 'published', $at(600 - $n));
        }
        $write('waiting', 'draft', null);
        $write('planned', 'scheduled', null);
        $write('about', 'published', $at(700), 'page');
        $write('half', 'draft', null, 'page');
        $pdo->exec('INSERT INTO `' . $prefix . "revisions` (post_id, post_type, slug, title, status, content_body, content_front_matter, author_id, created_at) SELECT id, post_type, slug, title, status, CONCAT('Before: ', content_body), content_front_matter, author_id, created_at FROM {$posts}");
        $changes = [
            'a draft goes out' => ['waiting', "UPDATE {$posts} SET status = 'published', published_at = UTC_TIMESTAMP(), sort_time = NULL WHERE slug = 'waiting'"],
            'a draft goes out with an earlier date' => ['waiting', "UPDATE {$posts} SET status = 'published', published_at = '" . $at(598) . "', sort_time = NULL WHERE slug = 'waiting'"],
            'a scheduled post goes out' => ['planned', "UPDATE {$posts} SET status = 'published', published_at = UTC_TIMESTAMP(), scheduled_at = NULL, sort_time = NULL WHERE slug = 'planned'"],
            'a post goes to Drafts' => ['out-3', "UPDATE {$posts} SET status = 'draft', sort_time = NULL WHERE slug = 'out-3'"],
            'a post goes to Drafts and out again' => ['out-3', "UPDATE {$posts} SET status = 'draft', sort_time = NULL WHERE slug = 'out-3'", "UPDATE {$posts} SET status = 'published' WHERE slug = 'out-3'"],
            'a post gets another address' => ['out-9', "UPDATE {$posts} SET slug = 'out-9', content_front_matter = REPLACE(content_front_matter, 'out-3', 'out-9') WHERE slug = 'out-3'"],
            'a Page goes out' => ['half', "UPDATE {$posts} SET status = 'published', published_at = UTC_TIMESTAMP() WHERE slug = 'half'"],
            'a new post goes out' => ['brand-new', null],
        ];
        // One export, a unit of work a step up to the static copy's files,
        // with $change made before step $when, and $back two steps later.
        $build = static function (int $when, string|array|null $change, ?string $back) use ($pdo, $write, $at): array {
            $job = bms_export_job_start('full');
            $phases = bms_export_job_phases('full');
            $steps = 0;
            $where = '';
            while (true) {
                $phase = $phases[(int)$job['phase']];
                if ($phase === 'static_assets') {
                    break;
                }
                if ($steps === $when) {
                    $where = $phase;
                    $change === null ? $write('brand-new', 'published', $at(0)) : array_map([$pdo, 'exec'], (array)$change);
                }
                if ($steps === $when + 2 && $back !== null) {
                    $pdo->exec($back);
                }
                $job = bms_export_job_step($job, 0.0);
                $steps++;
            }
            $job['phase'] = (int)array_search('export_txt', $phases, true);
            $job = bms_export_job_step($job, INF);
            $zip = new ZipArchive();
            $zip->open(bms_export_job_archive_path($job));
            $names = [];
            $text = [];
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $names[] = $name = (string)$zip->getNameIndex($index);
                $text[$name] = (string)$zip->getFromIndex($index);
            }
            $zip->close();
            bms_export_job_delete($job);
            return ['steps' => $steps, 'at' => $where, 'names' => $names, 'text' => $text];
        };
        // The one that gets another address is one post under both.
        $as = static fn(string $slug): string => $slug === 'out-9' ? 'out-3' : $slug;
        $wrong = [];
        $built = 0;
        $listed = 0;
        $kept = $pdo->query("SELECT * FROM {$posts}")->fetchAll(PDO::FETCH_ASSOC);
        $restore = static function () use ($pdo, $posts, $kept): void {
            $pdo->exec("UPDATE {$posts} SET slug = CONCAT('was-', id)");
            foreach ($kept as $row) {
                $pdo->prepare("UPDATE {$posts} SET slug = ?, content_front_matter = ?, status = ?, published_at = ?, scheduled_at = ?, sort_time = NULL WHERE id = ?")->execute([$row['slug'], $row['content_front_matter'], $row['status'], $row['published_at'], $row['scheduled_at'], $row['id']]);
            }
        };
        foreach ($changes as $label => $what) {
            [$slug, $change, $back] = $what + [2 => null];
            for ($when = 0, $steps = 1; $when < $steps - ($back !== null ? 2 : 0); $when++) {
                $export = $build($when, $change, $back);
                [$steps, $names, $text] = [$export['steps'], $export['names'], $export['text']];
                $built++;
                $say = static function (string $what) use (&$wrong, $label, $when, $export): void {
                    $wrong[] = $label . ' before step ' . $when . ' (' . $export['at'] . '): ' . $what;
                };
                $twice = array_keys(array_filter(array_count_values($names), static fn(int $n): bool => $n > 1));
                if ($twice !== []) {
                    $say('in the ZIP twice: ' . implode(', ', $twice));
                }
                $rows = $pdo->query("SELECT slug, status, post_type FROM {$posts}")->fetchAll(PDO::FETCH_ASSOC);
                $markdown = array_values(preg_grep('#^markdown/(?:posts|pages)/#', $names));
                foreach ($rows as $row) {
                    // A post made once the Markdown is written is in the static copy alone.
                    $found = count(array_filter($markdown, static fn(string $path): bool => $as(basename($path, '.md')) === $as($row['slug'])));
                    if ($found !== 1 && !($found === 0 && $row['slug'] === 'brand-new' && $export['at'] !== 'markdown')) {
                        $say($row['slug'] . ' as Markdown ' . $found . ' times');
                    }
                }
                $items = (array)(json_decode($text['markdown/manifest.json'] ?? '', true)['items'] ?? []);
                if (array_column($items, 'path') !== $markdown || array_filter($items, static fn(array $item): bool => array_keys($item) !== ['path', 'title', 'slug', 'status', 'content_type', 'date']) !== []) {
                    $say('the manifest lists ' . count($items) . ' of ' . count($markdown));
                }
                foreach (preg_grep('#^revisions/#', $names) as $name) {
                    $revision = (array)json_decode($text[$name], true);
                    if (!in_array($revision['post'] ?? '', $markdown, true) || $as(basename((string)$revision['post'], '.md')) !== $as($revision['slug'])) {
                        $say('the revision of ' . ($revision['slug'] ?? '?') . ' names "' . ($revision['post'] ?? '') . '"');
                    }
                }
                // Each post that is out has its page in the static copy, and
                // is in its archive once, unless it went out after that was made.
                $cards = [];
                foreach (preg_grep('#^static/stream/(?:page/\d+/)?index\.html$#', $names) as $name) {
                    preg_match_all('~<article\b[^>]*data-stream-url="[^"]*/stream/([^"/]+)/~', $text[$name], $match);
                    $cards = array_merge($cards, $match[1]);
                }
                $listed = max($listed, count($cards));
                $cards = array_count_values(array_map($as, $cards));
                $after = in_array($export['at'], ['static_index', 'static_pages', 'static_late_posts'], true);
                foreach ($rows as $row) {
                    if ($row['status'] !== 'published') {
                        continue;
                    }
                    if (!in_array(($row['post_type'] === 'page' ? 'static/pages/' : 'static/stream/') . $row['slug'] . '/index.html', $names, true) && !($row['post_type'] === 'page' && $export['at'] === 'static_late_posts')) {
                        $say($row['slug'] . ' has no page in the static copy');
                    }
                    $count = $cards[$as($row['slug'])] ?? 0;
                    if ($row['post_type'] === 'stream' && $count !== 1 && !($count === 0 && $row['slug'] === $slug && $after)) {
                        $say($row['slug'] . ' is in the static archive ' . $count . ' times');
                    }
                }
                foreach (array_merge(['static/index.html', 'static/feed.xml', 'static/sitemap.xml'], preg_grep('#^static/stream/(?:page/\d+/)?index\.html$#', $names)) as $name) {
                    preg_match_all('#/stream/([a-z0-9-]+)/(?:index\.html)?["<\#]#', $text[$name] ?? '', $match);
                    foreach (array_unique($match[1]) as $linked) {
                        if ($linked !== 'page' && !in_array('static/stream/' . $linked . '/index.html', $names, true)) {
                            $say($name . ' links ' . $linked . ', which has no page');
                        }
                    }
                }
                // As it was before the change.
                $pdo->exec("DELETE FROM {$posts} WHERE slug = 'brand-new'");
                $restore();
            }
        }
        // A draft goes out at the address another post gives up (Work 95): the
        // words that each address has in the static copy, by the step.
        $draft = "UPDATE {$posts} SET slug = 'out-3', content_front_matter = REPLACE(content_front_matter, 'waiting', 'out-3'), status = 'published', published_at = UTC_TIMESTAMP(), sort_time = NULL WHERE slug = 'waiting'";
        $taken = [];
        foreach (['gets another one' => $changes['a post gets another address'][1], 'goes to Drafts at another one' => "UPDATE {$posts} SET slug = 'out-9', status = 'draft', sort_time = NULL WHERE slug = 'out-3'"] as $label => $given) {
            for ($when = 0, $steps = 1; $when < $steps; $when++) {
                $export = $build($when, [$given, $draft], null);
                $steps = $export['steps'];
                $words = static fn(string $slug): string => preg_match('/Words of ([a-z0-9-]+)\./', $export['text']['static/stream/' . $slug . '/index.html'] ?? '', $match) === 1 ? $match[1] : '';
                if ($export['at'] !== '') {
                    $taken[$label][json_encode([$words('out-3'), $words('out-9'), count(array_keys($export['names'], 'static/stream/out-3/index.html', true))])][] = $export['at'];
                }
                $restore();
            }
        }
        bts_out(['built' => $built, 'steps' => $steps, 'listed' => $listed, 'wrong' => $wrong, 'taken' => array_map(static fn(array $found): array => array_map(static fn(array $at): string => count($at) . ' (' . implode(', ', array_unique($at)) . ')', $found), $taken)]);
        PHP);
    bts_expect((int)($report['steps'] ?? 0) > 20 && (int)($report['listed'] ?? 0) >= 5, 'The exports are built a unit at a time, in ' . ($report['steps'] ?? 0) . ' steps, and their static archives list posts');
    bts_check_same((array)($report['wrong'] ?? ['?']), [], 'In ' . ($report['built'] ?? 0) . ' exports, a post or a Page going out, made, renamed, moved to Drafts, or moved there and back before each step in turn, what isn\'t in them once');
    bts_check_same(array_map('array_keys', (array)($report['taken'] ?? [])), ['gets another one' => ['["waiting","out-3",1]'], 'goes to Drafts at another one' => ['["waiting","",1]']], 'A draft that goes out at the address another post gives up, before each step in turn, has the one page there, and the other post has its own at its new address alone (' . bts_show($report['taken'] ?? null) . '):');
    bts_site_stop($site);
});

bts_finish('Export resume test');
