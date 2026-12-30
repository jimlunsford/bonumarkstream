<?php
/**
 * Revisions follow their post (Work 66A): HTTP regression test.
 *
 * A revision belongs to the post it was kept from, by the post's id. Against
 * a disposable site it checks that:
 * - after a Stream Post's slug changes in Quick Edit, and a Page's in the
 *   Page editor, the editor still counts the revision kept before, the
 *   Revisions screen still lists it, Compare compares it with the post, and
 *   Restore Over Current writes it over the same post, which keeps its new
 *   slug and address: no second post is made under the old slug;
 * - a revision kept without its post's id, as earlier versions kept some,
 *   is listed and counted with the post that has its slug, and one under
 *   another slug is not;
 * - Restore Over Current keeps the post's status: a revision of a published
 *   post restored after the post moved to drafts, or was scheduled, is
 *   written over the draft or the scheduled post, which keeps its time, and
 *   nothing is published; a revision kept without its post's id is written
 *   over the post with its slug, whatever its status is now;
 * - Restore Over Current never makes a post: a revision whose Stream Post or
 *   Page is in Trash is refused, and so is one whose post is gone, and
 *   nothing changes;
 * - the Revisions screen lists every revision, in pages, with their number,
 *   however long their texts are (Work 93);
 * - the revisions of a post or a Page that was deleted for good can be
 *   deleted, those of one that is there or in Trash can't, and neither are
 *   another post's;
 * - a draft made from a revision has the time its post had, on the site's
 *   clock, also once the post was scheduled again or deleted for good.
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

/** Write a Stream Post or a Page as Admin stores it; returns its id. */
function rf_seed(string $site, string $slug, string $section, string $body): int
{
    return (int)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $page = ['slug' => $arguments['slug'], 'title' => 'Title of ' . $arguments['slug'], 'description' => 'About ' . $arguments['slug'] . '.', 'body' => $arguments['body'], 'date' => '2026-04-05', 'stream_created_at' => '2026-04-05 08:00:00'];
        bms_upsert_database_content($page, $arguments['section'], $arguments['slug'] . '.md', $owner);
        $statement = $pdo->prepare('SELECT id FROM `' . $prefix . 'posts` WHERE slug = ? AND post_type = ? ORDER BY id DESC LIMIT 1');
        $statement->execute([$arguments['slug'], str_starts_with($arguments['section'], 'pages/') ? 'page' : 'stream']);
        bts_out((int)$statement->fetchColumn());
        PHP, ['slug' => $slug, 'section' => $section, 'body' => $body]);
}

/** The posts of $type: id => [slug, status, body]. */
function rf_posts(string $site, string $type): array
{
    return (array)bts_run($site, <<<'PHP'
        $statement = $pdo->prepare('SELECT id, slug, status, content_body AS body FROM `' . $prefix . 'posts` WHERE post_type = ? ORDER BY id');
        $statement->execute([$arguments['type']]);
        $posts = [];
        foreach ($statement->fetchAll() as $row) {
            $posts[(string)$row['id']] = [(string)$row['slug'], (string)$row['status'], trim((string)$row['body'])];
        }
        bts_out($posts);
        PHP, ['type' => $type]);
}

/** The ids of the revisions $post_id names, newest last. */
function rf_revisions(string $site, int $postId): array
{
    return (array)bts_run($site, <<<'PHP'
        $statement = $pdo->prepare('SELECT id FROM `' . $prefix . 'revisions` WHERE post_id = ? ORDER BY id');
        $statement->execute([(int)$arguments['id']]);
        bts_out(array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN)));
        PHP, ['id' => $postId]);
}

/** The count of the editor's Revisions card. */
function rf_card_count(string $html): int
{
    return preg_match('#<span>Saved versions</span><strong>(\d+)</strong>#', $html, $match) === 1 ? (int)$match[1] : -1;
}

/** The ids of the revisions the Revisions screen lists. */
function rf_listed(string $html): array
{
    preg_match_all('#compare-revision\.php\?id=(\d+)#', $html, $matches);
    return array_values(array_unique(array_map('intval', $matches[1])));
}

/** The notices a screen shows. */
function rf_notice(string $html): string
{
    preg_match_all('#<div class="flash notice[^"]*"[^>]*>.*?</div></div>#s', $html, $matches);
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(implode(' ', $matches[0])), ENT_QUOTES, 'UTF-8')) ?? '');
}

/** Restore $revisionId over the current post; returns the notice the owner sees. */
function rf_restore_over_current(string $site, array &$owner, int $revisionId): string
{
    $token = bts_token(bts_request($site, '/admin/content.php', $owner)['body']);
    $response = bts_request($site, '/admin/restore-revision.php', $owner, ['csrf_token' => $token, 'revision_id' => (string)$revisionId, 'restore_mode' => 'current']);
    $location = (string)preg_replace('#^https?://[^/]+#', '', (string)$response['location']);
    return $location !== '' ? rf_notice(bts_request($site, $location, $owner)['body']) : '(HTTP ' . $response['status'] . ')';
}

