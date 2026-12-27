<?php
/**
 * Text typed across the end of a sign-in (Works 66F and 66G).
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
 *   another tab, the same comment is posted, once;
 * - Edit Profile, remembered, saves, with a link added on the page and the
 *   picture chosen (Work 85B);
 * - not remembered, it stays with all of it, says the member is signed out,
 *   and saves once they are signed in again in another tab; with another
 *   account signed in there, it stays and says so, and nothing is saved;
 *   and pictures too large for the server are named before they are sent;
 * - Quick edit, on a post's own page, remembered, saves the edit;
 * - not remembered, it stays open with the text, says the owner is signed
 *   out, and keeps the text in the browser; signed in again in another tab,
 *   the same save saves the edit; the page, reloaded, has no Quick edit, and
 *   once the owner signs in again Quick edit opens with the text back; once
 *   the owner signs out, the browser keeps the text no longer; and a post
 *   changed in another tab meanwhile refuses the text put back, which stays.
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
        'accounts' => ['reader' => 'commenter', 'other' => 'commenter'],
        'php_ini' => ['session.gc_probability=0'],
        'request_hook' => $hook,
    ]);
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $insert = $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, ?, ?, 'published', 'stream', '', ?, '{}', 'Stream', 'stream', ?, NULL, '2026-01-05', NULL, ?, '2026-01-05 09:00:00', '2026-01-05 09:00:00', '2026-01-05 09:00:00')");
        $slugs = ['editor-remembered', 'editor-not-remembered', 'comment-post', 'quick-edit-remembered', 'quick-edit-not-remembered', 'quick-edit-reloaded', 'quick-edit-signed-out', 'quick-edit-changed'];
        foreach ($slugs as $slug) {
            $body = "\nFirst paragraph.\n";
            $insert->execute([$owner, ucwords(str_replace('-', ' ', $slug)), $slug, $body, 'content/published/' . $slug . '.md', hash('sha256', $body)]);
        }
        bts_out(['seeded' => count($slugs)]);
        PHP);

    @mkdir($report, 0700, true);
    $log = $report . '/browser.log';
    $picture = imagecreatetruecolor(40, 40);
    ob_start();
    imagepng($picture);
    putenv('BMS_SIGN_IN_TEXT_PICTURE=' . base64_encode((string)ob_get_clean()));
    $run = bts_command(['node', __DIR__ . '/sign-in-lifetime-text-browser-test.cjs', bts_site($site)['base'], BTS_OWNER_PASSWORD, $report, $limitFile, bts_site($site)['root'] . '/sessions', $ending], $log, 300);
    $result = json_decode((string)@file_get_contents($report . '/results.json'), true) ?: [];
    $seen = is_array($result['scenarios'] ?? null) ? $result['scenarios'] : [];
    $expected = ['editor-remembered', 'editor-not-remembered', 'composer-remembered', 'composer-not-remembered', 'comment-remembered', 'comment-not-remembered', 'profile-remembered', 'profile-not-remembered', 'profile-another-account', 'profile-sizes', 'profile-stopped', 'quick-edit-remembered', 'quick-edit-not-remembered', 'quick-edit-reloaded', 'quick-edit-signed-out', 'quick-edit-changed'];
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
    bts_check(($composer['body'] ?? '') === $text && $copiesWith($composer['copies'] ?? [], $text) === ['bonumark-autosave:/:composer'], 'Not remembered: the composer still holds the text, and the browser keeps it (' . implode(', ', $copiesWith($composer['copies'] ?? [], $text)) . ')');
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

    // Edit Profile.
    $storedProfile = static function (string $username) use ($site): array {
        $user = bts_row($site, 'users', 'username = ?', [$username]);
        $profile = bts_row($site, 'user_profiles', 'user_id = ?', [(int)$user['id']], 'user_id');
        return [(string)($profile['headline'] ?? ''), implode(', ', array_column((array)json_decode((string)($profile['links_json'] ?? '[]'), true), 'label')), $user['avatar_path'] !== ''];
    };
    $profile = $seen['profile-remembered'] ?? [];
    bts_check_same([$profile['first'] ?? '', $profile['after']['headline'] ?? '', $profile['after']['links'] ?? []], ['left', 'Headline, profile-remembered', ['First', 'profile-remembered']], 'Remembered: Save Profile leaves the page, and Edit Profile shows the headline and both links');
    $typed = static fn(array $seen, string $name): array => [$seen['headline'] ?? '', $seen['links'] ?? [], $seen['picture'] ?? 0, $seen['button'] ?? ''] === ['Headline, ' . $name, ['First', $name], 1, 'Save Profile'] ? ['all of it'] : $seen;
    $profile = $seen['profile-not-remembered'] ?? [];
    bts_check_same([$profile['first'] ?? '', $profile['after']['notice'] ?? '', $typed($profile['after'] ?? [], 'profile-not-remembered')], ['message', 'You are signed out, so your Profile was not saved. Everything you typed is still here. Sign in again in another tab, then press Save Profile.', ['all of it']], 'Not remembered: what Save Profile does, what the page says, and what it holds');
    bts_check_same([$profile['second'] ?? '', $profile['then']['headline'] ?? ''], ['left', 'Headline, profile-not-remembered'], 'Not remembered: signed in again in another tab, the same press saves');
    $profile = $seen['profile-another-account'] ?? [];
    bts_check_same([$profile['first'] ?? '', $profile['after']['notice'] ?? '', $typed($profile['after'] ?? [], 'profile-another-account')], ['message', 'This browser is now signed in to another account, so this Profile was not saved. What you typed is still here. Sign in again in another tab as the account that wrote it, then press Save Profile.', ['all of it']], 'Another account signed in: what Save Profile does, what the page says, and what it holds');
    bts_check_same([$storedProfile('reader'), $storedProfile('other')], [['Headline, profile-stopped', 'First, profile-another-account', true], ['', '', false]], 'What is stored at the end, of the commenter and of the other account: the headline, the links, and whether there is a picture');

    $sizes = $seen['profile-sizes'] ?? [];
    bts_check_same([$sizes['message'] ?? '', $sizes['sentWithOne'] ?? null, $sizes['messageAfter'] ?? null], ['This picture is too large. Choose one under 4 MB.', 0, ''], 'A profile picture larger than its field takes: what its field says, how often the form was sent, and what the field says with a smaller one');
    bts_check(str_starts_with((string)($sizes['notice'] ?? ''), 'The pictures you chose are too large together for this server, which takes ') && ($sizes['headline'] ?? '') === 'Headline, profile-sizes' && ($sizes['sentTogether'] ?? null) === 0, 'Pictures too large together: the page says so, keeps what was typed, and sends nothing (' . ($sizes['notice'] ?? '') . ')');

    $stopped = $seen['profile-stopped'] ?? [];
    bts_check_same([$stopped['sending'] ?? null, $stopped['stopped'] ?? null, $stopped['saved'] ?? null], [['Saving...', true], ['Save Profile', 'Headline, profile-stopped'], ['Profile saved.', 'Headline, profile-stopped']], 'A slow save stopped in the browser: Save Profile and whether it is disabled just after, later its label and the headline typed, and what the next press saves');

    // Quick edit, on a post's own page.
    $postId = static function (string $slug) use ($prefix): int {
        $statement = bts_pdo()->prepare('SELECT id FROM `' . $prefix . 'posts` WHERE slug = ?');
        $statement->execute([$slug]);
        return (int)$statement->fetchColumn();
    };
    /** What the owner saw of Quick edit: whether it was open, and what it said. */
    $view = static fn($view): string => is_array($view) ? (($view['open'] ?? false) ? 'open' : 'closed') . ', "' . ($view['status'] ?? '') . '"' : '?';
    $quick = $seen['quick-edit-remembered'] ?? [];
    bts_check($answer($quick) === '403 /admin/stream-quick-edit.php', 'Remembered: Quick edit\'s save, sent with the old form token as the remembered device signs the owner back in, is refused (' . $answer($quick) . ')');
    bts_check(($quick['first'] ?? '') === 'saved' && $both((string)($quick['post'] ?? '')), 'Remembered: Quick edit saves with the new sign-in\'s token and closes, and the post shows the text typed before and after the sign-in ended (' . ($quick['first'] ?? '?') . ', ' . $view($quick) . ')');
    bts_check($both($postBody('quick-edit-remembered')), 'Remembered: the saved post holds the text typed before and after the sign-in ended');
    bts_check($copiesWith($quick['copies'] ?? [], 'Written after the break.') === [] && $copiesWith($quick['copiesAfter'] ?? [], 'Written after the break.') === [], 'Remembered: the browser keeps no copy of the saved edit');

    $quick = $seen['quick-edit-not-remembered'] ?? [];
    $key = 'bonumark-autosave:/:quick-edit:' . $postId('quick-edit-not-remembered');
    bts_check($answer($quick) === '401 /admin/stream-quick-edit.php', 'Not remembered: Quick edit\'s save is refused, as the browser is signed out (' . $answer($quick) . ')');
    bts_check(($quick['first'] ?? '') === 'message' && ($quick['open'] ?? false) === true && $both((string)($quick['body'] ?? '')), 'Not remembered: Quick edit stays open with the text typed before and after the sign-in ended (' . ($quick['first'] ?? '?') . ')');
    bts_check(($quick['status'] ?? '') === 'You are signed out, so your edit was not saved. It is still here, and this browser keeps it. Sign in again in another tab, then save.', 'Not remembered: Quick edit says the owner is signed out and the browser keeps the edit (' . $view($quick) . ')');
    bts_check($copiesWith($quick['copies'] ?? [], 'Written after the break.') === [$key], 'Not remembered: the browser keeps the edit under ' . $key . ' (' . implode(', ', $copiesWith($quick['copies'] ?? [], 'Written after the break.')) . ')');
    bts_check(($quick['second'] ?? '') === 'saved' && $both($postBody('quick-edit-not-remembered')) && $both((string)($quick['secondView']['post'] ?? '')), 'Not remembered: signed in again in another tab, the same save saves the post with all the text, and the post shows it (' . ($quick['second'] ?? '?') . ', ' . $view($quick['secondView'] ?? null) . ')');
    bts_check($copiesWith($quick['copiesAfter'] ?? [], 'Written after the break.') === [], 'Not remembered: once the post is saved, the browser keeps no copy of it');

    $quick = $seen['quick-edit-reloaded'] ?? [];
    bts_check(($quick['first'] ?? '') === 'message' && str_starts_with((string)($quick['status'] ?? ''), 'You are signed out, so your edit was not saved.'), 'Reloaded: Quick edit first says the owner is signed out (' . $view($quick) . ')');
    bts_check(($quick['reloadedQuickEdit'] ?? true) === false, 'Reloaded while signed out, the post has no Quick edit');
    bts_check(($quick['restored']['open'] ?? false) === true && $both((string)($quick['restored']['body'] ?? '')) && ($quick['restored']['status'] ?? '') === 'Restored the edit you were writing when you were signed out. It has not been saved.', 'Reloaded: signed in again, the post opens with Quick edit open, the text back, and a note that says so (' . $view($quick['restored'] ?? null) . ')');
    bts_check(($quick['second'] ?? '') === 'saved' && $both($postBody('quick-edit-reloaded')) && $both((string)($quick['secondView']['post'] ?? '')), 'Reloaded: the restored edit is saved, and the post shows it (' . ($quick['second'] ?? '?') . ')');
    bts_check($copiesWith($quick['copiesAfter'] ?? [], 'Written after the break.') === [], 'Reloaded: once the post is saved, the browser keeps no copy of it');

    $quick = $seen['quick-edit-signed-out'] ?? [];
    bts_check(($quick['first'] ?? '') === 'message' && count($copiesWith($quick['copies'] ?? [], 'Written after the break.')) === 1 && count($copiesWith($quick['copiesSignedIn'] ?? [], 'Written after the break.')) === 1, 'Signed out: the browser keeps the edit while the sign-in has ended, and once the owner signs in again');
    bts_check(($quick['signedOutAt'] ?? '') !== '' && str_ends_with((string)$quick['signedOutAt'], '/admin/login.php') && $copiesWith($quick['copiesSignedOut'] ?? [], 'Written after the break.') === [], 'Signed out: once the owner signs out, the browser keeps the edit no longer (' . ($quick['signedOutAt'] ?? '?') . ')');
    bts_check(($quick['reopened']['open'] ?? true) === false && ($quick['reopened']['status'] ?? 'missing') === '' && !str_contains($postBody('quick-edit-signed-out'), 'Written after the break.'), 'Signed out: signed in again, the post opens with Quick edit closed and the post unchanged (' . $view($quick['reopened'] ?? null) . ')');

    $quick = $seen['quick-edit-changed'] ?? [];
    bts_check(($quick['changedElsewhere'] ?? 0) === 200 && ($quick['restored']['open'] ?? false) === true && $both((string)($quick['restored']['body'] ?? '')), 'Changed: with the post changed in another tab, the page, reloaded, still opens Quick edit with the edit back (' . $view($quick['restored'] ?? null) . ')');
    bts_check(($quick['second'] ?? '') === 'message' && str_starts_with((string)($quick['secondView']['status'] ?? ''), 'This post changed after the page loaded, so your edit was not saved. It is still here, and this browser keeps it.') && trim($postBody('quick-edit-changed')) === 'Changed in another tab.', 'Changed: saving the edit is refused, and the post keeps the change made in the other tab (' . $view($quick['secondView'] ?? null) . ')');
    bts_check(($quick['secondView']['open'] ?? false) === true && $both((string)($quick['secondView']['body'] ?? '')) && count($copiesWith($quick['copiesAfter'] ?? [], 'Written after the break.')) === 1, 'Changed: the refused edit stays in Quick edit, and the browser keeps it');

    // What each step showed, for a report.
    if ($keepReport) {
        foreach ($seen as $name => $steps) {
            fwrite(STDOUT, '  ' . $name . ': ' . json_encode(array_diff_key((array)$steps, ['copies' => 1, 'copiesAfter' => 1, 'copiesSignedIn' => 1, 'copiesSignedOut' => 1]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        }
    } else {
        bts_remove_tree($report);
    }
});

bts_finish('Sign-in lifetime text test');
