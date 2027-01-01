<?php
/**
 * Restore needs something to restore (Work 66A): HTTP regression test.
 *
 * A revision with no text, in the database or in its file under
 * content/revisions/, would turn the post it is restored to into the
 * editor's placeholder. Against a disposable site it checks that:
 * - View, Compare and the Revisions list offer neither Restore as Draft nor
 *   Restore Over Current for a Stream Post's or a Page's revision with no
 *   text, or whose file holds no text;
 * - both restores refuse such a revision, say so, and change nothing: the
 *   post keeps its text and no draft is made;
 * - a revision with text, one whose text is only in its file, and a
 *   check-in's revision with a Local Place and no text are still offered
 *   both, and the check-in is restored with its place, not the placeholder;
 * - so is one whose place has no ID, only a name or a town, as an import
 *   can bring it (Work 94);
 * - and so is a post that is only a link card, restored with the card
 *   (Work 95).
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

/** The posts of $type: id => [slug, status, body]. */
function rt_posts(string $site, string $type): array
{
    return (array)bts_run($site, <<<'PHP'
        $statement = $pdo->prepare('SELECT id, slug, status, content_body FROM `' . $prefix . 'posts` WHERE post_type = ? ORDER BY id');
        $statement->execute([$arguments['type']]);
        $posts = [];
        foreach ($statement->fetchAll() as $row) {
            $posts[(string)$row['id']] = [(string)$row['slug'], (string)$row['status'], trim((string)$row['content_body'])];
        }
        bts_out($posts);
        PHP, ['type' => $type]);
}

/** How many Restore forms $html holds. */
function rt_restore_forms(string $html): int
{
    return substr_count($html, 'restore-revision.php"');
}

/** The Revisions list's row of revision $id. */
function rt_list_row(string $html, int $id): string
{
    foreach (explode('<tr>', $html) as $row) {
        if (str_contains($row, 'compare-revision.php?id=' . $id . '"')) {
            return $row;
        }
    }
    return '';
}

/** The notices a screen shows. */
function rt_notice(string $html): string
{
    preg_match_all('#<div class="flash notice[^"]*"[^>]*>.*?</div></div>#s', $html, $matches);
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(implode(' ', $matches[0])), ENT_QUOTES, 'UTF-8')) ?? '');
}

/** Restore revision $id as a draft, or with $mode 'current' over the current post; the notice the owner sees. */
function rt_restore(string $site, array &$owner, int $id, string $mode): string
{
    $token = bts_token(bts_request($site, '/admin/content.php', $owner)['body']);
    $form = ['csrf_token' => $token, 'revision_id' => (string)$id] + ($mode === 'current' ? ['restore_mode' => 'current'] : []);
    $response = bts_request($site, '/admin/restore-revision.php', $owner, $form);
    $location = (string)preg_replace('#^https?://[^/]+#', '', (string)$response['location']);
    return $location !== '' ? rt_notice(bts_request($site, $location, $owner)['body']) : '(HTTP ' . $response['status'] . ')';
}

$site = bts_site_start(['config' => ['site_name' => 'Restore Fixture', 'site_tagline' => 'Restore needs text']]);
bts_expect(bts_site_answers($site), 'Isolated loopback server starts');
$owner = bts_login($site);

