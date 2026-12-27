<?php
/**
 * Comments land on Stream Posts only (Work 66A): HTTP regression test.
 *
 * A Stream Post and a published Page can have the same slug. Against a
 * disposable site with a published Page and a published Stream Post that
 * share one, made in that order, it checks that:
 * - a comment made on the Stream Post is stored on the Stream Post, and not
 *   on the Page;
 * - the Stream Post's comments show it;
 * - the Stream Post shows its own author, not the Page's;
 * - a comment has up to 5,000 characters, whatever their script, with a line
 *   break as one (Work 85B);
 * - a comment links its writer's name only while a visitor can open the
 *   Profile: not one that is private or of a deactivated account (Work 85B).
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

$site = bts_site_start([
    'config' => ['site_name' => 'Comments Fixture', 'site_tagline' => 'Comments on Stream Posts', 'comments_enabled' => '1', 'comments_default_status' => 'approved'],
    'accounts' => ['reader' => 'commenter', 'writer' => 'commenter'],
]);
bts_expect(bts_site_answers($site), 'Isolated loopback server starts');

// The Page first, so it has the lower id, and another account as its author.
$ids = (array)bts_run($site, <<<'PHP'
    require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
    $users = [];
    foreach ($pdo->query('SELECT id, username FROM `' . $prefix . 'users`')->fetchAll() as $user) {
        $users[(string)$user['username']] = (int)$user['id'];
    }
    bms_upsert_database_content(['slug' => 'shared-name', 'title' => 'The Page named shared-name', 'description' => '', 'body' => 'The Page\'s text.', 'date' => '2026-02-01'], 'pages/published', 'shared-name.md', $users['owner']);
    bms_upsert_database_content(['slug' => 'shared-name', 'title' => 'The Stream Post named shared-name', 'description' => '', 'body' => 'The Stream Post\'s text.', 'date' => '2026-02-02', 'stream_created_at' => '2026-02-02 10:00:00'], 'published', 'shared-name.md', $users['owner']);
    $id = static fn(string $type): int => (int)$pdo->query('SELECT id FROM `' . $prefix . "posts` WHERE slug = 'shared-name' AND post_type = '" . $type . "'")->fetchColumn();
    $pageId = $id('page');
    $pdo->prepare('UPDATE `' . $prefix . 'posts` SET author_id = ? WHERE id = ?')->execute([$users['writer'], $pageId]);
    $pdo->prepare('UPDATE `' . $prefix . "users` SET profile_visibility = 'public', display_name = 'Writer of the Page' WHERE id = ?")->execute([$users['writer']]);
    $pdo->prepare('UPDATE `' . $prefix . "users` SET display_name = 'Owner of the Stream' WHERE id = ?")->execute([$users['owner']]);
    bts_out(['page' => $pageId, 'stream' => $id('stream'), 'owner' => $users['owner'], 'writer' => $users['writer']]);
    PHP);
bts_expect($ids['page'] > 0 && $ids['stream'] > $ids['page'], 'A published Page and then a published Stream Post share the slug shared-name');

bts_section('A comment on the Stream Post is stored on the Stream Post', static function () use ($site, $ids): void {
    $reader = bts_login($site, 'reader');
    $panel = bts_request($site, '/comments.php?slug=shared-name', $reader);
    $comment = bts_request($site, '/comments.php', $reader, ['csrf_token' => bts_token($panel['body']), 'slug' => 'shared-name', 'body' => 'A comment on the Stream Post.']);
    $row = bts_row($site, 'comments', "body = 'A comment on the Stream Post.'");
    bts_check($comment['status'] === 200 && str_contains($comment['body'], 'Comment posted.'), 'The commenter\'s comment is posted (HTTP ' . $comment['status'] . ')');
    bts_check((int)($row['post_id'] ?? 0) === $ids['stream'], 'The comment is stored on the Stream Post, not the Page (post ' . ($row['post_id'] ?? 'none') . '; Stream Post ' . $ids['stream'] . ', Page ' . $ids['page'] . ')');
    bts_check(bts_row($site, 'comments', 'post_id = ' . (int)$ids['page']) === [], 'The Page has no comment');

    $visitor = [];
    $shown = bts_request($site, '/comments.php?slug=shared-name', $visitor);
    bts_check($shown['status'] === 200 && str_contains($shown['body'], 'A comment on the Stream Post.'), 'The Stream Post\'s comments show the comment');
    $post = bts_request($site, '/stream/shared-name/', $visitor);
    bts_check($post['status'] === 200 && (str_contains($post['body'], 'The Stream Post&#039;s text.') || str_contains($post['body'], 'The Stream Post\'s text.')), 'The Stream Post\'s address shows the Stream Post (HTTP ' . $post['status'] . ')');
});

bts_section('A comment of 5,000 characters', static function () use ($site): void {
    $reader = bts_login($site, 'reader');
    $post = static function (string $body) use ($site, &$reader): array {
        bts_run($site, '$pdo->exec("DELETE FROM `{$prefix}throttle_hits`");');
        $panel = bts_request($site, '/comments.php?slug=shared-name', $reader);
        $answer = bts_request($site, '/comments.php', $reader, ['csrf_token' => bts_token($panel['body']), 'slug' => 'shared-name', 'body' => $body]);
        return [$answer['status'], preg_match('/class="comment-notice">([^<]*)/', $answer['body'], $match) === 1 ? $match[1] : ''];
    };
    bts_check_same($post(str_repeat('щ', 5000)), [200, 'Comment posted.'], '5,000 Cyrillic letters: the answer');
    bts_check_same($post(str_repeat('海', 4000) . str_repeat("\r\na", 500)), [200, 'Comment posted.'], '5,000 characters, 500 line breaks among them: the answer');
    bts_check_same($post(str_repeat('щ', 5001)), [400, 'Comment is too long. Keep it under 5000 characters.'], '5,001 letters: the answer');
    bts_check(mb_strlen((string)(bts_row($site, 'comments', 'body LIKE ?', ['щ%'])['body'] ?? '')) === 5000, 'The whole comment is stored');
});

bts_section('A name on a comment links to a Profile a visitor can open', static function () use ($site): void {
    $reader = bts_login($site, 'reader');
    $shown = static function (array $jar) use ($site): array {
        $panel = bts_request($site, '/comments.php?slug=shared-name', $jar)['body'];
        $item = preg_match('/<li class="comment-item">(?:(?!<\/li>).)*A comment on the Stream Post\..*?<\/li>/s', $panel, $match) === 1 ? $match[0] : '';
        $links = bts_links($item);
        return [(bool)preg_match('/<bdi[^>]*>Reader<\/bdi>/i', $item), $links === [] ? '' : $links[0]['href']];
    };
    $set = static fn(string $visibility, string $status): mixed => bts_run($site, '$pdo->prepare("UPDATE `{$prefix}users` SET display_name = \'Reader\', profile_visibility = ?, status = ? WHERE username = \'reader\'")->execute($arguments);', [$visibility, $status]);
    foreach ([['public', 'active', '/profile/reader'], ['private', 'active', ''], ['public', 'inactive', '']] as [$visibility, $status, $link]) {
        $set($visibility, $status);
        bts_check_same($shown([]), [true, $link], 'A ' . $visibility . ' Profile of an account that is ' . $status . ': whether the comment shows the name, and its link');
        $visitor = [];
        bts_check_same(bts_request($site, '/profile/reader', $visitor)['status'], $link !== '' ? 200 : 404, 'What that Profile answers a visitor');
    }
    $set('public', 'active');
});

bts_section('The Stream Post shows its own author', static function () use ($site, $ids): void {
    $author = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        bts_out(bms_author_for_stream_page(['slug' => 'shared-name']));
        PHP);
    bts_check((int)($author['id'] ?? 0) === $ids['owner'], 'The Stream Post\'s author is its own author, not the Page\'s (' . ($author['display_name'] ?? '') . ')');
    $visitor = [];
    $post = bts_request($site, '/stream/shared-name/', $visitor);
    bts_check(str_contains($post['body'], 'Owner of the Stream') && !str_contains($post['body'], 'Writer of the Page'), 'The Stream Post\'s page names its own author, and not the Page\'s');
});

bts_site_stop($site);
bts_finish('Comments on Stream Posts test');
