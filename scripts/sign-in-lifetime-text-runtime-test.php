<?php
/**
 * Text typed across the end of a sign-in (Work 66F).
 *
 * A sign-in ends after it goes longer than PHP's session.gc_maxlifetime
 * without a request (scripts/sign-in-lifetime-runtime-test.php). Text typed
 * before it ends is never lost. In Chrome, against a disposable install, a
 * sign-in ends while a page sends nothing, as it would while a laptop
 * sleeps, and then:
 *
 * - the full editor's save, for a remembered browser, saves the post: the
 *   remembered device signs the owner back in, and the editor takes the new
 *   sign-in's form token;
 * - for a browser that is not remembered, it stays in the editor with the
 *   changes, says the owner is signed out, and keeps a copy in the browser;
 *   signed in again in another tab, the same save saves the post;
 * - the Stream composer's post, remembered, is posted;
 * - not remembered, it stays with the text, says the owner is signed out,
 *   and keeps the text in the browser; the page, reloaded, has no composer,
 *   and once the owner signs in again the composer has the text back;
 * - a commenter's comment, remembered, is posted;
 * - not remembered, it stays in the form with a notice; signed in again in
 *   another tab, the same comment is posted, once.
 *
 * BMS_SIGN_IN_TEXT_END=cleanup ends each sign-in by deleting the site's
 * session files, as a host's session cleanup does, instead of waiting past
 * the limit. BMS_SIGN_IN_TEXT_TEST_SOURCE optionally selects the application
 * tree to test, BMS_SIGN_IN_TEXT_REPORT a directory to keep the browser log
 * and results in, and BMS_SIGN_IN_TEXT_SHOTS one for screenshots. Requires
 * Chrome and the playwright-core module (NODE_PATH), and BMS_DB_* with
 * BMS_DB_DANGER_RESET=1.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_SIGN_IN_TEXT_TEST_SOURCE') ?: dirname(__DIR__);
$ending = (string)getenv('BMS_SIGN_IN_TEXT_END') === 'cleanup' ? 'cleanup' : 'idle';
$keepReport = (string)getenv('BMS_SIGN_IN_TEXT_REPORT') !== '';
$report = $keepReport ? (string)getenv('BMS_SIGN_IN_TEXT_REPORT') : sys_get_temp_dir() . '/bms-sign-in-text-' . bin2hex(random_bytes(4));

bts_section('Text typed across the end of a sign-in (' . ($ending === 'cleanup' ? 'session files deleted' : 'idle past the limit') . ')', static function () use ($source, $ending, $report, $keepReport): void {
    if (!bts_check(bts_node_module('playwright-core'), 'Node.js can load playwright-core (set NODE_PATH)')) {
        return;
    }

    // The hook sets session.gc_maxlifetime from a file before each request
    // starts its session, as a host's setting would.
    $limitFile = bts_temp_file('sign-in-text-limit', '.txt');
    $hook = bts_temp_file('sign-in-text-hook', '.php');
    file_put_contents($limitFile, '3600');
    file_put_contents($hook, "<?php\n\$seconds = @file_get_contents(" . var_export($limitFile, true) . ");\n"
        . "if (is_string(\$seconds) && trim(\$seconds) !== '') {\n    ini_set('session.gc_maxlifetime', trim(\$seconds));\n}\n");
    $site = bts_site_start([
        'source' => $source,
        'config' => ['comments_enabled' => '1', 'remember_login_enabled' => '1'],
        'accounts' => ['reader' => 'commenter'],
        'php_ini' => ['session.gc_probability=0'],
        'request_hook' => $hook,
    ]);
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $insert = $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, ?, ?, 'published', 'stream', '', ?, '{}', 'Stream', 'stream', ?, NULL, '2026-01-05', NULL, ?, '2026-01-05 09:00:00', '2026-01-05 09:00:00', '2026-01-05 09:00:00')");
        foreach (['editor-remembered', 'editor-not-remembered', 'comment-post'] as $slug) {
            $body = "\nFirst paragraph.\n";
            $insert->execute([$owner, ucwords(str_replace('-', ' ', $slug)), $slug, $body, 'content/published/' . $slug . '.md', hash('sha256', $body)]);
        }
        bts_out(['seeded' => 3]);
        PHP);

    @mkdir($report, 0700, true);
    $log = $report . '/browser.log';
    $run = bts_command(['node', __DIR__ . '/sign-in-lifetime-text-browser-test.cjs', bts_site($site)['base'], BTS_OWNER_PASSWORD, $report, $limitFile, bts_site($site)['root'] . '/sessions', $ending], $log, 300);
    $result = json_decode((string)@file_get_contents($report . '/results.json'), true) ?: [];
    $seen = is_array($result['scenarios'] ?? null) ? $result['scenarios'] : [];
    $expected = ['editor-remembered', 'editor-not-remembered', 'composer-remembered', 'composer-not-remembered', 'comment-remembered', 'comment-not-remembered'];
    if (!bts_check($run['status'] === 0 && array_keys($seen) === $expected, 'Chrome completed every step' . ($run['timed_out'] ? ', and was stopped after 300 seconds' : '') . ' (' . implode(', ', array_keys($seen)) . ')')) {
        fwrite(STDOUT, (string)@file_get_contents($log));
    }

    $prefix = bts_site($site)['prefix'];
    $postBody = static function (string $slug) use ($prefix): string {
        $statement = bts_pdo()->prepare('SELECT content_body FROM `' . $prefix . 'posts` WHERE slug = ?');
        $statement->execute([$slug]);
        return (string)$statement->fetchColumn();
    };
    $postsWith = static function (string $text) use ($prefix): int {
        $statement = bts_pdo()->prepare('SELECT COUNT(*) FROM `' . $prefix . 'posts` WHERE content_body LIKE ?');
        $statement->execute(['%' . $text . '%']);
        return (int)$statement->fetchColumn();
    };
    $commentsWith = static function (string $text) use ($prefix): int {
        $statement = bts_pdo()->prepare('SELECT COUNT(*) FROM `' . $prefix . 'comments` WHERE body = ?');
        $statement->execute([$text]);
        return (int)$statement->fetchColumn();
    };
    /** The browser copies in a list of [key, value] pairs that hold $text. */
    $copiesWith = static function ($copies, string $text): array {
        $found = [];
        foreach (is_array($copies) ? $copies : [] as $copy) {
            if (is_array($copy) && str_contains((string)($copy[1] ?? ''), $text)) {
                $found[] = (string)$copy[0];
            }
        }
        return $found;
    };
    $both = static fn(string $text): bool => str_contains($text, 'Written before the break.') && str_contains($text, 'Written after the break.');
    /** The status and path of the server's answer to the first request after the sign-in ended. */
    $answer = static fn(array $seen): string => is_array($seen['firstAnswer'] ?? null) ? ($seen['firstAnswer']['status'] ?? '?') . ' ' . ($seen['firstAnswer']['path'] ?? '?') : '?';

    // The full editor.
    $editor = $seen['editor-remembered'] ?? [];
    bts_check($answer($editor) === '403 /admin/autosave.php', 'Remembered: the editor\'s save first asks whether the browser is signed in, and the request, sent with the old form token as the remembered device signs the owner back in, is refused (' . $answer($editor) . ')');
    bts_check(($editor['first'] ?? '') === 'left' && str_contains((string)($editor['notice'] ?? ''), 'Updated'), 'Remembered: the editor\'s save saves the post with the new sign-in\'s token (' . ($editor['first'] ?? '?') . ': ' . substr((string)($editor['notice'] ?? ''), 0, 90) . ')');
    bts_check($both($postBody('editor-remembered')), 'Remembered: the saved post holds the text typed before and after the sign-in ended');
    bts_check($copiesWith($editor['copiesAfter'] ?? [], 'Written after the break.') === [], 'Remembered: once the post is saved, the browser keeps no copy of it');

    $editor = $seen['editor-not-remembered'] ?? [];
    bts_check($answer($editor) === '302 /admin/autosave.php', 'Not remembered: the editor\'s save first asks whether the browser is signed in, and the request is sent to sign in (' . $answer($editor) . ')');
    bts_check(($editor['first'] ?? '') === 'message' && str_contains((string)($editor['url'] ?? ''), '/admin/edit.php'), 'Not remembered: the save stays in the editor (' . ($editor['first'] ?? '?') . ', ' . ($editor['url'] ?? '') . ')');
    bts_check(str_starts_with((string)($editor['saveState'] ?? ''), 'You are signed out. Your changes are still here and kept in this browser.'), 'Not remembered: the editor says the owner is signed out and the changes are kept ("' . ($editor['saveState'] ?? '') . '")');
    bts_check($both((string)($editor['markdown'] ?? '')), 'Not remembered: the editor still holds the text typed before and after the sign-in ended');
    bts_check(count($copiesWith($editor['copies'] ?? [], 'Written after the break.')) === 1, 'Not remembered: the browser keeps a copy of the changes (' . implode(', ', $copiesWith($editor['copies'] ?? [], 'Written after the break.')) . ')');
    bts_check(str_contains((string)($editor['secondNotice'] ?? ''), 'Updated') && $both($postBody('editor-not-remembered')), 'Not remembered: signed in again in another tab, the same save saves the post with all the text (' . substr((string)($editor['secondNotice'] ?? ''), 0, 90) . ')');
    bts_check($copiesWith($editor['copiesAfter'] ?? [], 'Written after the break.') === [], 'Not remembered: once the post is saved, the browser keeps no copy of it');

    // The Stream composer.
    $composer = $seen['composer-remembered'] ?? [];
    $text = (string)($composer['text'] ?? 'missing');
    bts_check($answer($composer) === '403 /admin/quick-post.php' && ($composer['first'] ?? '') === 'left', 'Remembered: the composer\'s post, refused for its old form token, is sent again with the new sign-in\'s and leaves the page (' . $answer($composer) . ', ' . ($composer['first'] ?? '?') . ')');
    bts_check($postsWith($text) === 1, 'Remembered: the composer\'s text is posted, once (' . $postsWith($text) . ')');

    $composer = $seen['composer-not-remembered'] ?? [];
    $text = (string)($composer['text'] ?? 'missing');
    bts_check($answer($composer) === '302 /admin/quick-post.php' && ($composer['first'] ?? '') === 'message', 'Not remembered: the composer\'s post is sent to sign in, and the composer stays (' . $answer($composer) . ', ' . ($composer['first'] ?? '?') . ')');
    bts_check(str_starts_with((string)($composer['notice'] ?? ''), 'You are signed out, so this was not posted.'), 'Not remembered: the composer says the owner is signed out ("' . ($composer['notice'] ?? '') . '")');
    bts_check(($composer['body'] ?? '') === $text && $copiesWith($composer['copies'] ?? [], $text) === ['bonumark-autosave:composer'], 'Not remembered: the composer still holds the text, and the browser keeps it (' . implode(', ', $copiesWith($composer['copies'] ?? [], $text)) . ')');
    bts_check(($composer['reloadedComposer'] ?? true) === false, 'Not remembered: reloaded while signed out, the page has no composer');
    bts_check(($composer['restoredBody'] ?? '') === $text && str_starts_with((string)($composer['restoredNote'] ?? ''), 'Restored the text you were writing'), 'Not remembered: signed in again, the composer has the text back and says so ("' . ($composer['restoredNote'] ?? '') . '")');
    bts_check($postsWith($text) === 1 && $copiesWith($composer['copiesAfter'] ?? [], $text) === [], 'Not remembered: the restored text is posted, once, and the browser keeps it no longer (' . $postsWith($text) . ')');

    // A commenter's comment.
    $comment = $seen['comment-remembered'] ?? [];
    $text = (string)($comment['text'] ?? 'missing');
    bts_check($answer($comment) === '403 /comments.php' && ($comment['listed'] ?? false) === true, 'Remembered: the comment, refused for its old form token, is sent again with the new sign-in\'s and shows (' . $answer($comment) . ')');
    bts_check($commentsWith($text) === 1, 'Remembered: the comment is posted, once (' . $commentsWith($text) . ')');

    $comment = $seen['comment-not-remembered'] ?? [];
    $text = (string)($comment['text'] ?? 'missing');
    bts_check($answer($comment) === '403 /comments.php' && ($comment['listed'] ?? true) === false, 'Not remembered: the comment is refused (' . $answer($comment) . ')');
    bts_check(str_starts_with((string)($comment['notice'] ?? ''), 'You are signed out, so your comment was not posted.') && ($comment['body'] ?? '') === $text, 'Not remembered: the form keeps the comment and says the commenter is signed out ("' . ($comment['notice'] ?? '') . '")');
    bts_check(($comment['listedAfter'] ?? false) === true && $commentsWith($text) === 1, 'Not remembered: signed in again in another tab, the same comment is posted, once (' . $commentsWith($text) . ')');

    // What each step showed, for a report.
    if ($keepReport) {
        foreach ($seen as $name => $steps) {
            fwrite(STDOUT, '  ' . $name . ': ' . json_encode(array_diff_key((array)$steps, ['copies' => 1, 'copiesAfter' => 1]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        }
    } else {
        bts_remove_tree($report);
    }
});

bts_finish('Sign-in lifetime text test');
