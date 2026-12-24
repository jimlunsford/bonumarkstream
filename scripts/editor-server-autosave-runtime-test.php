<?php
/**
 * Editor server autosave test (Work 59A, L42).
 *
 * The editor autosaves a post to the server every 30 seconds, under the same
 * bonumark-autosave: key as its browser copy. Opening a post that has a
 * server autosave offers to restore it. Once the post is saved, its server
 * autosave must go, or reopening the post offers an older version back. A
 * save the server refuses keeps it.
 *
 * In Chrome, against a disposable install:
 *
 * - a Stream Post is edited until autosave stores it on the server; a save
 *   the server refuses (a slug another post uses) keeps the record and
 *   reopening the post offers it; Update Post deletes it, and reopening the
 *   post offers no restore;
 * - the same for a published Page with the Page editor's Save, refused for
 *   a change of its live URL that was not confirmed;
 * - the same for a new Page saved from Admin → Pages → New;
 * - another post's server autosave is kept throughout, and restoring it in a
 *   browser whose time zone is Asia/Kathmandu (UTC+05:45) labels it with
 *   the time the server kept it, in that zone (Work 66D);
 * - a draft whose title the site made: its copy keeps no title of its own,
 *   and restoring it once the draft was saved in another window leaves the
 *   title the draft has now (Work 77A).
 *
 * BMS_EDITOR_SERVER_AUTOSAVE_TEST_SOURCE optionally selects the application
 * tree to test, for example a checkout of an earlier commit. Requires Chrome
 * and the playwright-core module (NODE_PATH), and BMS_DB_* with
 * BMS_DB_DANGER_RESET=1. BMS_EDITOR_SERVER_AUTOSAVE_REPORT optionally names
 * a directory to keep the browser log and results in.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

// The longest the browser may take, in seconds; it usually takes under 15.
const EDITOR_SERVER_AUTOSAVE_LIMIT = 240;

$source = (string)getenv('BMS_EDITOR_SERVER_AUTOSAVE_TEST_SOURCE') ?: dirname(__DIR__);
$keepReport = (string)getenv('BMS_EDITOR_SERVER_AUTOSAVE_REPORT') !== '';
$report = $keepReport ? (string)getenv('BMS_EDITOR_SERVER_AUTOSAVE_REPORT') : sys_get_temp_dir() . '/bms-editor-server-autosave-' . bin2hex(random_bytes(4));

bts_section('Editor server autosave', static function () use ($source, $report): void {
    if (!bts_check(bts_node_module('playwright-core'), 'Node.js can load playwright-core (set NODE_PATH)')) {
        return;
    }

    $site = bts_site_start(['source' => $source]);
    $base = bts_site($site)['base'];
    $path = rtrim((string)bts_site($site)['path'], '/');
    $keys = [
        'post' => 'bonumark-autosave:' . $path . '/admin/edit.php:file:server-post.md',
        'page' => 'bonumark-autosave:' . $path . '/admin/page-edit.php:file:server-page.md',
        'new-page' => 'bonumark-autosave:' . $path . '/admin/page-new.php:new-stream-post',
        'other' => 'bonumark-autosave:' . $path . '/admin/edit.php:file:server-other-post.md',
        'draft' => 'bonumark-autosave:' . $path . '/admin/edit.php:file:server-draft.md',
    ];
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $insert = $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, ?, ?, 'published', ?, '', ?, '{}', ?, ?, ?, NULL, '2026-01-05', NULL, ?, '2026-01-05 09:00:00', '2026-01-05 09:00:00', '2026-01-05 09:00:00')");
        foreach ([['server-post', 'stream'], ['server-other-post', 'stream'], ['server-page', 'page'], ['server-other-page', 'page']] as [$slug, $type]) {
            $body = "\nFirst paragraph.\n";
            $insert->execute([$owner, ucwords(str_replace('-', ' ', $slug)), $slug, $type, $body, $type === 'page' ? 'Page' : 'Stream', $type === 'page' ? 'page' : 'stream',
                'content/' . ($type === 'page' ? 'pages/published' : 'published') . '/' . $slug . '.md', hash('sha256', $body)]);
        }
        // A draft at the owner's own address, with what the site made from its text.
        $insert->execute([$owner, 'First words here', 'server-draft', 'stream', "\nFirst words here.\n", 'Stream', 'stream', 'content/drafts/server-draft.md', hash('sha256', 'draft')]);
        $pdo->exec('UPDATE `' . $prefix . "posts` SET status = 'draft', published_at = NULL, description = 'First words here.', content_front_matter = '{\"seo_title\":\"First words here\"}' WHERE slug = 'server-draft'");
        // Another post's server autosave, which no save here may delete.
        $pdo->prepare('INSERT INTO `' . $prefix . "autosaves` (user_id, draft_key, title, slug, section, filename, markdown, fields_json, created_at, updated_at) VALUES (?, ?, 'Server Other Post', 'server-other-post', 'published', 'server-other-post.md', 'Autosaved text of another post.', '{}', NOW(), NOW())")
            ->execute([$owner, substr(hash('sha256', (string)$arguments['other']), 0, 64)]);
        bts_out(['seeded' => 4]);
        PHP, ['other' => $keys['other']]);

    $record = static function (string $key) use ($site): ?array {
        return bts_row($site, 'autosaves', 'draft_key = ?', [substr(hash('sha256', $key), 0, 64)]) ?: null;
    };

    @mkdir($report, 0700, true);
    foreach (glob($report . '/continue-*') ?: [] as $flag) {
        @unlink($flag);
    }
    $log = $report . '/browser.log';
    @unlink($log);
    $points = [];
    $expected = ['post-autosaved', 'post-refused', 'post-saved', 'page-autosaved', 'page-refused', 'page-saved', 'new-page-autosaved', 'new-page-saved', 'draft-autosaved', 'draft-restored', 'other-restored'];
    $results = [];
    $browser = bts_start(['node', __DIR__ . '/editor-server-autosave-browser-test.cjs', $base, BTS_OWNER_PASSWORD, $report], $log);
    // The browser stops at each point until the database has been read. Each
    // of its waits has a time limit, and so has the whole run: a browser that
    // stops answering is stopped, and the test fails.
    $deadline = microtime(true) + EDITOR_SERVER_AUTOSAVE_LIMIT;
    $read = 0;
    $status = -1;
    $late = false;
    while (true) {
        $state = proc_get_status($browser);
        $output = (string)@file_get_contents($log);
        while (($end = strpos($output, "\n", $read)) !== false) {
            $line = substr($output, $read, $end - $read);
            $read = $end + 1;
            if (preg_match('/^POINT (\S+) (\{.*\})$/', trim($line), $m) === 1) {
                $data = json_decode($m[2], true) ?: [];
                $kind = (string)($data['kind'] ?? '');
                $points[$m[1]] = $data + ['record' => $kind !== '' && isset($keys[$kind]) ? $record($keys[$kind]) : null, 'other' => $record($keys['other'])];
                if ($m[1] === 'draft-autosaved') {
                    // What a save in another window leaves.
                    bts_pdo()->exec('UPDATE `' . bts_site($site)['prefix'] . "posts` SET title = 'Second words here', description = 'Second words here.', content_body = '\nSecond words here.\n', content_front_matter = '{\"seo_title\":\"Second words here\"}' WHERE slug = 'server-draft'");
                }
                @file_put_contents($report . '/continue-' . $m[1], '1');
            }
        }
        if (!$state['running']) {
            $status = (int)$state['exitcode'];
            break;
        }
        if (microtime(true) > $deadline) {
            $late = true;
            break;
        }
        usleep(50000);
    }
    bts_stop($browser);
    if (!bts_check($status === 0 && array_keys($points) === $expected, 'Chrome completed every step' . ($late ? ', and was stopped after ' . EDITOR_SERVER_AUTOSAVE_LIMIT . ' seconds' : '') . ' (' . implode(', ', array_keys($points)) . ')')) {
        fwrite(STDOUT, (string)@file_get_contents($log));
    }

    foreach ([
        'post' => ['the Stream Post', 'Update Post', 'already uses this slug', 'that takes another post\'s slug'],
        'page' => ['the Page', 'the Page editor\'s Save', 'Confirm the live URL change', 'that changes its live URL without confirming it'],
    ] as $kind => [$label, $button, $refusal, $why]) {
        $autosaved = $points[$kind . '-autosaved'] ?? [];
        bts_check(str_contains((string)($autosaved['record']['markdown'] ?? ''), 'Autosaved text.'), 'Autosave stores ' . $label . ' on the server');
        $refused = $points[$kind . '-refused'] ?? [];
        bts_check(str_contains((string)($refused['notice'] ?? ''), $refusal), 'The server refuses a save of ' . $label . ' ' . $why);
        bts_check(($refused['record'] ?? null) !== null, 'A save of ' . $label . ' the server refuses keeps its server autosave');
        bts_check(($refused['banner'] ?? false) === true, 'Reopening ' . $label . ' after the refused save offers to restore the server autosave');
        $saved = $points[$kind . '-saved'] ?? [];
        bts_check(array_key_exists('record', $saved) && $saved['record'] === null && ($saved['banner'] ?? true) === false, 'Once ' . $button . ' saves ' . $label . ', it has no server autosave, and reopening it offers no restore (' . (($saved['record'] ?? null) === null ? 'no record' : 'record kept') . ', ' . (($saved['banner'] ?? true) ? 'restore offered' : 'no restore') . ')');
    }
    $newAutosaved = $points['new-page-autosaved'] ?? [];
    bts_check(str_contains((string)($newAutosaved['record']['markdown'] ?? ''), 'Autosaved text.'), 'Autosave stores a new Page on the server');
    $newSaved = $points['new-page-saved'] ?? [];
    bts_check(array_key_exists('record', $newSaved) && $newSaved['record'] === null && ($newSaved['banner'] ?? true) === false, 'Once a new Page is saved, it has no server autosave, and a new Page offers no restore (' . (($newSaved['record'] ?? null) === null ? 'no record' : 'record kept') . ', ' . (($newSaved['banner'] ?? true) ? 'restore offered' : 'no restore') . ')');
    $kept = array_filter($points, static fn(array $point): bool => ($point['other'] ?? null) !== null);
    bts_check(count($points) === count($expected) && count($kept) === count($expected), 'Another post\'s server autosave is kept at every step (' . count($kept) . ' of ' . count($expected) . ')');

    $copy = $points['draft-autosaved']['record'] ?? [];
    bts_check(str_contains((string)($copy['markdown'] ?? ''), 'First words here.') && ($copy['title'] ?? null) === '', 'The copy of a draft whose title the site made holds its text and no title (' . bts_show($copy['title'] ?? null) . ')');
    $draft = $points['draft-restored'] ?? [];
    bts_check(($draft['banner'] ?? false) === true && str_contains((string)($draft['text'] ?? ''), 'First words here.') && ($draft['title'] ?? '') === 'Second words here' && ($draft['slug'] ?? '') === 'server-draft',
        'Restored after a save in another window, the copy gives back the text, and the title and address are the draft\'s own now (' . ($draft['title'] ?? '') . ', ' . ($draft['slug'] ?? '') . ')');

    // The server keeps an autosave's time in UTC. Chrome writes the label
    // with en-US's toLocaleString(); its spaces may be narrow or no-break.
    $restored = $points['other-restored'] ?? [];
    $keptAt = (string)($restored['record']['updated_at'] ?? '');
    $expectedLabel = $keptAt === '' ? '' : 'Restored server autosave from '
        . (new DateTimeImmutable($keptAt, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Kathmandu'))->format('n/j/Y, g:i:s A');
    $shownLabel = (string)preg_replace('/[\x{00A0}\x{202F}\x{2009}]/u', ' ', (string)($restored['label'] ?? ''));
    bts_check(($restored['banner'] ?? false) === true && $expectedLabel !== '' && $shownLabel === $expectedLabel, 'Restoring a server autosave labels it with the time the server kept it, in the browser\'s time zone (kept at ' . $keptAt . ' UTC; shown "' . $shownLabel . '", expected "' . $expectedLabel . '")');

    foreach ([['server-post', 'stream', 'Stream Post'], ['server-page', 'page', 'Page']] as [$slug, $type, $label]) {
        $row = bts_row($site, 'posts', 'slug = ? AND post_type = ?', [$slug, $type]);
        bts_check(str_contains((string)($row['content_body'] ?? ''), 'Saved for real.'), 'The ' . $label . ' save reached the database');
    }
});

if (!$keepReport) {
    bts_remove_tree($report);
}
bts_finish('Editor server autosave test');
