<?php
/**
 * Exports and imports in steps, run from one click: browser regression test
 * (Work 59B, J7).
 *
 * A disposable install holds six published Stream Posts and a Page. Its
 * copy of the application is changed for the test so each export or import
 * step does one unit of work, a post or an item, and so a step fails while
 * the file step-fault.txt exists; a request hook holds each step at least
 * 0.4 seconds and answers it with HTTP 500 while http-fault.txt exists.
 * Then, in Chrome under the Admin's Content Security Policy
 * (scripts/stepped-operations-browser-test.cjs):
 *
 * - One click on Export Markdown runs every step and downloads the export,
 *   which holds every post and the Page; the status line, a live region,
 *   says each step's progress.
 * - Pause, selected while a step runs, lets that step finish and sends no
 *   other; the screen says it paused and offers Continue Export, which
 *   finishes the export.
 * - A step that fails stops the run with its message; a step the server
 *   answers with HTTP 500 stops it too, and Continue Export goes on.
 * - One click on Confirm Import runs every step and opens Content with the
 *   import's result; Pause, a failing step and Continue Import work as for
 *   an export, and every item is imported once.
 * - The controls draw only --admin-* token colors, their text meets WCAG AA
 *   contrast, and nothing overflows, at 1440 x 900 and 390 x 844.
 * - Without JavaScript, each step takes one click on Continue Export or
 *   Continue Import, as before, and no Pause is shown.
 *
 * BMS_STEPPED_OPERATIONS_TEST_SOURCE optionally selects the application
 * tree to test, for example a checkout of an earlier commit.
 * BMS_STEPPED_OPERATIONS_EVIDENCE names a folder to keep the screenshots in.
 * Needs Chrome and the playwright-core module (NODE_PATH). Requires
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

$source = (string)getenv('BMS_STEPPED_OPERATIONS_TEST_SOURCE') ?: dirname(__DIR__);

/** A JSON import file of $count posts with $status, named stepped-$name-1 and on. */
function stepped_import_file(string $path, string $name, int $count, string $status = 'draft'): string
{
    $posts = [];
    for ($number = 1; $number <= $count; $number++) {
        $posts[] = ['title' => 'Stepped ' . $name . ' ' . $number, 'slug' => 'stepped-' . $name . '-' . $number, 'body' => 'Item ' . $number . ' of the ' . $name . ' import.', 'date' => '2026-01-' . sprintf('%02d', $number), 'status' => $status];
    }
    file_put_contents($path, json_encode(['posts' => $posts], JSON_UNESCAPED_SLASHES));
    return $path;
}

/** The Markdown files of Stream Posts and Pages in an export ZIP. */
function stepped_zip_documents(string $file): array
{
    $zip = new ZipArchive();
    if ($file === '' || $zip->open($file, ZipArchive::CHECKCONS) !== true) {
        return ['open' => false, 'posts' => 0, 'pages' => 0];
    }
    $posts = 0;
    $pages = 0;
    for ($index = 0; $index < $zip->numFiles; $index++) {
        $name = (string)$zip->getNameIndex($index);
        $posts += preg_match('#^markdown/posts/published/[^/]+\.md$#', $name);
        $pages += preg_match('#^markdown/pages/published/[^/]+\.md$#', $name);
    }
    $zip->close();
    return ['open' => true, 'posts' => $posts, 'pages' => $pages];
}

/** The steps of a scenario: how many asked for JSON, and every action. */
function stepped_steps(array $steps): array
{
    $json = array_values(array_filter($steps, static fn(array $step): bool => !empty($step['json'])));
    return ['json' => count($json), 'all' => count($steps), 'actions' => implode(', ', array_map(static fn(array $step): string => $step['action'] . (!empty($step['json']) ? ' (JSON)' : ''), $steps))];
}