$site = bts_site_start(['source' => (string)getenv('BMS_REVISIONS_FOLLOW_TEST_SOURCE') ?: dirname(__DIR__), 'config' => ['site_name' => 'Revisions Fixture', 'site_tagline' => 'Revisions follow their post', 'timezone' => 'America/Indiana/Indianapolis'], 'php_ini' => ['memory_limit=128M']]);
bts_expect(bts_site_answers($site), 'Isolated loopback server starts');
$owner = bts_login($site);

bts_section('A Stream Post\'s revisions follow it when its slug changes', static function () use ($site, &$owner): void {
    $id = rf_seed($site, 'first-name', 'published', 'Version one.');
    // Quick Edit keeps the published post as a revision, then renames it.
    $screen = bts_request($site, '/admin/quick-edit.php?id=' . $id, $owner);
    $form = bts_form_fields($screen['body'], 'name="stream_title"');
    $form['stream_slug'] = 'second-name';
    bts_request($site, '/admin/quick-edit.php?id=' . $id, $owner, $form);
    $posts = rf_posts($site, 'stream');
    $revisions = rf_revisions($site, $id);
    bts_expect(($posts[(string)$id][0] ?? '') === 'second-name' && count($revisions) === 1, 'Quick Edit renamed the post to second-name and kept one revision of it');
    // The post's text changes after the revision was kept.
    bts_run($site, <<<'PHP'
        $pdo->prepare('UPDATE `' . $prefix . "posts` SET content_body = 'Version two.' WHERE id = ?")->execute([(int)$arguments['id']]);
        PHP, ['id' => $id]);

    $editor = bts_request($site, '/admin/edit.php?id=' . $id, $owner);
    bts_check(rf_card_count($editor['body']) === 1, 'The editor counts the revision kept before the rename (' . rf_card_count($editor['body']) . ')');
    $list = bts_request($site, '/admin/revisions.php?post_id=' . $id, $owner);
    bts_check(rf_listed($list['body']) === $revisions, 'The Revisions screen lists it (' . implode(', ', rf_listed($list['body'])) . ')');
    $compare = bts_request($site, '/admin/compare-revision.php?id=' . $revisions[0], $owner);
    bts_check(str_contains($compare['body'], 'compared to database published record') && str_contains($compare['body'], 'revisions.php?post_id=' . $id),
        'Compare compares it with the renamed post, and links to the post\'s revisions');

    $notice = rf_restore_over_current($site, $owner, $revisions[0]);
    $after = rf_posts($site, 'stream');
    bts_check(count($after) === count($posts), 'Restore Over Current makes no second post (' . count($after) . ' Stream Posts, ' . count($posts) . ' before; ' . $notice . ')');
    bts_check(($after[(string)$id] ?? null) === ['second-name', 'published', 'Version one.'], 'The revision is written over the same post, which keeps its new slug and stays published (' . json_encode($after[(string)$id] ?? null) . ')');
    $visitor = [];
    $public = bts_request($site, '/stream/second-name/', $visitor);
    bts_check($public['status'] === 200 && str_contains($public['body'], 'Version one.'), 'The post\'s address shows the restored text (HTTP ' . $public['status'] . ')');
    bts_check(count(rf_revisions($site, $id)) === 2, 'The text Restore Over Current replaced is kept as a revision of the same post');
});

bts_section('A Page\'s revisions follow it when its slug changes', static function () use ($site, &$owner): void {
    $id = rf_seed($site, 'about-us', 'pages/published', 'The Page as it was.');
    // The Page editor's save: keeps the Page as it stood as a revision, then saves it renamed.
    bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/pages.php';
        $original = bms_find_database_content_by_id((int)$arguments['id'], ['pages/published']);
        $updated = bms_parse_markdown_string(bms_build_markdown_document(['title' => 'About', 'slug' => 'about', 'status' => 'published', 'content_type' => 'page', 'date' => '2026-04-05', 'description' => 'About us.'], 'The Page as it is now.'));
        bms_update_existing_page($original, $updated, 'pages/published', 'about.md', true);
        PHP, ['id' => $id]);
    $posts = rf_posts($site, 'page');
    $revisions = rf_revisions($site, $id);
    bts_expect(($posts[(string)$id][0] ?? '') === 'about' && count($revisions) === 1, 'The Page editor renamed the Page to about and kept one revision of it');

    $editor = bts_request($site, '/admin/page-edit.php?id=' . $id, $owner);
    bts_check(rf_card_count($editor['body']) === 1, 'The Page editor counts the revision kept before the rename (' . rf_card_count($editor['body']) . ')');
    $list = bts_request($site, '/admin/revisions.php?post_id=' . $id, $owner);
    bts_check(rf_listed($list['body']) === $revisions, 'The Revisions screen lists it (' . implode(', ', rf_listed($list['body'])) . ')');

    $notice = rf_restore_over_current($site, $owner, $revisions[0]);
    $after = rf_posts($site, 'page');
    bts_check(count($after) === count($posts), 'Restore Over Current makes no second Page (' . count($after) . ' Pages, ' . count($posts) . ' before; ' . $notice . ')');
    bts_check(($after[(string)$id] ?? null) === ['about', 'published', 'The Page as it was.'], 'The revision is written over the same Page, which keeps its new slug and stays published (' . json_encode($after[(string)$id] ?? null) . ')');
    $visitor = [];
    bts_check(bts_request($site, '/pages/about-us/', $visitor)['status'] === 404, 'No Page is published under the old slug');
});