// A published Stream Post and a published Page, and revisions of them as
// earlier versions could leave them.
$card = ['link_preview_url' => 'https://example.com/story', 'link_preview_title' => 'The Story', 'link_preview_description' => 'It began.', 'link_preview_site_name' => 'example.com'];
$fixture = (array)bts_run($site, <<<'PHP'
    require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
    require_once __DIR__ . '/_bonumark_stream/app/places.php';
    $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
    $ids = [];
    foreach (['stream' => ['kept-post', 'published', 'The post as it is now.'], 'page' => ['kept-page', 'pages/published', 'The Page as it is now.']] as $type => [$slug, $section, $body]) {
        bms_upsert_database_content(['slug' => $slug, 'title' => 'Title of ' . $slug, 'description' => 'About ' . $slug . '.', 'body' => $body, 'date' => '2026-04-05', 'stream_created_at' => '2026-04-05 08:00:00'], $section, $slug . '.md', $owner);
        $statement = $pdo->prepare('SELECT id FROM `' . $prefix . 'posts` WHERE slug = ? AND post_type = ?');
        $statement->execute([$slug, $type]);
        $ids[$type] = (int)$statement->fetchColumn();
    }
    $place = bms_place_save(['name' => 'Corner Café', 'category' => 'coffee', 'area_label' => 'Old Town', 'locality' => 'Tempe', 'region' => 'Arizona', 'country' => 'United States', 'latitude' => '33.4255', 'longitude' => '-111.94', 'default_display_mode' => 'exact']);
    $placeId = (int)($place['id'] ?? $place);
    $folder = bms_root_path('content/revisions/kept-post');
    if (!is_dir($folder)) {
        mkdir($folder, 0775, true);
    }
    file_put_contents($folder . '/20260102-000000-published.md', "---\ntitle: \"Kept in a file\"\nslug: kept-post\n---\n");
    file_put_contents($folder . '/20260103-000000-published.md', "---\ntitle: \"Kept in a file\"\nslug: kept-post\n---\n\nText kept in a file.\n");
    $insert = $pdo->prepare('INSERT INTO `' . $prefix . "revisions` (post_id, post_type, slug, title, status, original_filename, markdown_path, content_body, content_front_matter, content_source, content_hash, author_id, created_at) VALUES (?, ?, ?, ?, 'published', ?, ?, ?, ?, 'database', ?, ?, NOW())");
    $revisions = [];
    foreach ([
        'no text' => ['stream', '20260101-000000-published.md', '', '{"title":"Kept","description":""}'],
        'file without text' => ['stream', '20260102-000000-published.md', '', ''],
        'text in its file' => ['stream', '20260103-000000-published.md', '', ''],
        'text' => ['stream', '20260104-000000-published.md', 'The post as it was.', '{"title":"Kept"}'],
        'check-in' => ['stream', '20260105-000000-published.md', '', json_encode(['title' => 'At Corner Café', 'location_place_id' => (string)$placeId, 'location_name' => 'Corner Café', 'location_category' => 'coffee', 'location_display_mode' => 'exact'])],
        'check-in by name' => ['stream', '20260107-000000-published.md', '', json_encode(['title' => 'At Old Mill', 'location_name' => 'Old Mill', 'location_category' => 'cafe', 'location_locality' => 'Lebanon', 'location_display_mode' => 'exact'])],
        'check-in by town' => ['stream', '20260108-000000-published.md', '', json_encode(['title' => 'In Lebanon', 'location_place_id' => '0', 'location_name' => '', 'location_locality' => 'Lebanon', 'location_display_mode' => 'city'])],
        'link card' => ['stream', '20260109-000000-published.md', '', json_encode(['title' => 'A story'] + $arguments['card'])],
        'Page without text' => ['page', '20260106-000000-published.md', '', '{"title":"Kept Page","location_name":"Old Mill","link_preview_url":"https://example.com/story"}'],
    ] as $name => [$type, $file, $body, $frontMatter]) {
        $slug = $type === 'page' ? 'kept-page' : 'kept-post';
        $insert->execute([$ids[$type], $type, $slug, 'Kept ' . $name, $slug . '.md', 'content/revisions/' . $slug . '/' . $file, $body, $frontMatter, hash('sha256', $body), $owner]);
        $revisions[$name] = (int)$pdo->lastInsertId();
    }
    bts_out(['ids' => $ids, 'revisions' => $revisions, 'place' => $placeId]);
    PHP, ['card' => $card]);
$postIds = (array)$fixture['ids'];
$revisions = (array)$fixture['revisions'];
bts_expect(count($revisions) === 9 && (int)$fixture['place'] > 0, 'The posts, a Local Place and nine revisions are in place');

$offered = ['no text' => false, 'file without text' => false, 'text in its file' => true, 'text' => true, 'check-in' => true, 'check-in by name' => true, 'check-in by town' => true, 'link card' => true, 'Page without text' => false];
bts_section('Restore is offered only for a revision with something to restore', static function () use ($site, &$owner, $postIds, $revisions, $offered): void {
    $lists = [];
    foreach ($offered as $name => $expected) {
        $id = (int)$revisions[$name];
        $postId = (int)$postIds[$name === 'Page without text' ? 'page' : 'stream'];
        $lists[$postId] ??= bts_request($site, '/admin/revisions.php?post_id=' . $postId, $owner)['body'];
        $view = bts_request($site, '/admin/revisions.php?post_id=' . $postId . '&view=' . $id, $owner)['body'];
        $panel = preg_match('#<section class="panel revision-view-panel">.*?</section>#s', $view, $match) === 1 ? $match[0] : '';
        $compare = bts_request($site, '/admin/compare-revision.php?id=' . $id, $owner)['body'];
        $row = rt_list_row($lists[$postId], $id);
        $counts = [rt_restore_forms($panel), rt_restore_forms($compare), rt_restore_forms($row)];
        bts_check($panel !== '' && $row !== '' && $counts === ($expected ? [2, 2, 2] : [0, 0, 0]),
            'Revision with ' . $name . ': View, Compare and the list ' . ($expected ? 'offer' : 'offer no') . ' Restore as Draft and Restore Over Current (forms: ' . implode(', ', $counts) . ')');
    }
});

