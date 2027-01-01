<?php
/**
 * Editor browser copies test (Work 59A, INV3).
 *
 * When autosave fails, the editor keeps a full copy of the post in the
 * browser's localStorage, under a bonumark-autosave: key. The copy must stay
 * until the server has saved the post, and then go. Signing out deletes
 * every copy the install keeps (another install's, at the same address,
 * stay: scripts/browser-copies-installs-runtime-test.php). Nothing else in
 * the browser's storage is touched.
 *
 * In Chrome, against a disposable install, with every autosave request
 * refused:
 *
 * - a Stream Post is edited until autosave fails and a copy is kept;
 * - a save the server refuses (a slug another post uses) keeps the copy;
 * - Update Post saves it, and the next Admin page deletes that copy alone:
 *   another post's copy stays;
 * - the same for a Page and the Page editor's Save;
 * - a copy an earlier version kept, under the post's file and not its id,
 *   goes with the post's own once it is saved (Work 77A);
 * - a draft whose address the site made keeps its copy when a Quick Edit in
 *   another tab changes that address: opened again, it offers the copy, but
 *   not one that a post of another site at the same address, with the same
 *   id, left in the browser (Work 77A);
 * - signing out from the Admin sidebar, from the Logout page, and from the
 *   public account page: offline, or refused by the server, keeps every
 *   copy; a successful sign-out deletes every copy on the page it lands on,
 *   which sets no cookie;
 * - what the editor keeps of the pages a tab has left (Work 95) goes with them;
 * - a link that carries a sign-out code deletes nothing.
 *
 * What the browser remembers of the editor's cards doesn't hide the note at
 * Slug that a published post's address names a place the post no longer
 * shows: the Post URL card opens with that post's editor, though it was
 * closed there or on another post, and though Screen Controls hides it
 * (Work 77A).
 *
 * Throughout, the Screen Controls and sidebar card preferences, the editor's
 * remembered mode, a key of another application, a sessionStorage key, and
 * the public site's service worker registration stay as they were.
 *
 * BMS_EDITOR_COPIES_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit. Requires Chrome and the
 * playwright-core module (NODE_PATH), and BMS_DB_* with BMS_DB_DANGER_RESET=1.
 * BMS_EDITOR_COPIES_REPORT optionally names a directory to keep the browser
 * log and results in.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_EDITOR_COPIES_TEST_SOURCE') ?: dirname(__DIR__);
$keepReport = (string)getenv('BMS_EDITOR_COPIES_REPORT') !== '';
$report = $keepReport ? (string)getenv('BMS_EDITOR_COPIES_REPORT') : sys_get_temp_dir() . '/bms-editor-copies-' . bin2hex(random_bytes(4));

/** The copies (bonumark-autosave: keys) in a localStorage snapshot. */
function copies_in(array $storage): array
{
    $keys = array_values(array_filter(array_keys($storage), static fn(string $key): bool => str_starts_with($key, 'bonumark-autosave:')));
    sort($keys);
    return $keys;
}

function copies_show(array $keys): string
{
    return $keys === [] ? 'none' : implode(', ', $keys);
}