bts_section('A revision kept without its post\'s id is found by the post\'s slug', static function () use ($site, &$owner): void {
    $id = rf_seed($site, 'older-post', 'published', 'Text now.');
    $legacy = (array)bts_run($site, <<<'PHP'
        $ids = [];
        foreach (['older-post' => 'Text kept before.', 'another-post' => 'Another post\'s text.'] as $slug => $body) {
            $pdo->prepare('INSERT INTO `' . $prefix . "revisions` (post_id, post_type, slug, title, status, original_filename, markdown_path, content_body, content_front_matter, content_source, content_hash, author_id, created_at) VALUES (NULL, 'stream', ?, ?, 'published', ?, ?, ?, '{}', 'database', ?, NULL, NOW())")
                ->execute([$slug, 'Kept ' . $slug, $slug . '.md', 'content/revisions/' . $slug . '/20260101-000000-published.md', $body, hash('sha256', $body)]);
            $ids[$slug] = (int)$pdo->lastInsertId();
        }
        bts_out($ids);
        PHP);
    $editor = bts_request($site, '/admin/edit.php?id=' . $id, $owner);
    bts_check(rf_card_count($editor['body']) === 1, 'The editor counts the revision kept under the post\'s slug (' . rf_card_count($editor['body']) . ')');
    $listed = rf_listed(bts_request($site, '/admin/revisions.php?post_id=' . $id, $owner)['body']);
    bts_check($listed === [(int)$legacy['older-post']], 'The Revisions screen lists it, and not the one under another slug (' . implode(', ', $listed) . ')');
});

bts_section('Restore Over Current keeps the post\'s status', static function () use ($site, &$owner): void {
    $id = rf_seed($site, 'moved-post', 'published', 'Published text.');
    // Move to Drafts keeps the published post as a revision.
    $token = bts_token(bts_request($site, '/admin/content.php', $owner)['body']);
    bts_request($site, '/admin/unpublish.php', $owner, ['csrf_token' => $token, 'post_id' => (string)$id]);
    bts_run($site, <<<'PHP'
        $pdo->prepare('UPDATE `' . $prefix . "posts` SET content_body = 'Draft text.' WHERE id = ?")->execute([(int)$arguments['id']]);
        PHP, ['id' => $id]);
    $revisions = rf_revisions($site, $id);
    $posts = rf_posts($site, 'stream');
    bts_expect(($posts[(string)$id][1] ?? '') === 'draft' && count($revisions) === 1, 'Move to Drafts moved the post to drafts and kept its published text as a revision');
    $notice = rf_restore_over_current($site, $owner, $revisions[0]);
    $after = rf_posts($site, 'stream');
    bts_check(count($after) === count($posts) && ($after[(string)$id] ?? null) === ['moved-post', 'draft', 'Published text.'],
        'The published revision is written over the draft, which stays a draft, and nothing is published (' . json_encode($after[(string)$id] ?? null) . '; ' . $notice . ')');

    // Quick Edit keeps a published post as a revision when it schedules it.
    $id = rf_seed($site, 'later-post', 'published', 'Published text.');
    $screen = bts_request($site, '/admin/quick-edit.php?id=' . $id, $owner);
    $form = bts_form_fields($screen['body'], 'name="stream_title"');
    $form['stream_status'] = 'scheduled';
    $form['stream_scheduled_at'] = date('Y-m-d\\TH:i', time() + 30 * 86400);
    bts_request($site, '/admin/quick-edit.php?id=' . $id, $owner, $form);
    $scheduledAt = static fn(): string => (string)bts_run($site, <<<'PHP'
        $statement = $pdo->prepare('SELECT scheduled_at FROM `' . $prefix . 'posts` WHERE id = ?');
        $statement->execute([(int)$arguments['id']]);
        bts_out((string)$statement->fetchColumn());
        PHP, ['id' => $id]);
    $when = $scheduledAt();
    bts_run($site, <<<'PHP'
        $pdo->prepare('UPDATE `' . $prefix . "posts` SET content_body = 'Scheduled text.' WHERE id = ?")->execute([(int)$arguments['id']]);
        PHP, ['id' => $id]);
    $revisions = rf_revisions($site, $id);
    $posts = rf_posts($site, 'stream');
    bts_expect(($posts[(string)$id][1] ?? '') === 'scheduled' && $when !== '' && count($revisions) === 1, 'Quick Edit scheduled the post and kept its published text as a revision');
    $notice = rf_restore_over_current($site, $owner, $revisions[0]);
    $after = rf_posts($site, 'stream');
    bts_check(count($after) === count($posts) && ($after[(string)$id] ?? null) === ['later-post', 'scheduled', 'Published text.'] && $scheduledAt() === $when,
        'The published revision is written over the scheduled post, which stays scheduled for the same time (' . json_encode($after[(string)$id] ?? null) . ', ' . $scheduledAt() . '; ' . $notice . ')');
    $visitor = [];
    bts_check(bts_request($site, '/stream/later-post/', $visitor)['status'] === 404, 'Nothing is published under its slug');

    // A revision kept without its post's id, of the post when it was published.
    $id = rf_seed($site, 'older-draft', 'drafts', 'Draft text now.');
    $legacy = (int)bts_run($site, <<<'PHP'
        $body = 'Published text before.';
        $pdo->prepare('INSERT INTO `' . $prefix . "revisions` (post_id, post_type, slug, title, status, original_filename, markdown_path, content_body, content_front_matter, content_source, content_hash, author_id, created_at) VALUES (NULL, 'stream', 'older-draft', 'Kept older-draft', 'published', 'older-draft.md', 'content/revisions/older-draft/20260101-000000-published.md', ?, '{}', 'database', ?, NULL, NOW())")
            ->execute([$body, hash('sha256', $body)]);
        bts_out((int)$pdo->lastInsertId());
        PHP);
    $posts = rf_posts($site, 'stream');
    $notice = rf_restore_over_current($site, $owner, $legacy);
    $after = rf_posts($site, 'stream');
    bts_check(count($after) === count($posts) && ($after[(string)$id] ?? null) === ['older-draft', 'draft', 'Published text before.'],
        'A revision kept without its post\'s id is written over the post with its slug, now a draft, and nothing is published (' . json_encode($after[(string)$id] ?? null) . '; ' . $notice . ')');
});