bts_section('Both restores refuse a revision with nothing to restore', static function () use ($site, &$owner, $revisions): void {
    $before = [rt_posts($site, 'stream'), rt_posts($site, 'page')];
    foreach (['no text', 'file without text', 'Page without text'] as $name) {
        foreach (['draft' => 'Restore as Draft', 'current' => 'Restore Over Current'] as $mode => $label) {
            $notice = rt_restore($site, $owner, (int)$revisions[$name], $mode);
            $after = [rt_posts($site, 'stream'), rt_posts($site, 'page')];
            bts_check(str_contains($notice, 'This revision has no text to restore.') && $after === $before,
                $label . ' of the revision with ' . $name . ' is refused, and the posts are unchanged (' . $notice . ')');
        }
    }
    $visitor = [];
    $post = bts_request($site, '/stream/kept-post/', $visitor)['body'];
    $page = bts_request($site, '/pages/kept-page/', $visitor)['body'];
    bts_check(str_contains($post, 'The post as it is now.') && str_contains($page, 'The Page as it is now.') && !str_contains($post . $page, 'Start writing here.'),
        'The post and the Page still show their own text, not the placeholder');
});

bts_section('A check-in without text is restored with its place, and a link card with the card', static function () use ($site, &$owner, $postIds, $revisions, $fixture, $card): void {
    /** The Stream Post $id, or the newest draft: its text, its place and its card. */
    $kept = static fn(int $id = 0): array => (array)bts_run($site, <<<'PHP'
        $statement = $pdo->prepare('SELECT content_body, content_front_matter FROM `' . $prefix . "posts` WHERE post_type = 'stream' AND " . ($arguments['id'] > 0 ? 'id = ?' : "status = 'draft' AND id > ?") . ' ORDER BY id DESC LIMIT 1');
        $statement->execute([$arguments['id']]);
        $row = $statement->fetch() ?: [];
        $fields = json_decode((string)($row['content_front_matter'] ?? ''), true) ?: [];
        bts_out(['text' => trim((string)($row['content_body'] ?? '')), 'place' => [(int)($fields['location_place_id'] ?? 0), (string)($fields['location_name'] ?? ''), (string)($fields['location_locality'] ?? '')],
            'card' => array_filter(array_intersect_key($fields, $arguments['card']), static fn(mixed $value): bool => (string)$value !== '')]);
        PHP, ['id' => $id, 'card' => $card]);
    $places = ['check-in' => [(int)$fixture['place'], 'Corner Café', ''], 'check-in by name' => [0, 'Old Mill', 'Lebanon'], 'check-in by town' => [0, '', 'Lebanon'], 'link card' => [0, '', '']];
    foreach ($places as $name => $place) {
        $has = ['text' => '', 'place' => $place, 'card' => $name === 'link card' ? $card : []];
        $before = rt_posts($site, 'stream');
        $notice = rt_restore($site, $owner, (int)$revisions[$name], 'draft');
        $draft = $kept();
        bts_check(count(rt_posts($site, 'stream')) === count($before) + 1 && $draft == $has,
            'Restore as Draft of the ' . $name . ' makes a draft with ' . ($name === 'link card' ? 'the card' : 'its place') . ' and no text (' . bts_show($draft) . '; ' . $notice . ')');
        $notice = rt_restore($site, $owner, (int)$revisions[$name], 'current');
        $now = $kept((int)$postIds['stream']);
        bts_check($now == $has, 'Restore Over Current makes the post that ' . $name . ' (' . bts_show($now) . '; ' . $notice . ')');
    }
    $visitor = [];
    $shown = bts_request($site, '/stream/kept-post/', $visitor)['body'];
    bts_check(str_contains($shown, 'The Story') && !str_contains($shown, 'Start writing here.'), 'and its page shows the card, not the placeholder');
});

bts_site_stop($site);
bts_finish('Restore needs text test');
