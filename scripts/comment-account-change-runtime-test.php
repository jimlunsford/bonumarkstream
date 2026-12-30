<?php
/**
 * A refused comment and another account (Work 66H).
 *
 * A comment refused for its form token, because the browser signed in
 * again since its form opened, is sent again on its own with the new
 * sign-in's token (Work 66F). In Chrome, against a disposable install, two
 * commenters use one browser. Alice types a comment, and in another tab
 * she signs out, and then:
 *
 * - Bob signs in. Alice's tab posts the comment: it is refused for its
 *   form token, and not sent again. The form holds the text and says the
 *   browser is now signed in to another account. Posted again, it is
 *   posted, once, as Bob, who is signed in.
 * - Alice signs in again. The comment is sent again on its own and posted,
 *   once, as Alice.
 *
 * The comment form carries the account it posts as.
 *
 * A comment that is stored without an answer that says so (Work 93): the
 * answer never arrives, or a server in between answers with its own error.
 * The form says that it can't tell, and keeps the text. Posted again, also
 * more than once, the comment is there once. And when the comments can't be
 * shown after it, the page says that the comment was posted.
 *
 * BMS_COMMENT_ACCOUNT_TEST_SOURCE optionally selects the application tree
 * to test, BMS_COMMENT_ACCOUNT_REPORT a directory to keep the browser log
 * and results in, and BMS_COMMENT_ACCOUNT_SHOTS one for screenshots.
 * Requires Chrome and the playwright-core module (NODE_PATH), and BMS_DB_*
 * with BMS_DB_DANGER_RESET=1.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_COMMENT_ACCOUNT_TEST_SOURCE') ?: dirname(__DIR__);
$keepReport = (string)getenv('BMS_COMMENT_ACCOUNT_REPORT') !== '';
$report = $keepReport ? (string)getenv('BMS_COMMENT_ACCOUNT_REPORT') : sys_get_temp_dir() . '/bms-comment-account-' . bin2hex(random_bytes(4));

bts_section('A refused comment, after the browser signs in to another account', static function () use ($source, $report, $keepReport): void {
    if (!bts_check(bts_node_module('playwright-core'), 'Node.js can load playwright-core (set NODE_PATH)')) {
        return;
    }
    $site = bts_site_start([
        'source' => $source,
        'config' => ['comments_enabled' => '1'],
        'accounts' => ['alice' => 'commenter', 'bob' => 'commenter'],
    ]);
    $ids = bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $body = "\nFirst paragraph.\n";
        $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, 'Comment Post', 'comment-post', 'published', 'stream', '', ?, '{}', 'Stream', 'stream', 'content/published/comment-post.md', NULL, '2026-01-05', NULL, ?, '2026-01-05 09:00:00', '2026-01-05 09:00:00', '2026-01-05 09:00:00')")
            ->execute([$owner, $body, hash('sha256', $body)]);
        $ids = [];
        foreach (['alice', 'bob'] as $username) {
            $ids[$username] = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = '" . $username . "'")->fetchColumn();
        }
        bts_out($ids);
        PHP);
    $alice = (string)($ids['alice'] ?? '');
    $bob = (string)($ids['bob'] ?? '');

    // The comments can't be shown once this one is among them.
    $view = bts_site($site)['root'] . '/_bonumark_stream/app/views/default/templates/comments.php';
    file_put_contents($view, '<?php if (str_contains((string)json_encode(array_column($bms_theme_data["comments"] ?? [], "body")), "unreadable-list")) { throw new PDOException("The comments can\'t be read."); } ?>' . (string)file_get_contents($view));

    @mkdir($report, 0700, true);
    $log = $report . '/browser.log';
    $run = bts_command(['node', __DIR__ . '/comment-account-change-browser-test.cjs', bts_site($site)['base'], BTS_OWNER_PASSWORD, $report], $log, 120);
    $result = json_decode((string)@file_get_contents($report . '/results.json'), true) ?: [];
    $seen = is_array($result['scenarios'] ?? null) ? $result['scenarios'] : [];
    if (!bts_check($run['status'] === 0 && array_keys($seen) === ['other-account', 'same-account', 'lost-answer', 'gateway-error', 'unreadable-list'], 'Chrome completed every step' . ($run['timed_out'] ? ', and was stopped after 120 seconds' : '') . ' (' . implode(', ', array_keys($seen)) . ')')) {
        fwrite(STDOUT, (string)@file_get_contents($log));
    }

    $prefix = bts_site($site)['prefix'];
    /** Who posted each comment that holds $text: their usernames, in order. */
    $postedBy = static function (string $text) use ($prefix): array {
        $statement = bts_pdo()->prepare('SELECT u.username FROM `' . $prefix . 'comments` c INNER JOIN `' . $prefix . 'users` u ON u.id = c.user_id WHERE c.body = ? ORDER BY c.id');
        $statement->execute([$text]);
        return array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
    };
    $posts = static fn(array $seen): string => implode(', ', array_map('strval', (array)($seen['postsAfterClick'] ?? [])));

    $other = $seen['other-account'] ?? [];
    $text = (string)($other['text'] ?? 'missing');
    bts_check(($other['formAccount'] ?? '') === $alice, 'The comment form carries the account it posts as (' . ($other['formAccount'] ?? '') . ')');
    bts_check(($other['postsAfterClick'] ?? []) === [403], 'Signed in to another account: the comment is refused for its form token and not sent again (' . $posts($other) . ')');
    bts_check(($other['listed'] ?? true) === false && ($other['body'] ?? '') === $text, 'Signed in to another account: the form still holds the comment');
    bts_check(str_starts_with((string)($other['notice'] ?? ''), 'This browser is now signed in to another account, so your comment was not posted.'), 'Signed in to another account: the form says so ("' . ($other['notice'] ?? '') . '")');
    bts_check(($other['formAccountAfter'] ?? '') === $bob, 'Signed in to another account: the form now carries that account');
    bts_check(($other['postedAgain'] ?? 0) === 200 && ($other['listedAfter'] ?? false) === true && $postedBy($text) === ['bob'], 'Signed in to another account: posted again, the comment is posted once, as the account signed in (' . implode(', ', $postedBy($text)) . ')');

    $same = $seen['same-account'] ?? [];
    $text = (string)($same['text'] ?? 'missing');
    bts_check(($same['postsAfterClick'] ?? []) === [403, 200] && ($same['listed'] ?? false) === true, 'Signed in again to the same account: the comment, refused for its form token, is sent again on its own and shows (' . $posts($same) . ')');
    bts_check($postedBy($text) === ['alice'], 'Signed in again to the same account: the comment is posted once, as that account (' . implode(', ', $postedBy($text)) . ')');

    foreach (['lost-answer' => 'The answer never arrives', 'gateway-error' => 'Another server answers with an error'] as $scenario => $label) {
        $lost = $seen[$scenario] ?? [];
        $text = (string)($lost['text'] ?? 'missing');
        $unsure = ['The site gave no clear answer: your comment may be posted already. It is still here. Post it again to be sure: it won\'t be there twice.'];
        bts_check_same([$lost['notices'] ?? [], $lost['body'] ?? ''], [[$unsure, $unsure], $text], $label . ', twice: what the form says each time, and the text in it');
        bts_check_same([$lost['notice'] ?? [], $lost['shown'] ?? 0, $lost['bodyAfter'] ?? '-', $postedBy($text)], [['Comment posted.'], 1, '', ['alice']], $label . ': posted once more, what the page says, how often the comment shows, the empty form, and who posted it, once');
    }
    $unread = $seen['unreadable-list'] ?? [];
    bts_check_same([$unread['mount'] ?? '', $postedBy((string)($unread['text'] ?? 'missing'))], ['Comment posted. The comments can\'t be shown right now. Open this page again in a few minutes.', ['alice']], 'The comments can\'t be shown after it: what the page says, and who posted the comment, once');

    if (!$keepReport) {
        bts_remove_tree($report);
    }
});

bts_finish('Refused comment and another account');