bts_section('Restore Over Current never makes a post', static function () use ($site, &$owner): void {
    $streamId = rf_seed($site, 'trashed-post', 'published', 'Trashed text.');
    $pageId = rf_seed($site, 'trashed-page', 'pages/published', 'Trashed Page text.');
    $goneId = rf_seed($site, 'gone-post', 'published', 'Gone text.');
    // Each keeps a revision of itself as it was published.
    $revisions = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $revisions = [];
        foreach (['stream' => [$arguments['stream'], 'published'], 'page' => [$arguments['page'], 'pages/published'], 'gone' => [$arguments['gone'], 'published']] as $kind => [$id, $section]) {
            $page = bms_find_database_content_by_id((int)$id, [$section]);
            bms_record_revision_from_page($page, 'published', (string)$page['filename'], $owner);
            $revisions[$kind] = (int)$pdo->query('SELECT MAX(id) FROM `' . $prefix . 'revisions` WHERE post_id = ' . (int)$id)->fetchColumn();
        }
        bts_out($revisions);
        PHP, ['stream' => $streamId, 'page' => $pageId, 'gone' => $goneId]);
    // Move to Trash: a Stream Post keeps its row in Trash, a Page keeps only its Trash record.
    $token = bts_token(bts_request($site, '/admin/content.php', $owner)['body']);
    bts_request($site, '/admin/delete.php', $owner, ['csrf_token' => $token, 'post_id' => (string)$streamId, 'type' => 'published']);
    bts_request($site, '/admin/page-delete.php', $owner, ['csrf_token' => $token, 'post_id' => (string)$pageId, 'type' => 'published']);
    bts_request($site, '/admin/delete.php', $owner, ['csrf_token' => $token, 'post_id' => (string)$goneId, 'type' => 'published']);
    $trashId = (int)bts_run($site, <<<'PHP'
        $statement = $pdo->prepare('SELECT id FROM `' . $prefix . 'trash` WHERE post_id = ? ORDER BY id DESC LIMIT 1');
        $statement->execute([(int)$arguments['id']]);
        bts_out((int)$statement->fetchColumn());
        PHP, ['id' => $goneId]);
    bts_request($site, '/admin/delete-permanent.php', $owner, ['csrf_token' => $token, 'trash_id' => (string)$trashId]);
    $before = [rf_posts($site, 'stream'), rf_posts($site, 'page')];
    bts_expect(($before[0][(string)$streamId][1] ?? '') === 'trash' && !isset($before[1][(string)$pageId]) && !isset($before[0][(string)$goneId]),
        'The Stream Post and the Page are in Trash, and the third post is deleted permanently');
    foreach (['stream' => 'post in Trash', 'page' => 'Page in Trash', 'gone' => 'post that is gone'] as $kind => $what) {
        $notice = rf_restore_over_current($site, $owner, (int)$revisions[$kind]);
        $expected = $kind === 'gone' ? 'no longer exists' : 'is in Trash';
        bts_check(str_contains($notice, $expected) && [rf_posts($site, 'stream'), rf_posts($site, 'page')] === $before,
            'Restore Over Current of a revision of a ' . $what . ' is refused, and makes no post (' . $notice . ')');
    }
    $visitor = [];
    foreach (['/stream/trashed-post/', '/pages/trashed-page/', '/stream/gone-post/'] as $path) {
        bts_check(bts_request($site, $path, $visitor)['status'] === 404, $path . ' is not published again');
    }
});

/** The Revisions screen at $address: its status, the ids it lists, its line above them, and the links to other pages. */
function rf_screen(string $site, array &$owner, string $address): array
{
    $answer = bts_request($site, $address, $owner);
    preg_match_all('#<a class="button-link secondary" rel="(prev|next)" href="([^"]*)"#', $answer['body'], $links);
    return ['status' => $answer['status'], 'ids' => rf_listed($answer['body']), 'says' => preg_match('#<p class="content-results-summary">(.*?)</p>#', $answer['body'], $m) === 1 ? $m[1] : '',
        'links' => array_map('html_entity_decode', array_combine($links[1], $links[2])), 'html' => $answer['body']];
}