bts_section('Editor browser copies', static function () use ($source, $report): void {
    if (!bts_check(bts_node_module('playwright-core'), 'Node.js can load playwright-core (set NODE_PATH)')) {
        return;
    }

    // The installable-app setting is on, so the public site registers its
    // service worker, and the test can show that nothing here removes it.
    $site = bts_site_start(['source' => $source, 'config' => ['pwa_enabled' => '1']]);
    $ids = bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $insert = $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, ?, ?, 'published', ?, '', ?, '{}', ?, ?, ?, NULL, '2026-01-05', NULL, ?, '2026-01-05 09:00:00', '2026-01-05 09:00:00', '2026-01-05 09:00:00')");
        foreach ([['copy-post', 'stream'], ['copy-other-post', 'stream'], ['copy-page', 'page']] as [$slug, $type]) {
            $body = "\nFirst paragraph.\n";
            $insert->execute([$owner, ucwords(str_replace('-', ' ', $slug)), $slug, $type, $body, $type === 'page' ? 'Page' : 'Stream', $type === 'page' ? 'page' : 'stream',
                'content/' . ($type === 'page' ? 'pages/published' : 'published') . '/' . $slug . '.md', hash('sha256', $body)]);
        }
        // A draft whose title is the owner's and whose address the site made from it.
        $insert->execute([$owner, 'Harbor notes', 'harbor-notes', 'stream', "\nThe tide is out.\n", 'Stream', 'stream', 'content/drafts/harbor-notes.md', hash('sha256', 'moving')]);
        $pdo->exec('UPDATE `' . $prefix . "posts` SET status = 'draft', published_at = NULL WHERE slug = 'harbor-notes'");
        // A check-in that is out, set to City only since its address was made.
        $insert->execute([$owner, 'Checked in at Tempe', 'checked-in-at-kowalski-bar', 'stream', '', 'Stream', 'stream', 'content/published/checked-in-at-kowalski-bar.md', hash('sha256', 'placed')]);
        $pdo->prepare('UPDATE `' . $prefix . "posts` SET content_front_matter = ? WHERE slug = 'checked-in-at-kowalski-bar'")
            ->execute([json_encode(['location_name' => 'Kowalski Bar', 'location_locality' => 'Tempe', 'location_region' => 'Arizona', 'location_display_mode' => 'city'])]);
        bts_out($pdo->query('SELECT slug, id FROM `' . $prefix . "posts` WHERE post_type = 'stream'")->fetchAll(PDO::FETCH_KEY_PAIR));
        PHP);

    @mkdir($report, 0700, true);
    $log = $report . '/browser.log';
    // Each of the browser's waits has a time limit, and so has the whole run.
    $run = bts_command(['node', __DIR__ . '/editor-autosave-copies-browser-test.cjs', bts_site($site)['base'], BTS_OWNER_PASSWORD, $report, (string)$ids['copy-post'], (string)$ids['harbor-notes'], (string)$ids['checked-in-at-kowalski-bar']], $log, 240);
    $status = $run['status'];
    $result = json_decode((string)@file_get_contents($report . '/results.json'), true) ?: [];
    $points = $result['points'] ?? [];
    $signOutWays = ['sidebar' => 'the Admin sidebar', 'logout-page' => 'the Logout page', 'account' => 'the public account page'];
    $expectedPoints = ['post-copy', 'post-refused', 'post-saved', 'page-copy', 'page-saved', 'draft-moved', 'draft-saved'];
    foreach (array_keys($signOutWays) as $way) {
        array_push($expectedPoints, $way . '-offline', $way . '-refused', $way . '-signed-out');
    }
    $expectedPoints[] = 'forged-link';
    if (!bts_check($status === 0 && array_keys($points) === $expectedPoints, 'Chrome completed every step' . ($run['timed_out'] ? ', and was stopped after 240 seconds' : '') . ' (' . implode(', ', array_keys($points)) . ')')) {
        fwrite(STDOUT, (string)@file_get_contents($log));
    }

    $postKey = (string)($result['postKey'] ?? '');
    $pageKey = (string)($result['pageKey'] ?? '');
    $otherPostKey = (string)($result['otherPostKey'] ?? '');
    $earlierPostKey = (string)($result['earlierPostKey'] ?? '');
    $movingKey = (string)($result['movingKey'] ?? '');
    $otherPageKey = (string)($result['otherPageKey'] ?? '');
    $preserved = is_array($result['preserved'] ?? null) ? $result['preserved'] : [];
    $copies = static fn(string $point): array => copies_in(is_array($points[$point]['local'] ?? null) ? $points[$point]['local'] : []);
    $has = static fn(string $point, string $key): bool => $key !== '' && in_array($key, $copies($point), true);

    bts_check(($result['workers'] ?? 0) >= 1, 'The public site\'s service worker is registered before the editors are used (' . (int)($result['workers'] ?? 0) . ' registration(s))');
    bts_check($has('post-copy', $postKey),'A failed autosave keeps a browser copy of the Stream Post (' . copies_show($copies('post-copy')) . ')');
    $refusal = (string)($points['post-refused']['notice'] ?? '');
    bts_check(str_contains($refusal, 'already uses this slug'), 'The server refuses a save that takes another Stream Post\'s slug');
    bts_check($has('post-refused', $postKey), 'A save the server refuses keeps the copy (' . copies_show($copies('post-refused')) . ')');
    bts_check(!$has('post-saved', $postKey), 'Once Update Post saves the post, its copy is deleted (' . copies_show($copies('post-saved')) . ')');
    bts_check($has('post-saved', $otherPostKey), 'Saving one Stream Post keeps the copy of another (' . copies_show($copies('post-saved')) . ')');
    bts_check($has('post-refused', $earlierPostKey) && !$has('post-saved', $earlierPostKey), 'A copy an earlier version kept under the post\'s file goes with its own');
    bts_check($has('page-copy', $pageKey), 'A failed autosave keeps a browser copy of the Page (' . copies_show($copies('page-copy')) . ')');
    $earlierPageKey = (string)($result['earlierPageKey'] ?? '');
    bts_check(preg_match('/:post:\d+$/D', $pageKey) === 1 && $has('page-copy', $earlierPageKey) && !$has('page-saved', $earlierPageKey), 'It is kept under the Page\'s id, and one an earlier version kept under its file goes with it');
    bts_check(!$has('page-saved', $pageKey), 'Once the Page editor\'s Save saves the Page, its copy is deleted (' . copies_show($copies('page-saved')) . ')');
    bts_check($has('page-saved', $otherPageKey), 'Saving one Page keeps the copy of another (' . copies_show($copies('page-saved')) . ')');
    $moved = $points['draft-moved'] ?? [];
    bts_check(($moved['slug'] ?? '') === 'low-water' && ($moved['source'] ?? '') === 'browser' && str_contains((string)($moved['text'] ?? ''), 'Typed since.') && $has('draft-moved', $movingKey),
        'A draft opened again at the new address a Quick Edit gave it offers this browser\'s copy, and restoring it gives the text back (' . ($moved['slug'] ?? '') . ', ' . (($moved['source'] ?? '') ?: 'no restore') . ')');
    bts_check(($result['otherSite'] ?? true) === false, 'A copy of a post with the same id, made at another time, is not offered, nor one under the post\'s file that is older than the post');
    bts_check(($result['earlierOffered'] ?? '') === 'browser', 'A copy an earlier version kept of the draft under its file is offered');
    bts_check(isset($points['draft-saved']) && !$has('draft-saved', $movingKey), 'Once that draft is saved, its copy is deleted (' . copies_show($copies('draft-saved')) . ')');
    $note = $result['note'] ?? [];
    bts_check(($note['closed'] ?? false) === true && ($note['hidden'] ?? false) === true, 'The note at Slug is seen as the editor opens, though this browser remembers the Post URL card closed, and though Screen Controls hides it (' . bts_show($note) . ')');
    bts_check(($note['cards'] ?? '') === '{"post-url":true}' && ($note['other'] ?? true) === false, 'What the browser remembers stays, and holds for a post without such a note');
    foreach ($signOutWays as $way => $where) {
        $kept = static function (string $point) use ($points, $copies): bool {
            $before = $points[$point]['copiesBefore'] ?? [];
            return is_array($before) && count($before) >= 2 && $copies($point) === $before;
        };
        bts_check($kept($way . '-offline') && ($points[$way . '-offline']['signedIn'] ?? false) === true, 'A sign-out from ' . $where . ' that never reaches the server (offline) keeps every editor copy and the owner signed in (' . copies_show($copies($way . '-offline')) . ')');
        bts_check(($points[$way . '-refused']['status'] ?? 0) === 403 && ($points[$way . '-refused']['signedIn'] ?? false) === true, 'The server refuses a sign-out from ' . $where . ' with a wrong request token (' . ($points[$way . '-refused']['status'] ?? '?') . ')');
        bts_check($kept($way . '-refused'), 'A refused sign-out from ' . $where . ' keeps every editor copy (' . copies_show($copies($way . '-refused')) . ')');
        // What the editor keeps of the pages this tab has left goes with them.
        $left = static fn(string $point): array => copies_in(is_array($points[$point]['session'] ?? null) ? $points[$point]['session'] : []);
        bts_check(($way !== 'sidebar' || $left($way . '-refused') !== []) && $left($way . '-signed-out') === [], 'So it does what this tab keeps of the editors it left (' . count($left($way . '-refused')) . ' before)');
        $before = $points[$way . '-signed-out']['copiesBefore'] ?? [];
        bts_check(is_array($before) && count($before) >= 2 && $copies($way . '-signed-out') === [], 'Signing out from ' . $where . ' deletes every editor copy on the page it lands on (' . (is_array($before) ? count($before) : 0) . ' before, ' . copies_show($copies($way . '-signed-out')) . ' after)');
        bts_check(($points[$way . '-signed-out']['signedOut'] ?? false) === true, 'Signing out from ' . $where . ' signs the owner out');
        $landedAt = (string)($points[$way . '-signed-out']['url'] ?? '');
        bts_check($landedAt !== '' && !str_contains($landedAt, '#') && ($points[$way . '-signed-out']['landingCookies'] ?? null) === '', 'The page a sign-out from ' . $where . ' lands on sets no cookie and keeps no code in its address (' . $landedAt . ')');
    }
    $forgedBefore = $points['forged-link']['copiesBefore'] ?? [];
    bts_check(is_array($forgedBefore) && count($forgedBefore) >= 2 && $copies('forged-link') === $forgedBefore && ($points['forged-link']['signedIn'] ?? false) === true, 'A link that carries a sign-out code deletes no editor copy (' . copies_show($copies('forged-link')) . ')');

    foreach ($expectedPoints as $point) {
        $local = is_array($points[$point]['local'] ?? null) ? $points[$point]['local'] : [];
        $session = is_array($points[$point]['session'] ?? null) ? $points[$point]['session'] : [];
        $changed = [];
        foreach ($preserved['local'] ?? [] as $key => $value) {
            if (($local[$key] ?? null) !== $value) {
                $changed[] = $key;
            }
        }
        foreach ($preserved['session'] ?? [] as $key => $value) {
            if (($session[$key] ?? null) !== $value) {
                $changed[] = 'sessionStorage ' . $key;
            }
        }
        if (!array_key_exists('bonumark-editor-state:global', $local)) {
            $changed[] = 'bonumark-editor-state:global (the remembered editor mode) is gone';
        }
        if (($points[$point]['workers'] ?? -1) !== ($result['workers'] ?? -2)) {
            $changed[] = 'service worker registrations ' . ($result['workers'] ?? '?') . ' -> ' . ($points[$point]['workers'] ?? '?');
        }
        bts_check($preserved !== [] && $changed === [], 'At ' . $point . ', other browser storage is untouched: Screen Controls, sidebar cards, the remembered mode, another application\'s key, sessionStorage, ' . ($result['workers'] ?? 0) . ' service worker registration(s)' . ($changed === [] ? '' : ' (changed: ' . implode(', ', $changed) . ')'));
    }

    foreach ([['copy-post', 'stream', 'Stream Post'], ['copy-page', 'page', 'Page']] as [$slug, $type, $label]) {
        $row = bts_row($site, 'posts', 'slug = ? AND post_type = ?', [$slug, $type]);
        bts_check(str_contains((string)($row['content_body'] ?? ''), 'Saved for real.'), 'The ' . $label . ' save reached the database');
    }
});

if (!$keepReport) {
    bts_remove_tree($report);
}
bts_finish('Editor browser copies test');