bts_section('Exports and imports in steps', static function () use ($source): void {
    $hook = sys_get_temp_dir() . '/bms-stepped-hook-' . bin2hex(random_bytes(4)) . '.php';
    $site = bts_site_start(['source' => $source, 'request_hook' => $hook]);
    $root = bts_site($site)['root'];
    file_put_contents($hook, "<?php\n// Each export or import request is held a moment, so a step is still\n// running when Pause is selected, and fails with HTTP 500 while\n// http-fault.txt exists; slow-steps.txt holds it longer.\nif ((\$_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && preg_match('#/admin/(export|import)\\.php#', (string)(\$_SERVER['REQUEST_URI'] ?? '')) === 1) {\n    if (is_file(" . var_export($root . '/http-fault.txt', true) . ")) {\n        http_response_code(500);\n        header('Content-Type: text/plain; charset=utf-8');\n        echo 'Injected server error.';\n        exit;\n    }\n    usleep(is_file(" . var_export($root . '/slow-steps.txt', true) . ") ? 2000000 : 400000);\n}\n");

    // One unit of work a step, and a failure step-fault.txt switches on.
    $changes = [
        '/_bonumark_stream/app/export-builder.php' => [
            ["return \$limit > 0 ? max(2.0, min(10.0, \$limit * 0.4)) : 10.0;", 'return 0.0;'],
            ["function bms_export_job_step(array \$job, float \$deadline): array\n{\n", "function bms_export_job_step(array \$job, float \$deadline): array\n{\n    if (is_file(dirname(__DIR__, 2) . '/step-fault.txt')) { throw new RuntimeException('Injected export failure.'); }\n"],
        ],
        '/_bonumark_stream/app/importers.php' => [
            ["return \$limit > 0 ? max(2.0, min(10.0, \$limit * 0.4)) : 10.0;", 'return 0.0;'],
            ["function bms_import_commit_step(array \$preview, array \$context, int \$start, int \$limit, float \$deadline): array\n{\n", "function bms_import_commit_step(array \$preview, array \$context, int \$start, int \$limit, float \$deadline): array\n{\n    if (is_file(dirname(__DIR__, 2) . '/step-fault.txt')) { throw new RuntimeException('Injected import failure.'); }\n"],
        ],
    ];
    $applied = 0;
    foreach ($changes as $file => $replacements) {
        $code = (string)file_get_contents($root . $file);
        foreach ($replacements as [$from, $to]) {
            $code = str_replace($from, $to, $code, $count);
            $applied += $count;
        }
        file_put_contents($root . $file, $code);
    }
    if (!bts_check($applied === 4, 'The install takes one unit of work a step, and its steps can be made to fail (' . $applied . ' of 4 changes)')) {
        bts_site_stop($site);
        return;
    }

    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $post = $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, ?, ?, 'published', ?, '', ?, '{}', ?, ?, ?, NULL, '2026-01-05', NULL, 'x', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())");
        for ($number = 1; $number <= 6; $number++) {
            $post->execute([$owner, 'Stepped post ' . $number, 'stepped-post-' . $number, 'stream', "\nPost " . $number . ".\n", 'Stream', 'stream', 'content/published/stepped-post-' . $number . '.md']);
        }
        $post->execute([$owner, 'Stepped page', 'stepped-page', 'page', "\nA Page.\n", 'Page', 'page', 'content/pages/published/stepped-page.md']);
        bms_stream_sort_keys_refresh_all();
        PHP);

    $resolve = proc_open(['node', '-e', "require.resolve('playwright-core')"], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (!bts_check(proc_close($resolve) === 0, 'Node.js can load playwright-core (set NODE_PATH)')) {
        bts_site_stop($site);
        return;
    }
    $report = sys_get_temp_dir() . '/bms-stepped-' . bin2hex(random_bytes(4));
    mkdir($report, 0700, true);
    $files = [
        'oneClick' => stepped_import_file($report . '/one-click.json', 'click', 8),
        'pause' => stepped_import_file($report . '/pause.json', 'pause', 8),
        'shots' => stepped_import_file($report . '/shots.json', 'shots', 8),
        // Scheduled with no time: each is imported as a draft, with a note.
        'notes' => stepped_import_file($report . '/notes.json', 'noted', 6, 'scheduled'),
        'noScript' => stepped_import_file($report . '/no-script.json', 'plain', 5),
    ];
    $arguments = json_encode(['password' => BTS_OWNER_PASSWORD, 'root' => $root, 'files' => $files]);
    $browser = proc_open(['node', __DIR__ . '/stepped-operations-browser-test.cjs', bts_site($site)['base'], (string)$arguments, $report], [0 => ['pipe', 'r'], 1 => ['file', $report . '/browser.log', 'w'], 2 => ['file', $report . '/browser.log', 'a']], $pipes);
    fclose($pipes[0]);
    $status = proc_close($browser);
    $result = json_decode((string)@file_get_contents($report . '/results.json'), true) ?: [];
    if (!bts_check($status === 0 && $result !== [], 'Chrome ran the stepped export and import checks')) {
        fwrite(STDOUT, (string)@file_get_contents($report . '/browser.log'));
    }

    // Export, one click.
    $oneClick = (array)($result['export']['oneClick'] ?? []);
    $steps = stepped_steps((array)($oneClick['steps'] ?? []));
    $zip = stepped_zip_documents((string)($oneClick['zip'] ?? ''));
    bts_check(($oneClick['clicks'] ?? 0) === 1 && $steps['json'] >= 3 && $zip['open'], 'One click on Export Markdown runs every step and downloads the export (' . $steps['all'] . ' requests: ' . $steps['actions'] . ')');
    bts_check($zip['posts'] === 6 && $zip['pages'] === 1, 'The export holds every Stream Post and the Page (' . $zip['posts'] . ' posts, ' . $zip['pages'] . ' Page)');
    $screen = (array)($oneClick['screen'] ?? []);
    bts_check(($screen['status'] ?? '') === 'The export is ready. The download starts now.' && empty($screen['pauseVisible']) && empty($screen['continueVisible']) && empty($screen['cancelVisible']), 'The status line says the download starts, and no control is left to select ("' . ($screen['status'] ?? '') . '")');
    bts_check(str_contains((string)($oneClick['url'] ?? ''), '/admin/export.php') && !str_contains((string)($oneClick['url'] ?? ''), 'continue=auto'), 'Export takes continue=auto out of its address once the steps run (' . ($oneClick['url'] ?? '') . ')');

    // Export, Pause and Continue.
    $pause = (array)($result['export']['pause'] ?? []);
    $screen = (array)($pause['screen'] ?? []);
    bts_check(($pause['pausing']['text'] ?? '') === 'Pausing…' && ($pause['pausing']['disabled'] ?? '') === 'true' && ($pause['answer'] ?? 0) === 200, 'Pause, selected while a step runs, says Pausing… and lets the step finish (HTTP ' . ($pause['answer'] ?? 'none') . ')');
    bts_check(isset($pause['stepsAtPause']) && ($pause['stepsAtPause'] ?? -1) === ($pause['stepsAfterWait'] ?? -2), 'No step is sent after the paused one (' . ($pause['stepsAtPause'] ?? '?') . ' requests when it paused, ' . ($pause['stepsAfterWait'] ?? '?') . ' 1.5 seconds later)');
    bts_check(str_starts_with((string)($screen['status'] ?? ''), 'Paused. ') && str_contains((string)($screen['status'] ?? ''), '(part ') && !empty($screen['continueVisible']) && ($screen['continueText'] ?? '') === 'Continue Export' && empty($screen['pauseVisible']) && ($screen['focused'] ?? '') === 'Continue Export', 'A paused export says how far it came and offers Continue Export, which has the focus ("' . ($screen['status'] ?? '') . '")');
    $steps = stepped_steps((array)($pause['steps'] ?? []));
    $zip = stepped_zip_documents((string)($pause['zip'] ?? ''));
    bts_check($zip['open'] && $zip['posts'] === 6 && $steps['json'] > (int)($pause['stepsAtPause'] ?? 0) - 1, 'Continue Export resumes the paused export, which downloads complete (' . $steps['actions'] . ')');

    // Export, failures.
    $failure = (array)($result['export']['failure'] ?? []);
    $failed = (array)($failure['failed'] ?? []);
    bts_check(($failed['error'] ?? '') === 'Export failed. No download was created. Injected export failure.' && !empty($failed['errorVisible']) && ($failure['stepsSent'] ?? -1) === 1, 'A failing step stops the export and shows its message ("' . ($failed['error'] ?? '') . '", ' . ($failure['stepsSent'] ?? '?') . ' step sent)');
    bts_check(empty($failed['continueVisible']) && empty($failed['pauseVisible']) && empty($failed['cancelVisible']) && ($failure['progressAfterReload'] ?? -1) === 0, 'The failed export offers nothing to continue, and Export shows no export in progress once reloaded');
    $httpFailure = (array)($result['export']['httpFailure'] ?? []);
    $failed = (array)($httpFailure['failed'] ?? []);
    bts_check(str_contains((string)($failed['error'] ?? ''), 'HTTP 500') && !empty($failed['continueVisible']) && ($failed['continueText'] ?? '') === 'Continue Export' && empty($failed['pauseVisible']), 'A step the server answers with an error stops the export, says so, and offers Continue Export ("' . ($failed['error'] ?? '') . '")');
    $zip = stepped_zip_documents((string)($httpFailure['zip'] ?? ''));
    bts_check($zip['open'] && $zip['posts'] === 6, 'Continue Export after the error resumes the export, which downloads complete');

    $ready = (array)($result['export']['ready'] ?? []);
    $waiting = (array)($ready['waiting'] ?? []);
    $zip = stepped_zip_documents((string)($ready['zip'] ?? ''));
    bts_check(($waiting['heading'] ?? '') === 'Markdown export ready' && ($waiting['button'] ?? '') === 'Download Export' && ($waiting['status'] ?? '') === 'The export is ready to download.', 'An export whose download did not start waits on Export with Download Export ("' . ($waiting['heading'] ?? '') . '", "' . ($waiting['button'] ?? '') . '")');
    bts_check($zip['open'] && $zip['posts'] === 6 && $zip['pages'] === 1, 'Download Export downloads the waiting export');

    // Import, one click.
    $oneClick = (array)($result['import']['oneClick'] ?? []);
    $steps = stepped_steps((array)($oneClick['steps'] ?? []));
    $flashes = implode(' | ', (array)($oneClick['flashes'] ?? []));
    bts_check(($oneClick['clicks'] ?? 0) === 1 && $steps['json'] === 8 && str_contains((string)($oneClick['url'] ?? ''), '/admin/content.php?status=draft'), 'One click on Confirm Import runs every step and opens Content (' . $steps['all'] . ' requests, ' . $steps['json'] . ' asked for JSON; ' . ($oneClick['url'] ?? '') . ')');
    bts_check(str_contains($flashes, 'Import complete. Processed all 8 prepared item(s). Imported 8 item(s).'), 'Content shows the result of the import ("' . $flashes . '")');
    $line = (array)($oneClick['statusLine'] ?? []);
    bts_check(isset($line['hidden']) && $line['hidden'] === false && ($line['display'] ?? 'none') !== 'none' && ($line['height'] ?? 1) == 0 && ($line['text'] ?? 'x') === '', 'Before the import starts, its status line is in the page, empty and taking no room, so screen readers announce its first message (' . json_encode($line) . ')');

    // Import, Pause, a failing step and Continue.
    $pause = (array)($result['import']['pause'] ?? []);
    $screen = (array)($pause['screen'] ?? []);
    bts_check(($pause['pausing']['text'] ?? '') === 'Pausing…' && ($pause['answer'] ?? 0) === 200 && isset($pause['stepsAtPause']) && ($pause['stepsAtPause'] ?? -1) === ($pause['stepsAfterWait'] ?? -2), 'Pause lets the import step finish and sends no other (' . ($pause['stepsAtPause'] ?? '?') . ' then ' . ($pause['stepsAfterWait'] ?? '?') . ' requests)');
    // Each import step is one item, so the steps sent when it paused are the
    // items done; Pause normally lands on the first.
    $done = (int)($pause['stepsAtPause'] ?? 0);
    $progress = 'Progress: ' . $done . ' of 8 prepared item(s) processed. Imported so far: ' . $done . '. Skipped so far: 0.';
    bts_check($done >= 1 && $done < 8 && ($screen['status'] ?? '') === 'Paused. ' . $progress && ($screen['continueText'] ?? '') === 'Continue Import' && empty($screen['pauseVisible']) && ($pause['start'] ?? '') === (string)($done + 1), 'A paused import says how far it came, offers Continue Import, and starts the next step at the next item ("' . ($screen['status'] ?? '') . '"; start item ' . ($pause['start'] ?? '?') . ')');
    $failed = (array)($pause['failed'] ?? []);
    bts_check(($failed['error'] ?? '') === 'Injected import failure.' && !empty($failed['errorVisible']) && !empty($failed['continueVisible']) && ($failed['continueText'] ?? '') === 'Continue Import' && empty($failed['pauseVisible']) && ($pause['failedSteps'] ?? -1) === 1, 'A failing step stops the import with its message and offers Continue Import ("' . ($failed['error'] ?? '') . '")');
    bts_check(($failed['status'] ?? '') === $progress, 'Continue Import takes Paused out of the status line, which keeps the progress when the step fails ("' . ($failed['status'] ?? '') . '")');
    $flashes = implode(' | ', (array)($pause['flashes'] ?? []));
    $steps = stepped_steps((array)($pause['resumeSteps'] ?? []));
    $imported = bts_run($site, <<<'PHP'
        bts_out([
            'pause' => (int)$pdo->query('SELECT COUNT(*) FROM `' . $prefix . "posts` WHERE slug LIKE 'stepped-pause-%'")->fetchColumn(),
            'click' => (int)$pdo->query('SELECT COUNT(*) FROM `' . $prefix . "posts` WHERE slug LIKE 'stepped-click-%'")->fetchColumn(),
            'plain' => (int)$pdo->query('SELECT COUNT(*) FROM `' . $prefix . "posts` WHERE slug LIKE 'stepped-plain-%'")->fetchColumn(),
        ]);
        PHP);
    bts_check(str_contains((string)($pause['url'] ?? ''), '/admin/content.php') && str_contains($flashes, 'Import complete. Processed all 8 prepared item(s). Imported 8 item(s).') && $steps['json'] === 8 - $done, 'Continue Import resumes the import, which finishes in the remaining ' . (8 - $done) . ' steps ("' . $flashes . '")');
    bts_check(($imported['click'] ?? 0) === 8 && ($imported['pause'] ?? 0) === 8, 'Every item is imported once (' . ($imported['click'] ?? 0) . ' and ' . ($imported['pause'] ?? 0) . ' of 8)');

    // Import, what every step reports.
    $notes = (array)($result['import']['notes'] ?? []);
    $steps = stepped_steps((array)($notes['steps'] ?? []));
    $shown = (array)($notes['flashes'] ?? []);
    $drafted = '6 scheduled item(s) were imported as drafts because their scheduled time was missing or had already passed: Stepped noted 1, Stepped noted 2, Stepped noted 3, Stepped noted 4, Stepped noted 5, and others.';
    bts_check($steps['json'] === 6 && count($shown) === 1 && str_starts_with((string)($shown[0] ?? ''), 'Import complete. Processed all 6 prepared item(s). Imported 6 item(s).') && substr_count((string)($shown[0] ?? ''), $drafted) === 1, 'An import admin-steps.js runs reports what every step did once, in its last message (' . $steps['json'] . ' steps; "' . implode(' | ', $shown) . '")');

    // The controls.
    foreach (['export-running', 'export-paused', 'export-stopped', 'import-running', 'import-paused', 'import-stopped'] as $state) {
        foreach (['desktop' => '1440 x 900', 'phone' => '390 x 844'] as $viewport => $size) {
            $shot = (array)($result['shots'][$state][$viewport] ?? []);
            $violations = (array)($shot['palette']['violations'] ?? ['not captured']);
            bts_check($shot !== [] && $violations === [] && (int)($shot['palette']['checked'] ?? 0) > 0, 'The ' . str_replace('-', ' ', $state) . ' controls at ' . $size . ' draw only --admin-* token colors' . ($violations === [] ? '' : ': ' . implode('; ', array_slice($violations, 0, 3))));
            $contrast = (array)($shot['contrast'] ?? []);
            $low = array_filter($contrast, static fn(array $item): bool => (float)$item['ratio'] < 4.5);
            bts_check($contrast !== [] && $low === [], 'The ' . str_replace('-', ' ', $state) . ' controls at ' . $size . ' meet WCAG AA contrast (' . implode(', ', array_map(static fn(array $item): string => $item['control'] . ' ' . $item['ratio'] . ':1', $contrast)) . ')');
            bts_check(isset($shot['overflow']) && (int)$shot['overflow'] <= 0, 'The ' . str_replace('-', ' ', $state) . ' screen at ' . $size . ' does not scroll sideways');
        }
    }
    foreach (['export', 'import'] as $kind) {
        foreach (['desktop' => '1440 x 900', 'phone' => '390 x 844'] as $viewport => $size) {
            $running = (array)($result['shots'][$kind . '-running'][$viewport]['layout'] ?? []);
            $paused = (array)($result['shots'][$kind . '-paused'][$viewport]['layout'] ?? []);
            bts_check(isset($running['gap'], $paused['gap']) && $running['gap'] === $paused['gap'], 'At ' . $size . ', Pause stands where Continue ' . ucfirst($kind) . ' stands when paused (' . ($running['gap'] ?? '?') . ' and ' . ($paused['gap'] ?? '?') . ' px below the status line)');
        }
    }
    foreach (['export-running', 'export-paused', 'export-stopped'] as $state) {
        foreach (['desktop' => '1440 x 900', 'phone' => '390 x 844'] as $viewport => $size) {
            $tops = (array)($result['shots'][$state][$viewport]['layout']['tops'] ?? []);
            bts_check(count($tops) === 2 && count(array_unique($tops)) === 1, 'The ' . str_replace('-', ' ', $state) . ' buttons at ' . $size . ' line up (tops ' . implode(', ', $tops) . ')');
        }
    }
    $evidence = (string)getenv('BMS_STEPPED_OPERATIONS_EVIDENCE');
    if ($evidence !== '') {
        @mkdir($evidence, 0755, true);
        foreach (array_merge(glob($report . '/*.png') ?: [], [$report . '/results.json', $report . '/browser.log']) as $file) {
            if (is_file($file)) {
                copy($file, $evidence . '/' . basename($file));
            }
        }
    }

    // Without JavaScript.
    $plain = (array)($result['noScript']['export'] ?? []);
    $pages = (array)($plain['pages'] ?? []);
    $zip = stepped_zip_documents((string)($plain['zip'] ?? ''));
    $prompted = array_filter($pages, static fn(array $page): bool => str_contains(implode(' ', (array)$page['flashes']), 'Select Continue Export to go on.') && !empty($page['continueVisible']) && empty($page['pauseVisible']));
    bts_check($zip['open'] && $zip['posts'] === 6 && ($plain['clicks'] ?? 0) > 3 && count($prompted) === count($pages) && count($pages) === ($plain['clicks'] ?? 0) - 1, 'Without JavaScript, each export step is one click on Continue Export, and the last one downloads (' . ($plain['clicks'] ?? 0) . ' clicks)');
    $plain = (array)($result['noScript']['import'] ?? []);
    $pages = (array)($plain['pages'] ?? []);
    $last = (array)end($pages);
    $prompted = array_filter(array_slice($pages, 0, -1), static fn(array $page): bool => str_contains(implode(' ', (array)$page['flashes']), 'Select Continue Import to go on') && empty($page['pauseVisible']));
    bts_check(($plain['clicks'] ?? 0) === 5 && count($prompted) === 4 && str_contains((string)($last['url'] ?? ''), '/admin/content.php') && str_contains(implode(' ', (array)($last['flashes'] ?? [])), 'Import complete. Processed all 5 prepared item(s). Imported 5 item(s).') && ($imported['plain'] ?? 0) === 5, 'Without JavaScript, each import step is one click on Continue Import (' . ($plain['clicks'] ?? 0) . ' clicks for 5 items)');

    $violations = (array)($result['violations'] ?? []);
    bts_check($violations === [], 'Chrome reports no Content Security Policy violation' . ($violations === [] ? '' : ': ' . implode(' | ', array_slice($violations, 0, 3))));
    $errors = (array)($result['errors'] ?? []);
    bts_check($errors === [], 'Chrome reports no script error or failed step' . ($errors === [] ? '' : ': ' . implode(' | ', array_slice($errors, 0, 6))));
    bts_remove_tree($report);
    @unlink($hook);
    bts_site_stop($site);
});

bts_finish('Stepped operations test');