bts_section('Every revision is listed, in pages', static function () use ($site, &$owner): void {
    $prefix = bts_site($site)['prefix'];
    $id = rf_seed($site, 'long-story', 'published', 'The end.');
    $insert = bts_pdo()->prepare('INSERT INTO `' . $prefix . "revisions` (post_id, post_type, slug, title, status, original_filename, markdown_path, content_body, content_front_matter, content_source, content_hash, author_id, created_at) VALUES (?, 'stream', 'long-story', ?, 'draft', 'long-story.md', 'content/revisions/long-story/x.md', REPEAT(?, 22000), '{}', 'database', '', 1, '2026-01-01 00:00:00' + INTERVAL ? MINUTE)");
    for ($number = 1; $number <= 160; $number++) {
        $insert->execute([$id, 'Version ' . $number, 'Twenty characters.. ', $number]);
    }
    bts_pdo()->exec('INSERT INTO `' . $prefix . "revisions` (post_id, post_type, slug, title, status, original_filename, markdown_path, content_body, content_front_matter, content_source, content_hash, author_id, created_at) VALUES ({$id}, 'stream', 'long-story', 'Blank', 'draft', 'long-story.md', 'content/revisions/long-story/x.md', '\n \n', '{}', 'database', '', 1, '2025-01-01 00:00:00')");
    $expected = array_reverse(rf_revisions($site, $id));
    usort($expected, static fn(int $a, int $b): int => [$b === max($expected) ? 0 : $b] <=> [$a === max($expected) ? 0 : $a]);
    $first = rf_screen($site, $owner, '/admin/revisions.php?post_id=' . $id);
    bts_check($first['status'] === 200 && $first['says'] === 'Revisions 1 to 50 of 161, newest first.', 'The screen opens with 160 long revisions, and says how many there are (HTTP ' . $first['status'] . ', ' . $first['says'] . ')');
    $all = $first['ids'];
    for ($page = $first, $pages = 1; isset($page['links']['next']) && $pages < 9; $pages++) {
        $page = rf_screen($site, $owner, $page['links']['next']);
        $all = array_merge($all, $page['ids']);
    }
    bts_check($all === $expected && $pages === 4 && count(array_unique($all)) === 161 && ($page['links']['prev'] ?? '') !== '', 'Its pages have each of them once, newest first (' . count($all) . ' on ' . $pages . ')');
    bts_check(substr_count($page['html'], '>Unavailable<') === 1 && substr_count($page['html'], '>Available<') === count($page['ids']) - 1, 'One with no text is said to have none, and the others can be restored');
    $view = bts_request($site, '/admin/revisions.php?post_id=' . $id . '&view=' . $expected[120], $owner);
    bts_check($view['status'] === 200 && substr_count($view['body'], 'Twenty characters..') === 22000, 'An old one opens, with its whole text (HTTP ' . $view['status'] . ')');
    bts_pdo()->exec('DELETE FROM `' . $prefix . 'revisions` WHERE post_id = ' . $id);
});

bts_section('The revisions of a post that is gone can be deleted', static function () use ($site, &$owner): void {
    $prefix = bts_site($site)['prefix'];
    $root = bts_site($site)['root'];
    $token = bts_token(bts_request($site, '/admin/content.php', $owner)['body']);
    $act = static function (string $script, array $form) use ($site, &$owner, $token): string {
        $answer = bts_request($site, '/admin/' . $script, $owner, ['csrf_token' => $token] + $form);
        return $answer['location'] === '' ? 'HTTP ' . $answer['status'] : rf_notice(bts_request($site, (string)parse_url($answer['location'], PHP_URL_PATH) . '?' . (string)parse_url($answer['location'], PHP_URL_QUERY), $owner)['body']);
    };
    $edit = static function (int $id, string $body) use ($site, &$owner): void {
        $address = '/admin/' . (bts_row($site, 'posts', 'id = ?', [$id])['post_type'] === 'page' ? 'page-edit' : 'edit') . '.php?id=' . $id;
        bts_request($site, $address, $owner, ['body_markdown' => $body] + bts_form_fields(bts_request($site, $address, $owner)['body'], 'name="body_markdown"'));
    };
    foreach (['post' => ['published', 'delete.php', 'delete-permanent.php'], 'Page' => ['pages/drafts', 'page-delete.php', 'page-delete-permanent.php']] as $noun => [$section, $trash, $delete]) {
        $isPage = $noun === 'Page';
        $slug = 'gone-' . strtolower($noun);
        [$id, $other] = [rf_seed($site, $slug, $section, 'First.'), rf_seed($site, 'stays-' . strtolower($noun), $section, 'First.')];
        foreach (['Second.', 'Third.'] as $body) {
            $edit($id, $body);
            $edit($other, $body);
        }
        $kept = rf_revisions($site, $id);
        $others = rf_revisions($site, $other);
        bts_expect(count($kept) === 2 && count($others) === 2, $noun . ': two revisions of each');
        $form = ['post_id' => (string)$id, 'type' => $isPage ? 'page' : 'stream'];
        $screen = '/admin/revisions.php?post_id=' . $id;
        $refused = $act('revisions.php', $form);
        bts_check(!str_contains(rf_screen($site, $owner, $screen)['html'], 'revision-gone-panel') && rf_revisions($site, $id) === $kept && str_contains($refused, 'Nothing was deleted'), $noun . ': while it is there, no button deletes them, and a request is refused (' . $refused . ')');
        $act($trash, ['post_id' => (string)$id, 'type' => $isPage ? 'draft' : 'published']);
        $refused = $act('revisions.php', $form);
        $listed = rf_screen($site, $owner, $screen);
        bts_check(!str_contains($listed['html'], 'revision-gone-panel') && rf_revisions($site, $id) === $kept && str_contains($refused, 'Nothing was deleted'), $noun . ': nor while it is in Trash (' . $refused . ')');
        $record = bts_row($site, 'trash', 'post_id = ?', [$id]);
        // A Trash record from an earlier version can lack its post's id.
        bts_pdo()->prepare('UPDATE `' . $prefix . 'trash` SET post_id = NULL WHERE id = ?')->execute([$record['id']]);
        bts_pdo()->prepare('UPDATE `' . $prefix . 'posts` SET id = id + 900000 WHERE id = ?')->execute([$id]);
        $refused = $act('revisions.php', $form);
        bts_check(rf_revisions($site, $id) === $kept && str_contains($refused, 'Nothing was deleted'), $noun . ': nor when its Trash record names it by its address only (' . $refused . ')');
        bts_pdo()->prepare('UPDATE `' . $prefix . 'posts` SET id = id - 900000 WHERE id = ?')->execute([$id + 900000]);
        bts_pdo()->prepare('UPDATE `' . $prefix . 'trash` SET post_id = ? WHERE id = ?')->execute([$id, $record['id']]);

        $said = html_entity_decode(bts_request($site, '/admin/' . ($isPage ? 'pages' : 'content') . '.php?status=trash', $owner)['body'], ENT_QUOTES, 'UTF-8');
        bts_check(substr_count($said, 'Older versions stay in Admin → Revisions, where you can delete them too.') >= 2, $noun . ': before it is deleted, the owner reads that they stay, and where to delete them');
        $act($delete, ['trash_id' => (string)$record['id']]);
        bts_expect(bts_row($site, 'posts', 'id = ?', [$id]) === [] && rf_revisions($site, $id) === $kept, $noun . ': deleted for good, its revisions stay');
        $all = rf_screen($site, $owner, '/admin/revisions.php' . ($isPage ? '?type=page' : ''));
        bts_check(str_contains($all['html'], 'This ' . $noun . ' was deleted for good. <a href="/admin/revisions.php?post_id=' . $id . '">See or delete its revisions</a>') && !str_contains($all['html'], 'post_id=' . $other . '">See'), $noun . ': the list of all of them says so, and leads to them');
        $gone = rf_screen($site, $owner, $screen);
        bts_check($gone['ids'] === array_reverse($kept) && preg_match('#data-confirm="Permanently delete all 2 revisions of “Title of ' . $slug . '”\? This cannot be undone#u', $gone['html']) === 1, $noun . ': they are listed, and the button asks first, with their number');
        // The oldest has its text in a file as well, as early versions kept it.
        $path = (string)bts_row($site, 'revisions', 'id = ?', [$kept[0]])['markdown_path'];
        @mkdir(dirname($root . '/_bonumark_stream/' . $path), 0700, true);
        file_put_contents($root . '/_bonumark_stream/' . $path, "---\ntitle: Old\n---\nIn a file.\n");
        $done = $act('revisions.php', bts_form_fields($gone['html'], 'permanently</button>'));
        bts_check(rf_revisions($site, $id) === [] && rf_revisions($site, $other) === $others && str_contains($done, 'Permanently deleted all 2 revisions of “Title of ' . $slug . '”.'), $noun . ': it deletes them, and no other\'s (' . $done . ')');
        bts_check(!is_file($root . '/_bonumark_stream/' . $path), $noun . ': and the file an early version kept one in');
        $again = $act('revisions.php', $form);
        bts_check(str_contains($again, 'Nothing was deleted') && rf_screen($site, $owner, $screen)['ids'] === [], $noun . ': there is nothing left to delete (' . $again . ')');
    }
    // Revisions that name no post, as an import of an export can bring.
    $stray = static fn(string $slug): bool => bts_pdo()->prepare('INSERT INTO `' . $prefix . "revisions` (post_id, post_type, slug, title, status, original_filename, markdown_path, content_body, content_front_matter, content_source, content_hash, author_id, created_at) VALUES (NULL, 'stream', ?, 'Stray', 'draft', 'x.md', 'content/revisions/x/x.md', 'Text.', '{}', 'database', '', 1, NOW())")->execute([$slug]);
    $stray('stays-post');
    $stray('no-such-post');
    $there = rf_screen($site, $owner, '/admin/revisions.php');
    bts_check(substr_count($there['html'], 'slug=no-such-post">See or delete') === 1 && !str_contains($there['html'], 'slug=stays-post">See or delete'), 'One that names no post is of the post with its address, or of none');
    $act('revisions.php', ['slug' => 'stays-post', 'type' => 'stream']);
    $gone = rf_screen($site, $owner, '/admin/revisions.php?slug=no-such-post');
    $act('revisions.php', bts_form_fields($gone['html'], 'permanently</button>'));
    $left = bts_pdo()->query('SELECT slug FROM `' . $prefix . 'revisions` WHERE post_id IS NULL')->fetchAll(PDO::FETCH_COLUMN);
    bts_check(in_array('stays-post', $left, true) && !in_array('no-such-post', $left, true), 'and only the ones of none can be deleted (' . bts_show($left) . ')');

    // Before v0.8.0 a post got another id when it was published from Drafts or
    // moved there, and through v0.8.7 a scheduled post's revisions named none.
    // Such a revision can be of a post that is still here.
    $ran = static fn(string $migration): string => (string)bts_row($site, 'migrations', 'migration = ?', [$migration], 'migration')['ran_at'];
    $insert = bts_pdo()->prepare('INSERT INTO `' . $prefix . "revisions` (post_id, post_type, slug, title, status, original_filename, markdown_path, content_body, content_front_matter, content_source, content_hash, author_id, created_at) VALUES (?, 'stream', ?, 'Old', 'published', 'x.md', 'content/revisions/x/z.md', 'Text.', '{}', 'database', '', 1, ? + INTERVAL ? SECOND)");
    $says = static fn(string $query): bool => str_contains(rf_screen($site, $owner, '/admin/revisions.php?' . $query)['html'], 'revision-gone-panel');
    foreach ([['0021_durable_post_identity', 800001, 'post_id=800001', 'id'], ['0030_imported_posts_federation_withheld', null, 'slug=renamed-since', 'address']] as [$migration, $id, $query, $names]) {
        $insert->execute([$id, 'renamed-since', $ran($migration), -60]);
        $refused = $act('revisions.php', $id !== null ? ['post_id' => (string)$id, 'type' => 'stream'] : ['slug' => 'renamed-since', 'type' => 'stream']);
        bts_check(!$says($query) && str_contains($refused, 'Nothing was deleted') && !str_contains(rf_screen($site, $owner, '/admin/revisions.php')['html'], $query . '">See or delete'), 'One from when an ' . $names . ' alone didn\'t tell its post is not said to be of a post that is gone, and can\'t be deleted (' . $refused . ')');
        $insert->execute([$id, 'renamed-since', $ran($migration), 60]);
        bts_check($says($query), 'With one from since then the ' . $names . ' tells it');
    }
    // A site first installed with v0.8.0 or later never gave a post another
    // id, however old a revision that an import brought is.
    $insert->execute([800002, 'brought', '2024-01-01 00:00:00', 0]);
    $lock = $root . '/_bonumark_stream/installed.lock';
    $was = (string)file_get_contents($lock);
    $told = [$says('post_id=800002')];
    foreach (['0.7.2', '0.8.12'] as $version) {
        file_put_contents($lock, "Installed: 2024-01-01T00:00:00+00:00\nVersion: {$version}\n");
        $told[] = $says('post_id=800002');
    }
    file_put_contents($lock, $was);
    bts_check_same($told, [false, false, true], 'An old one tells it only on a site that was installed with v0.8.0 or later');
    bts_pdo()->exec('DELETE FROM `' . $prefix . "revisions` WHERE slug IN ('renamed-since', 'brought')");
});

bts_section('A draft made from a gone post keeps its address while its revisions tell it was public', static function () use ($site, &$owner): void {
    $token = bts_token(bts_request($site, '/admin/content.php', $owner)['body']);
    $act = static function (string $script, array $form) use ($site, &$owner, $token): array {
        return bts_request($site, '/admin/' . $script, $owner, ['csrf_token' => $token] + $form);
    };
    $id = rf_seed($site, 'known-address', 'published', 'Words.');
    $act('unpublish.php', ['post_id' => (string)$id]);
    $act('delete.php', ['post_id' => (string)$id, 'type' => 'draft']);
    $act('delete-permanent.php', ['trash_id' => (string)bts_row($site, 'trash', 'post_id = ?', [$id])['id']]);
    $panel = '/admin/revisions.php?post_id=' . $id;
    $said = 'Without them the address of “Title of known-address”, which was public, follows its words again until it is published.';
    $before = html_entity_decode(rf_screen($site, $owner, $panel)['html'], ENT_QUOTES, 'UTF-8');
    $restored = $act('restore-revision.php', ['revision_id' => (string)max(rf_revisions($site, $id)), 'restore_mode' => 'draft']);
    $draft = bts_row($site, 'posts', 'id = ?', [(int)(preg_match('/id=(\d+)/', $restored['location'], $m) === 1 ? $m[1] : 0)]);
    $after = html_entity_decode(rf_screen($site, $owner, $panel)['html'], ENT_QUOTES, 'UTF-8');
    bts_check(($draft['slug'] ?? '') === 'known-address' && !str_contains($before, 'Without them') && substr_count($after, $said) === 2 && preg_match('#data-confirm="[^"]*Without them the address#', $after) === 1,
        'Before its revisions are deleted, the owner reads what becomes of the address, on the screen and in the question');
});

bts_section('A revision says which clock its time is on', static function () use ($site, &$owner): void {
    $token = bts_token(bts_request($site, '/admin/content.php', $owner)['body']);
    $restore = static function (int $revision) use ($site, &$owner, $token): array {
        $answer = bts_request($site, '/admin/restore-revision.php', $owner, ['csrf_token' => $token, 'revision_id' => (string)$revision, 'restore_mode' => 'draft']);
        $row = bts_row($site, 'posts', 'id = ?', [(int)(preg_match('/id=(\d+)/', $answer['location'], $m) === 1 ? $m[1] : 0)]);
        return (array)json_decode((string)($row['content_front_matter'] ?? ''), true);
    };
    // The site has kept its publish times in UTC for years.
    bts_run($site, "bms_set_setting('stream_published_at_utc_cutover', '2020-01-01 00:00:00'); bts_out(true);");
    foreach (['deleted for good', 'scheduled again'] as $fate) {
        $id = rf_seed($site, 'clock-' . strtok($fate, ' '), 'drafts', 'In the evening.');
        // Published at 9:15 in the evening of June 1 in Indianapolis, 1:15 on June 2 in UTC, and saved again as published.
        bts_request($site, '/admin/publish.php', $owner, ['csrf_token' => $token, 'post_id' => (string)$id, 'type' => 'draft']);
        bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . "posts` SET published_at = '2026-06-02 01:15:00' WHERE id = ?")->execute([$id]);
        $address = '/admin/edit.php?id=' . $id;
        foreach (['Once.', 'Twice.'] as $body) {
            bts_request($site, $address, $owner, ['body_markdown' => $body, 'stream_created_at' => '2026-06-02 01:15:00'] + bts_form_fields(bts_request($site, $address, $owner)['body'], 'name="body_markdown"'));
        }
        $revision = max(rf_revisions($site, $id));
        $front = (array)json_decode((string)bts_row($site, 'revisions', 'id = ?', [$revision])['content_front_matter'], true);
        bts_expect(($front['stream_created_at'] ?? '') === '2026-06-02 01:15:00', 'The revision holds the time in UTC (' . $fate . ': ' . bts_show($front['stream_created_at'] ?? null) . ')');
        $before = $restore($revision);
        if ($fate === 'deleted for good') {
            bts_request($site, '/admin/delete.php', $owner, ['csrf_token' => $token, 'post_id' => (string)$id, 'type' => 'published']);
            bts_request($site, '/admin/delete-permanent.php', $owner, ['csrf_token' => $token, 'trash_id' => (string)bts_row($site, 'trash', 'post_id = ?', [$id])['id']]);
            bts_expect(bts_row($site, 'posts', 'id = ?', [$id]) === [], 'The post is gone');
        } else {
            bts_request($site, '/admin/unpublish.php', $owner, ['csrf_token' => $token, 'post_id' => (string)$id]);
            bts_request($site, $address, $owner, ['stream_submit_action' => 'schedule', 'stream_scheduled_at' => gmdate('Y-m-d\TH:i', time() + 5 * 86400)] + bts_form_fields(bts_request($site, $address, $owner)['body'], 'name="body_markdown"'));
            bts_expect(bts_row($site, 'posts', 'id = ?', [$id])['status'] === 'scheduled', 'The post waits for another time');
        }
        $after = $restore($revision);
        bts_check_same([$before['stream_created_at'] ?? '', $after['stream_created_at'] ?? ''], ['2026-06-01 21:15:00', '2026-06-01 21:15:00'], 'A draft made from it has the time on the site\'s clock, before and after the post was ' . $fate . ':');
        bts_check(!array_key_exists('stream_created_at_clock', $after), 'and nothing of how the revision keeps it');
    }
    // One an earlier version kept says nothing of it, and is read as before.
    $id = rf_seed($site, 'clock-before', 'published', 'Earlier.');
    bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . "posts` SET published_at = '2026-06-02 01:15:00' WHERE id = ?")->execute([$id]);
    $keep = bts_pdo()->prepare('INSERT INTO `' . bts_site($site)['prefix'] . "revisions` (post_id, post_type, slug, title, status, original_filename, markdown_path, content_body, content_front_matter, content_source, content_hash, author_id, created_at) VALUES (?, 'stream', 'clock-before', 'Earlier', 'published', 'x.md', 'content/revisions/x/y.md', 'Text.', ?, 'database', '', 1, NOW())");
    $times = [];
    foreach (['2026-06-02 01:15:00', '2026-05-30 08:00:00'] as $time) {
        $keep->execute([$id, json_encode(['stream_created_at' => $time])]);
        $times[] = $restore((int)bts_pdo()->lastInsertId())['stream_created_at'] ?? '';
    }
    bts_check_same($times, ['2026-06-01 21:15:00', '2026-05-30 08:00:00'], 'One from before is told by its post\'s own times:');
});

bts_site_stop($site);

bts_finish('Revisions follow their post test');
