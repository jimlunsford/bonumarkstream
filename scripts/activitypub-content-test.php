<?php
/**
 * What other servers get of the site's posts, and what the site takes and
 * shows of theirs: database regression test (Work 86B). Other servers are
 * local fixtures, in process: nothing leaves the machine.
 *
 * Covers:
 * - a post's pictures, in the gallery and in its text, without a name where
 *   the owner gave no description; its tags; and a check-in without words,
 *   by the post's own "Show as";
 * - an answer to a note names its author, and its page says what it answers
 *   when that note is public;
 * - replies and followed notes that are only a picture, polls and articles;
 * - a reply whose address, or whose writer's, has letters past ASCII links to
 *   both (Work 94);
 * - an approved reply that changes waits for approval again, and so does a
 *   private one that is sent to the public;
 * - whom a note was sent to, and no Boost of one that isn't public;
 * - content warnings, sensitive pictures, and a stored note that can't be
 *   cleaned again.
 *
 * Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_apcontent_ci_* tables are created
 * and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
require __DIR__ . '/fixtures/activitypub-inbox.php';
require __DIR__ . '/fixtures/activitypub-deliveries.php';
bts_require_database();
$root = apd_start((string)getenv('BMS_ACTIVITYPUB_CONTENT_TEST_SOURCE') ?: dirname(__DIR__), 'apcontent');

const APC_PUBLIC = 'https://www.w3.org/ns/activitystreams#Public';
const APC_ACTOR = 'https://example.test/activitypub/actor';
const APC_PICTURE = ['type' => 'Document', 'mediaType' => 'image/jpeg', 'url' => 'https://masto.example/media/cat.jpg', 'name' => 'My cat'];

/** Save the post $id, or a new one, published, with $fields of its front matter. Returns its id. */
function apc_save(string $body, array $fields = [], int $id = 0): int
{
    static $number = 0;
    $slug = $id > 0 ? (string)apd_sql('SELECT slug FROM {p}posts WHERE id = ?', [$id])[0]['slug'] : 'content-post-' . ++$number;
    $page = bms_parse_markdown_string(bms_build_markdown_document($fields + ['title' => $slug, 'slug' => $slug, 'status' => 'published', 'content_type' => 'stream', 'date' => gmdate('Y-m-d'), 'description' => '', 'category' => 'Stream', 'tags' => [], 'stream_created_at' => gmdate('Y-m-d H:i:s')], $body));
    if ($id > 0) {
        $page['post_id'] = $page['id'] = $id;
    }
    return bms_upsert_database_content(bms_database_content_page_for_status($page, 'published', 'stream'), 'published', $slug . '.md', 1);
}

/** The activities stored for the post $id, oldest first. */
function apc_activities(int $id): array
{
    return array_map(static fn(array $row): array => (array)json_decode((string)$row['payload_json'], true), apd_sql('SELECT payload_json FROM {p}activitypub_publication_events WHERE post_id = ? AND payload_json IS NOT NULL ORDER BY id', [$id]));
}

/** The object followers were last sent of the post $id. */
function apc_sent(int $id): array
{
    $activities = apc_activities($id);
    return (array)(end($activities)['object'] ?? []);
}

/** A file in the Media Library, uploaded as $original, with $alt. Returns its path. */
function apc_media(string $root, string $original, string $alt): string
{
    $path = 'media/2026/12/bms-' . bin2hex(random_bytes(6)) . '.png';
    if (!is_dir(dirname($root . '/' . $path))) {
        mkdir(dirname($root . '/' . $path), 0700, true);
    }
    $image = imagecreatetruecolor(8, 6);
    imagepng($image, $root . '/' . $path);
    apd_insert('media', ['filename' => basename($path), 'original_filename' => $original, 'mime_type' => 'image/png', 'file_size' => filesize($root . '/' . $path), 'width' => 8, 'height' => 6, 'alt_text' => $alt, 'public_path' => $path, 'created_at' => apd_time(0), 'updated_at' => apd_time(0)]);
    return $path;
}

/** A Note of $uri's. */
function apc_note(string $uri, string $content, array $more = []): array
{
    return $more + ['id' => $uri . '/statuses/' . bin2hex(random_bytes(5)), 'type' => 'Note', 'attributedTo' => $uri, 'content' => $content, 'to' => [APC_PUBLIC], 'cc' => [$uri . '/followers']];
}

function apc_create(string $uri, array $note): string
{
    return apd_receive($uri, ['type' => 'Create', 'object' => $note]);
}

function apc_update(string $uri, array $note): string
{
    return apd_receive($uri, ['type' => 'Update', 'object' => $note]);
}

function apc_reply_row(array $note): array
{
    return apd_sql('SELECT * FROM {p}activitypub_remote_replies WHERE remote_object_uri = ?', [$note['id']])[0] ?? [];
}

/** The post's public comments, as its page shows them. */
function apc_comments(int $postId): string
{
    return bms_render_comments_panel((string)apd_sql('SELECT slug FROM {p}posts WHERE id = ?', [$postId])[0]['slug']);
}

/** The Following card of $note. */
function apc_following(array $note): array
{
    $rows = bms_activitypub_following_presentation_rows(bms_activitypub_following_cached_rows());
    return array_values(array_filter($rows, static fn(array $row): bool => $row['object_uri'] === $note['id']))[0] ?? [];
}

/** The Following page with $rows, as Midnight Ledger draws it. */
function apc_following_page(array $rows): string
{
    return bms_render_public_theme_template('following', ['items' => $rows, 'site_name' => 'Test', 'title' => 'Following', 'csrf' => 'token', 'conversation' => false]);
}

$ann = 'https://masto.example/users/ann';
$annId = apd_follower('masto.example', 'ann');
apd_insert('activitypub_following', ['remote_actor_id' => $annId, 'actor_uri' => $ann, 'follow_activity_uri' => 'https://example.test/activitypub/activities/owner/follow/1', 'state' => 'accepted', 'state_changed_at' => apd_time(0), 'created_at' => apd_time(0), 'updated_at' => apd_time(0)]);

bts_section('A picture is sent with the description the owner gave it, and without a name when there is none', static function () use ($root): void {
    $plain = apc_media($root, 'Letter from the clinic.png', '');
    $generic = apc_media($root, 'IMG_4022.png', 'Uploaded image');
    $imported = apc_media($root, 'IMG_4024.png', 'Imported image');
    bts_check(!isset(apc_sent(apc_save("Raw.\n\n<img src=\"/{$imported}\">"))['attachment'][0]['name']), 'Nor has one an import brought, or an image tag without a description');
    $described = apc_media($root, 'IMG_4023.png', 'A red barn');
    $id = apc_save('Three pictures', ['featured_media' => $plain, 'media_gallery' => [$plain, $generic, $described]]);
    $attachments = apc_sent($id)['attachment'] ?? [];
    bts_check(array_column($attachments, 'url') === array_map(static fn(string $path): string => 'https://example.test/' . $path, [$plain, $generic, $described]), 'All three are sent, in order');
    bts_check(array_map(static fn(array $a): ?string => $a['name'] ?? null, $attachments) === [null, null, 'A red barn'], 'Only the described one has a name (' . bts_show(array_map(static fn(array $a): ?string => $a['name'] ?? null, $attachments)) . ')');
    bts_check(!str_contains((string)json_encode(apc_activities($id)), 'clinic'), 'The uploaded file\'s own name is nowhere in what is sent');
});

bts_section('Pictures in the text are attachments too, after the gallery\'s, four at most', static function () use ($root): void {
    $gallery = apc_media($root, 'a.png', 'In the gallery');
    $inline = [];
    foreach (range(1, 4) as $number) {
        $inline[] = apc_media($root, "b{$number}.png", 'Library ' . $number);
    }
    $id = apc_save("Look.\n\n![Written here](/{$inline[0]})\n\n![](/{$inline[1]})\n\n![Again](/{$gallery})\n\n`![code](/{$inline[2]})`", ['featured_media' => $gallery]);
    $sent = apc_sent($id);
    bts_check(array_column($sent['attachment'] ?? [], 'name') === ['In the gallery', 'Written here', 'Library 2'], 'Each is sent once, by the words written with it or its own, and code is no picture (' . bts_show(array_column($sent['attachment'] ?? [], 'name')) . ')');
    bts_check(str_contains((string)$sent['content'], '<img '), 'The text keeps them');
    $id = apc_save(implode("\n\n", array_map(static fn(string $path): string => "![x](/{$path})", $inline)), ['featured_media' => $gallery]);
    bts_check(count(apc_sent($id)['attachment'] ?? []) === 4, 'A post sends four at most');
    $id = apc_save('Elsewhere: ![A map](https://maps.example/tile.png) ![No type](https://maps.example/tile)');
    bts_check(array_column(apc_sent($id)['attachment'] ?? [], 'url') === ['https://maps.example/tile.png'], 'One at another address is sent when that says it is a picture');
});

bts_section('The post\'s tags are sent', static function (): void {
    $id = apc_save("A Snow day at the Café, 日本. #Coffee, not `#include`, &#35;1 or [a link](https://a.example/#part).\n\nRead C++ and .NET in 2026.", ['tags' => ['coffee', 'snow day', 'Café', 'C++', '.NET', '2026', '日本', 'Leaving work', 'caf']]);
    $sent = apc_sent($id);
    bts_check(array_column($sent['tag'] ?? [], 'name') === ['#Coffee', '#snowday', '#Café', '#日本'], 'Those its text shows, each by a name other servers take; one that would mean something else is left out (' . bts_show(array_column($sent['tag'] ?? [], 'name')) . ')');
    bts_check(($sent['tag'][1] ?? []) === ['type' => 'Hashtag', 'href' => 'https://example.test/search.php?q=snow%20day', 'name' => '#snowday'], 'It links the search for it here');
    bts_check(!str_contains((string)json_encode(apc_activities($id)), 'eaving'), 'A tag that no page shows is not sent');
    $activity = apc_activities($id)[0];
    bts_check(($activity['@context'][1]['Hashtag'] ?? '') === 'as:Hashtag', 'The activity says what a hashtag is');
    $outbox = bms_activitypub_outbox_document(bms_activitypub_published_stream_posts(1, 20), 1, 1);
    bts_check(($outbox['@context'][1]['Hashtag'] ?? '') === 'as:Hashtag' && bms_activitypub_outbox_document([], 0, 1)['@context'] === 'https://www.w3.org/ns/activitystreams', 'So does the outbox');
    $id = apc_save('Untagged');
    bts_check(!isset(apc_sent($id)['tag']) && apc_activities($id)[0]['@context'] === 'https://www.w3.org/ns/activitystreams', 'A post without tags sends none');
});

bts_section('A check-in without words says what its page says', static function (): void {
    $place = ['location_place_id' => '1', 'location_name' => 'Rose <Café>', 'location_category' => 'cafe', 'location_area' => 'Broad Ripple', 'location_locality' => 'Indianapolis', 'location_region' => 'IN', 'location_country' => 'US'];
    $id = apc_save('', $place + ['location_display_mode' => 'exact']);
    bts_check(apc_sent($id)['content'] === '<p>Checked in at Rose &lt;Café&gt;, Indianapolis, IN.</p>', 'Shown as the exact place: ' . bts_show(apc_sent($id)['content']));
    apc_save('', $place + ['location_display_mode' => 'exact'], $id);
    bts_check(count(apc_activities($id)) === 1, 'Saving it unchanged sends nothing');
    apc_save('', $place + ['location_display_mode' => 'city'], $id);
    $types = array_column(apc_activities($id), 'type');
    bts_check($types === ['Create', 'Update'] && apc_sent($id)['content'] === '<p>Checked in at Indianapolis, IN.</p>', 'Shown as the city since, followers get the city and no more: ' . bts_show([$types, apc_sent($id)['content']]));
    apc_save('', $place + ['location_display_mode' => 'area'], $id);
    bts_check(str_contains(apc_sent($id)['content'], 'Broad Ripple') && !str_contains((string)json_encode(apc_sent($id)), 'Rose'), 'Shown as the area: ' . bts_show(apc_sent($id)['content']));
    apc_save('', ['location_place_id' => '2', 'location_name' => 'Rose Café', 'location_display_mode' => 'city'], $id);
    bts_check(apc_sent($id)['content'] === '' && count(apc_activities($id)) === 4, 'With a place that has no city, shown as the city, its page shows no place, and nothing of it is sent: ' . bts_show([apc_sent($id)['content'], array_column(apc_activities($id), 'type')]));
    foreach (['a video' => '[My clip](/media/2026/12/a.mp4)', 'a sound file' => '[My song](/media/2026/12/a.mp3)', 'a line' => '---', 'a picture' => '![](https://a.example/b.png)', 'a heading' => '# Lunch'] as $what => $body) {
        $id = apc_save($body, $place + ['location_display_mode' => 'exact']);
        $first = (string)apc_sent($id)['content'];
        apc_save($body, $place + ['location_display_mode' => 'exact'], $id);
        $saved = count(apc_activities($id));
        apc_save($body, $place + ['location_display_mode' => 'city'], $id);
        bts_check(str_contains($first, 'Rose') && $saved === 1 && count(apc_activities($id)) === 2 && !str_contains((string)json_encode(apc_sent($id)), 'Rose'), 'With only ' . $what . ' in its text, the change of its place is told too');
    }
    $id = apc_save('Good coffee.', $place + ['location_display_mode' => 'exact']);
    bts_check(!str_contains((string)json_encode(apc_sent($id)), 'Rose'), 'A post with words is sent as before');
    apc_save('Good coffee.', $place + ['location_display_mode' => 'city'], $id);
    bts_check(count(apc_activities($id)) === 1, 'and another "Show as" sends nothing for it');
});

bts_section('A check-in from before an upgrade, and a pause', static function () use ($root): void {
    $place = ['location_place_id' => '1', 'location_name' => 'Rose Café', 'location_locality' => 'Indianapolis', 'location_display_mode' => 'exact'];
    [$old, $new, $changed, $hidden] = [apc_save('', $place), apc_save('', $place), apc_save('', $place), apc_save('', $place)];
    $picture = '![](/' . apc_media($root, 'p.png', '') . ')';
    $placed = apc_save($picture);
    // What the version before stored: the hash without the place.
    $before = hash('sha256', (string)json_encode(['body' => '', 'featured_media' => '', 'media_gallery' => []], JSON_UNESCAPED_SLASHES));
    foreach (['activitypub_local_objects', 'activitypub_publication_events'] as $table) {
        apd_sql("UPDATE {p}{$table} SET content_hash = ? WHERE post_id IN (?, ?)", [$before, $old, $hidden]);
    }
    // All were published a minute before the pause, in one second each.
    foreach ([['posts', 'id'], ['activitypub_local_objects', 'post_id']] as [$table, $column]) {
        apd_sql("UPDATE {p}{$table} SET updated_at = ? WHERE {$column} IN (?, ?, ?, ?, ?)", [apd_time(-60), $old, $new, $changed, $hidden, $placed]);
    }
    apx_setting('activitypub_paused', '1');
    bms_activitypub_recording_changed(true);
    // Paused by an earlier version, which didn't keep when: every post is looked at.
    apx_setting('activitypub_paused_at', '');
    apc_save('', $place, $new);
    foreach ([$changed, $hidden] as $id) {
        apc_save('', ['location_display_mode' => 'city'] + $place, $id);
    }
    apc_save($picture, $place, $placed);
    apx_setting('activitypub_paused', '0');
    bms_activitypub_recording_changed(false);
    for ($run = 0; $run < 5; $run++) {
        bms_activitypub_catch_up();
    }
    bts_check(array_map(static fn(int $id): int => count(apc_activities($id)), [$old, $new, $changed, $hidden, $placed]) === [1, 1, 2, 2, 2], 'An old one that nobody touched and a new one saved unchanged are not told again. One shown another way since is, also an old one, and so is a place added to a picture');
    bts_check(!str_contains((string)json_encode([apc_sent($changed), apc_sent($hidden)]), 'Rose'), 'and by the city only');
});

bts_section('An answer names the one it answers, and its page says what it answers', static function () use ($ann, $annId): void {
    foreach (['public' => true, 'owner' => false, '' => false] as $visibility => $said) {
        $uri = apd_note($annId, 'masto.example', 'ann', $visibility);
        $target = apd_sql('SELECT * FROM {p}activitypub_remote_objects WHERE object_uri = ?', [$uri])[0];
        // As Reply stores it: a draft first, with what it answers.
        $slug = 'answer-' . ($visibility ?: 'unknown');
        $page = bms_parse_markdown_string(bms_build_markdown_document(['title' => $slug, 'slug' => $slug, 'status' => 'draft', 'content_type' => 'stream', 'date' => gmdate('Y-m-d'), 'description' => '', 'category' => 'Stream', 'tags' => []], 'Good to see you!'));
        $id = bms_upsert_database_content(bms_database_content_page_for_status($page, 'draft', 'stream'), 'drafts', $slug . '.md', 1);
        bms_activitypub_attach_owner_reply_target($id, $target);
        apc_save('Good to see you!', [], $id);
        $activity = apc_activities($id)[0];
        $sent = $activity['object'];
        bts_check(($sent['inReplyTo'] ?? '') === $uri && $sent['cc'] === ['https://example.test/activitypub/followers', $ann] && $activity['cc'] === $sent['cc'], 'It is addressed to the author of a note sent to ' . ($visibility ?: 'whom an earlier version did not keep'));
        bts_check(($sent['tag'] ?? []) === [['type' => 'Mention', 'href' => $ann, 'name' => '@ann@masto.example']], 'and mentions them');
        $html = bms_render_stream_single(bms_find_database_content_by_id($id, ['published']));
        bts_check(str_contains($html, 'In reply to <a href="' . $uri . '"') === $said && (str_contains($html, '@ann@masto.example') === $said), 'Its page ' . ($said ? 'says' : 'doesn\'t say') . ' what it answers');
        if ($said) {
            apd_sql("UPDATE {p}activitypub_remote_objects SET lifecycle_state = 'deleted' WHERE id = ?", [(int)$target['id']]);
            bts_check(!str_contains(bms_render_stream_single(bms_find_database_content_by_id($id, ['published'])), 'In reply to'), 'Once that note is deleted, no more');
        }
    }
    apd_withdraw($id);
    $delete = apc_activities($id)[1];
    bts_check($delete['type'] === 'Delete' && in_array($ann, $delete['cc'], true), 'The withdrawal is addressed to them too');
    bms_activitypub_block_actor($ann);
    bts_check(bms_activitypub_reply_mention(bms_activitypub_reply_target_for_post($id)) === null, 'Someone blocked since is not named any more');
    bms_activitypub_unblock('actor', $ann);
    apd_sql("UPDATE {p}activitypub_following SET state = 'accepted'");
});

bts_section('Only pictures, polls and articles come in as replies', static function () use ($ann): void {
    $post = apc_save('A post to answer');
    $object = (string)bms_activitypub_local_object($post)['object_uri'];
    $approve = static function (array $note): void { bms_activitypub_moderate_remote_reply((int)apc_reply_row($note)['id'], 'approve', 1); };

    $cat = apc_note($ann, '', ['inReplyTo' => $object, 'attachment' => [APC_PICTURE]]);
    bts_check(apc_create($ann, $cat) === '202 reply_pending', 'A reply that is only a picture is taken');
    $approve($cat);
    bts_check(str_contains(apc_comments($post), '<a href="' . $cat['id'] . '" rel="nofollow noopener noreferrer">Picture: My cat</a>'), 'Once approved, it is a link to it, with the picture\'s description');
    bts_check(str_starts_with(apc_create($ann, apc_note($ann, '', ['inReplyTo' => $object])), '400'), 'A reply with nothing in it is refused');

    $poll = apc_note($ann, '<p>Tea or <b>coffee</b>?</p>', ['type' => 'Question', 'inReplyTo' => $object, 'url' => 'https://masto.example/@ann/7', 'oneOf' => [['type' => 'Note', 'name' => 'Tea <script>'], ['type' => 'Note', 'name' => 'Coffee']]]);
    bts_check(apc_create($ann, $poll) === '202 reply_pending', 'A poll is taken');
    $html = (string)apc_reply_row($poll)['content_html'];
    bts_check($html === '<p>Tea or <strong>coffee</strong>?</p><ul><li>Tea &lt;script&gt;</li><li>Coffee</li></ul><p><a href="https://masto.example/@ann/7" rel="nofollow noopener noreferrer">Open the poll</a></p>', 'as its text, its options and a link: ' . bts_show($html));
    $approve($poll);
    $poll['oneOf'][0]['replies'] = ['type' => 'Collection', 'totalItems' => 4];
    bts_check(apc_update($ann, $poll) === '202 reply_update_unchanged' && apc_reply_row($poll)['moderation_state'] === 'approved', 'A vote changes nothing of it');

    $article = apc_note($ann, str_repeat('<p>A long read.</p>', 5000), ['type' => 'Article', 'inReplyTo' => $object, 'name' => 'On <snow>', 'summary' => '<p>Why it is <i>white</i>.</p>']);
    bts_check(apc_create($ann, $article) === '202 reply_pending', 'An article is taken, however long it is');
    $html = (string)apc_reply_row($article)['content_html'];
    bts_check($html === '<p><strong>On &lt;snow&gt;</strong></p><p>Why it is <em>white</em>.</p><p><a href="' . $article['id'] . '" rel="nofollow noopener noreferrer">Read the article</a></p>', 'as its title, its summary and a link: ' . bts_show($html));
    bts_check(bms_activitypub_remote_reply_rows('', 20)[0]['receipt_json'] !== '' && bms_activitypub_reply_receipt_details((string)apd_sql('SELECT activity_json FROM {p}activitypub_inbox_receipts WHERE id = ?', [apc_reply_row($article)['last_receipt_id']])[0]['activity_json'])['warning'] === '', 'Its summary is no content warning');
    bts_check(str_starts_with(apc_create($ann, apc_note($ann, 'x', ['type' => 'Event', 'inReplyTo' => $object])), '400'), 'Anything else is refused, as before');
});

bts_section('and in Following', static function () use ($ann): void {
    $poll = apc_note($ann, '<p>Which?</p>', ['type' => 'Question', 'anyOf' => [['type' => 'Note', 'name' => 'This'], ['type' => 'Note', 'name' => 'That']]]);
    $article = apc_note($ann, '<p>Long</p>', ['type' => 'Article', 'name' => 'A title', 'summary' => 'In short', 'sensitive' => true]);
    $cat = apc_note($ann, '', ['attachment' => [APC_PICTURE]]);
    foreach ([$poll, $article, $cat] as $note) {
        bts_check(apc_create($ann, $note) === '202 remote_note_cached', 'A ' . $note['type'] . ' is taken');
    }
    bts_check(str_contains(apc_following($poll)['content_html'], '<li>That</li>') && str_contains(apc_following($poll)['content_html'], 'Open the poll'), 'The poll shows its options and a link');
    bts_check(!str_contains(apc_following($article)['content_html'], 'In short') && apc_following($article)['summary'] === 'In short', 'A sensitive article\'s summary is its warning');
    bts_check(apc_update($ann, $poll) === '202 remote_note_updated' && str_contains(apc_following($poll)['content_html'], '<li>That</li>'), 'An Update of a poll is taken');
    bts_check(apd_sql("SELECT DISTINCT object_type FROM {p}activitypub_remote_objects") === [['object_type' => 'Note']], 'Each is kept as a note');
});

bts_section('A reply whose address has letters past ASCII links to it, and to its writer', static function (): void {
    $post = apc_save('A post answered from afar');
    $object = (string)bms_activitypub_local_object($post)['object_uri'];
    $jorg = 'https://masto.example/users/jörg';
    apd_follower('masto.example', 'jörg');
    $link = 'https://masto.example/users/j%C3%B6rg';
    foreach (['picture' => [[], ['attachment' => [APC_PICTURE]], 'Picture: My cat'], 'poll' => [['<p>Tea?</p>'], ['type' => 'Question', 'oneOf' => [['type' => 'Note', 'name' => 'Yes']]], 'Open the poll'], 'article' => [[], ['type' => 'Article', 'name' => 'Snow', 'url' => 'https://masto.example/@jörg/schnee'], 'Read the article']] as $kind => [$text, $more, $words]) {
        $note = apc_note($jorg, $text[0] ?? '', $more + ['id' => $jorg . '/statuses/grüße-' . $kind, 'inReplyTo' => $object]);
        bts_expect(apc_create($jorg, $note) === '202 reply_pending', 'A reply from there that is a ' . $kind . ' is taken');
        bms_activitypub_moderate_remote_reply((int)apc_reply_row($note)['id'], 'approve', 1);
        $html = apc_comments($post);
        bts_check(str_contains($html, '<a href="' . $link . '/statuses/gr%C3%BC%C3%9Fe-' . $kind . '" rel="nofollow noopener noreferrer">' . $words . '</a>'), 'Its link leads there: ' . $words);
    }
    preg_match_all('#<a href="([^"]*)"><bdi>#', $html, $writers);
    bts_check($writers[1] === [$link, $link, $link], 'Each writer\'s name links to their profile (' . bts_show($writers[1]) . ')');
    bts_check(!str_contains($html, 'href="#"'), 'No link leads nowhere');
});

bts_section('An approved reply that changes waits for approval again', static function () use ($ann): void {
    $post = apc_save('Another post to answer');
    $object = (string)bms_activitypub_local_object($post)['object_uri'];
    $note = apc_note($ann, '<p>Lovely!</p>', ['inReplyTo' => $object, 'attachment' => [APC_PICTURE], 'summary' => null]);
    apc_create($ann, $note);
    $id = (int)apc_reply_row($note)['id'];
    $state = static fn(): string => (string)apc_reply_row($note)['moderation_state'];
    $changes = [
        'its text' => ['content' => '<p>BUY PILLS</p>'],
        'a link in it' => ['content' => '<p>BUY <a href="https://pills.example/">PILLS</a></p>'],
        'its picture' => ['attachment' => [['url' => 'https://masto.example/media/dog.jpg'] + APC_PICTURE]],
        'the picture\'s description' => ['attachment' => [['name' => 'Another cat', 'url' => 'https://masto.example/media/dog.jpg'] + APC_PICTURE]],
        'its warning' => ['summary' => 'Spoiler', 'sensitive' => true],
    ];
    bts_check(!bms_activitypub_reply_changed_since_approval(apc_reply_row($note)), 'A new reply was never approved');
    foreach ($changes as $what => $change) {
        bms_activitypub_moderate_remote_reply($id, 'approve', 1);
        bts_expect(bms_activitypub_public_reply_rows([$post]) !== [], 'It is public');
        bts_check(apc_update($ann, ['updated' => gmdate('Y-m-d\TH:i:s\Z')] + $note) === '202 reply_update_unchanged' && $state() === 'approved', 'An Update that changes nothing leaves it public');
        $note = $change + $note;
        bts_check(apc_update($ann, $note) === '202 reply_updated' && $state() === 'pending' && bms_activitypub_public_reply_rows([$post]) === [], 'One that changes ' . $what . ' takes it off the page');
        bts_check(bms_activitypub_reply_changed_since_approval(apc_reply_row($note)), 'Moderation knows that it was approved before');
    }
    bms_activitypub_moderate_remote_reply($id, 'pending', 1);
    bts_check(!bms_activitypub_reply_changed_since_approval(apc_reply_row($note)), 'One the owner sets to Pending says nothing of a change');
    foreach (['hide' => 'hidden', 'reject' => 'rejected'] as $action => $kept) {
        bms_activitypub_moderate_remote_reply($id, $action, 1);
        $note['content'] = '<p>' . $action . '</p>';
        apc_update($ann, $note);
        bts_check($state() === $kept, 'A ' . $kept . ' reply that changes stays ' . $kept);
    }
});

bts_section('Content warnings, private replies and pictures in moderation and on the post', static function () use ($ann, $root): void {
    $post = apc_save('A post with a spoiler under it');
    $object = (string)bms_activitypub_local_object($post)['object_uri'];
    $warned = apc_note($ann, '<p>who dies at the end</p>', ['inReplyTo' => $object, 'summary' => 'Spoiler <b>', 'sensitive' => true]);
    $private = apc_note($ann, '<p>just between us</p>', ['inReplyTo' => $object, 'to' => [APC_ACTOR], 'cc' => [], 'attachment' => [APC_PICTURE]]);
    foreach ([$warned, $private] as $note) {
        apc_create($ann, $note);
    }
    require_once $root . '/admin/_activitypub-ui.php';
    $marks = static function (array $note): string {
        $row = array_values(array_filter(bms_activitypub_remote_reply_rows('', 100), static fn(array $row): bool => $row['remote_object_uri'] === $note['id']))[0];
        $details = bms_activitypub_reply_receipt_details((string)$row['receipt_json']);
        ob_start();
        bms_ap_admin_reply_marks($row, $details);
        bms_ap_admin_reply_media($details['media']);
        return (string)ob_get_clean();
    };
    bts_check(str_contains($marks($warned), 'Content warning: Spoiler') && !str_contains($marks($warned), 'Private'), 'Moderation shows the warning');
    bts_check(str_contains($marks($private), 'Private: sent only to you') && str_contains($marks($private), '<a href="https://masto.example/media/cat.jpg" rel="nofollow noopener noreferrer">Picture: My cat</a>'), 'and that a reply was sent only to the owner, with a picture');
    foreach ([$warned, $private] as $note) {
        bms_activitypub_moderate_remote_reply((int)apc_reply_row($note)['id'], 'approve', 1);
    }
    $html = apc_comments($post);
    bts_check(preg_match('#<details class="comment-content-warning"><summary>Spoiler</summary>\s*<div class="comment-federated-content"><p>who dies at the end</p></div>\s*</details>#', $html) === 1, 'Visitors see the warning, and open the text');
    bts_check(!str_contains($html, 'between us'), 'A private reply isn\'t shown, approved or not');

    // Approve is for what the page showed: a reply its author changed since is not approved (Work 87).
    $shown = static function (array $note): array {
        $row = array_values(array_filter(bms_activitypub_remote_reply_rows('', 100), static fn(array $row): bool => $row['remote_object_uri'] === $note['id']))[0];
        return [(int)$row['id'], bms_activitypub_reply_shown_mark($row, bms_activitypub_reply_receipt_details((string)$row['receipt_json']))];
    };
    $edits = [
        'its text' => ['content' => '<p>Buy my things</p>'], 'its warning' => ['summary' => 'A warning', 'sensitive' => true],
        'its picture' => ['attachment' => [APC_PICTURE]], 'a picture\'s description' => ['attachment' => [['name' => 'Another cat'] + APC_PICTURE]],
    ];
    foreach ($edits as $what => $edit) {
        $kind = apc_note($ann, '<p>A kind word</p>', ['inReplyTo' => $object] + ($what === 'a picture\'s description' ? ['attachment' => [APC_PICTURE]] : []));
        apc_create($ann, $kind);
        [$id, $mark] = $shown($kind);
        apc_update($ann, array_replace($kind, $edit, ['updated' => gmdate('Y-m-d\TH:i:s\Z')]));
        bts_check(bms_activitypub_moderate_remote_reply($id, 'approve', 1, $mark) === 'changed' && apc_reply_row($kind)['moderation_state'] === 'pending', 'A reply whose author changed ' . $what . ' after the page was opened is not approved');
        bts_check(bms_activitypub_moderate_remote_reply($id, 'approve', 1, $shown($kind)[1]) === 'approved', 'Read again, it is');
    }
    $kind = apc_note($ann, '<p>Kind again</p>', ['inReplyTo' => $object]);
    apc_create($ann, $kind);
    [$id, $mark] = $shown($kind);
    apc_update($ann, ['updated' => gmdate('Y-m-d\TH:i:s\Z')] + $kind);
    bts_check(bms_activitypub_moderate_remote_reply($id, 'approve', 1, $mark) === 'approved', 'One sent again as it was is approved');
    bts_check(bms_activitypub_moderate_remote_reply($id, 'approve', 1, '') === 'changed', 'An approval that doesn\'t say what its page showed approves nothing');
    $row = apc_reply_row($kind);
    $marks = array_map(static fn(string $visibility): string => bms_activitypub_reply_shown_mark($row, ['warning' => '', 'media' => [], 'visibility' => $visibility]), ['public', 'followers', 'owner']);
    bts_check(count(array_unique($marks)) === 3, 'Whom it was sent to is a part of what the page showed');
    foreach (['reject' => 'rejected', 'hide' => 'hidden', 'pending' => 'pending'] as $action => $state) {
        bts_check(bms_activitypub_moderate_remote_reply($id, $action, 1, $mark . 'x') === $state, ucfirst($action) . ' works whatever changed');
    }
    foreach (bms_activitypub_remote_reply_rows('', 100) as $position => $row) {
        if (bms_activitypub_remote_reply_position((int)$row['id']) !== $position) {
            bts_check(false, 'The reply ' . $row['id'] . ' is found at its place in the list');
        }
    }

    // An address that only looks like the public's is not the public's.
    foreach ([" as:Public ", APC_PUBLIC . "\n"] as $address) {
        $odd = apc_note($ann, '<p>oddly addressed</p>', ['inReplyTo' => $object, 'to' => [$address], 'cc' => []]);
        apc_create($ann, $odd);
        bms_activitypub_moderate_remote_reply((int)apc_reply_row($odd)['id'], 'approve', 1);
        bts_check(!str_contains(apc_comments($post), 'oddly addressed'), 'A reply sent to ' . bts_show($address) . ' isn\'t shown');
    }

    // Replies an earlier version stored: their receipts kept neither.
    foreach (['a picture' => [['attachment' => [APC_PICTURE]], 'approved'], 'a warning' => [['summary' => 'Late warning'], 'pending']] as $what => [$more, $state]) {
        $old = apc_note($ann, '<p>From before, with ' . $what . '</p>', $more + ['inReplyTo' => $object]);
        apc_create($ann, $old);
        $row = apc_reply_row($old);
        apd_sql('UPDATE {p}activitypub_inbox_receipts SET activity_json = ? WHERE id = ?', [json_encode(['id' => $row['last_activity_uri'], 'type' => 'Create', 'actor' => $ann, 'object' => ['id' => $old['id'], 'to' => [APC_PUBLIC]]]), $row['last_receipt_id']]);
        bms_activitypub_moderate_remote_reply((int)$row['id'], 'approve', 1);
        apx_setting('activitypub_receipts_trimmed_through', '0');
        bms_activitypub_trim_inbox_receipts();
        apc_update($ann, $old);
        bts_check(apc_reply_row($old)['moderation_state'] === $state, 'An earlier version\'s approved reply with ' . $what . ', sent again unchanged: ' . $state);
    }

    // A private reply the owner approved, which its author then sends to the public with the same words.
    foreach (['only to the owner' => [[APC_ACTOR], []], 'to followers' => [[$ann . '/followers'], [APC_ACTOR]], 'to others too' => [[APC_ACTOR, 'https://other.example/users/bo'], []]] as $whom => [$to, $cc]) {
        $words = 'Sent first ' . $whom;
        apd_sql('DELETE FROM {p}throttle_hits');
        $reply = apc_note($ann, '<p>' . $words . '</p>', ['inReplyTo' => $object, 'to' => $to, 'cc' => $cc]);
        apc_create($ann, $reply);
        $id = (int)apc_reply_row($reply)['id'];
        bms_activitypub_moderate_remote_reply($id, 'approve', 1);
        $again = apc_update($ann, ['updated' => gmdate('Y-m-d\TH:i:s\Z')] + $reply);
        bts_check($again === '202 reply_update_unchanged' && apc_reply_row($reply)['moderation_state'] === 'approved', 'Sent again ' . $whom . ', it stays approved');
        apc_update($ann, ['to' => [APC_PUBLIC]] + $reply);
        bts_check(apc_reply_row($reply)['moderation_state'] === 'pending' && !str_contains(apc_comments($post), $words) && bms_activitypub_reply_changed_since_approval(apc_reply_row($reply)), 'Sent to the public then, it waits for approval again');
        bms_activitypub_moderate_remote_reply($id, 'approve', 1, $shown($reply)[1]);
        apc_update($ann, ['updated' => gmdate('Y-m-d\TH:i:s\Z'), 'to' => [APC_PUBLIC]] + $reply);
        bts_check(apc_reply_row($reply)['moderation_state'] === 'approved' && str_contains(apc_comments($post), $words), 'Approved again, it is public, and stays so');
        apc_update($ann, $reply);
        bts_check(apc_reply_row($reply)['moderation_state'] === 'approved' && !str_contains(apc_comments($post), $words), 'Made private, it is off the page, and nobody has to approve that');
    }
    // An earlier version kept whether a reply was public, and one whose receipt keeps nothing says nothing.
    foreach (['wasn\'t public' => [['id' => ''], 'pending'], 'isn\'t known' => [null, 'approved']] as $what => [$kept, $state]) {
        $old = apc_note($ann, '<p>From before: ' . $what . '</p>', ['inReplyTo' => $object, 'to' => [APC_ACTOR], 'cc' => []]);
        apc_create($ann, $old);
        $row = apc_reply_row($old);
        apd_sql('UPDATE {p}activitypub_inbox_receipts SET activity_json = ? WHERE id = ?', [json_encode(['id' => $row['last_activity_uri'], 'type' => 'Create', 'actor' => $ann] + ($kept !== null ? ['object' => ['id' => $old['id']]] : [])), $row['last_receipt_id']]);
        bms_activitypub_moderate_remote_reply((int)$row['id'], 'approve', 1);
        apc_update($ann, ['to' => [APC_PUBLIC]] + $old);
        bts_check(apc_reply_row($old)['moderation_state'] === $state, 'An earlier version\'s approved reply of which it ' . $what . ', sent to the public: ' . $state);
    }

    // What a reply's receipt keeps doesn't change when it is read again.
    foreach ([$warned, $private, apc_note($ann, 'x', ['to' => [$ann . '/followers', APC_ACTOR]]), apc_note($ann, 'x', ['to' => ['https://a.example/1', 'https://a.example/2', 'https://a.example/3'], 'cc' => []])] as $note) {
        $kept = bms_activitypub_receipt_kept_activity(['id' => $note['id'] . '/activity', 'type' => 'Create', 'actor' => $ann, 'object' => $note]);
        bts_check(bms_activitypub_receipt_kept_activity($kept) === $kept && bms_activitypub_note_visibility($kept['object']) === bms_activitypub_note_visibility($note) && count($kept['object']['to'] ?? []) <= 2, 'A receipt keeps whom a note was for (' . bms_activitypub_note_visibility($note) . '), with two addresses at most');
    }
});

bts_section('A note whose id isn\'t an address is refused', static function () use ($ann): void {
    apd_sql('DELETE FROM {p}throttle_hits');
    $said = [];
    set_error_handler(static function (int $level, string $message) use (&$said): bool {
        $said[] = $message;
        return true;
    });
    $answers = [];
    foreach ([['https://masto.example/1'], ['id' => 'x'], null, 7] as $id) {
        foreach (['Create', 'Update'] as $type) {
            $answers[] = substr(apd_receive($ann, ['type' => $type, 'object' => ['id' => $id] + apc_note($ann, '<p>x</p>')]), 0, 3);
        }
    }
    restore_error_handler();
    bts_check(array_unique($answers) === ['400'] && $said === [], 'A list, an object, nothing and a number: HTTP 400, and no PHP warning (' . bts_show([$answers, $said]) . ')');
});

bts_section('A note that isn\'t public says so and can\'t be boosted', static function () use ($ann, $annId): void {
    $cases = [
        'public' => [['to' => [APC_PUBLIC]], ''],
        'unlisted' => [['to' => [$ann . '/followers'], 'cc' => ['as:Public']], ''],
        'followers' => [['to' => [$ann . '/followers'], 'cc' => [APC_ACTOR]], 'Sent to followers only'],
        'only the owner' => [['to' => [APC_ACTOR], 'cc' => []], 'Private: sent only to you'],
        'the owner and someone else' => [['to' => [APC_ACTOR, 'https://b.example/bo'], 'cc' => []], 'Private: not sent to the public'],
    ];
    foreach ($cases as $what => [$addresses, $label]) {
        $note = apc_note($ann, '<p>For ' . $what . '</p>', $addresses);
        apc_create($ann, $note);
        $row = apc_following($note);
        $html = apc_following_page([$row]);
        // Above the box to answer it, that the answer is public (Work 87).
        $notice = ['followers' => 'This note was sent to followers only.', 'only the owner' => 'This note was sent only to you.', 'the owner and someone else' => 'This note wasn’t sent to the public.'][$what] ?? '';
        $answer = bms_render_public_theme_template('following', ['items' => [$row], 'site_name' => 'Test', 'title' => 'Conversation', 'csrf' => 'token', 'conversation' => true, 'conversation_found' => true, 'conversation_object_uri' => $note['id'], 'reply_composer_html' => '<form>BOX</form>']);
        bts_check($notice === '' ? str_contains($answer, 'BOX') && !str_contains($answer, 'Your answer is a public post.') : preg_match('#<strong>' . preg_quote($notice, '#') . ' Your answer is a public post\.</strong></p></div>\s*<form>BOX#', $answer) === 1, 'Above the box to answer a note to ' . $what . ': ' . bts_show($notice));
        bts_check($row['visibility_label'] === $label && ($label === '' || str_contains($html, $label)) && str_contains($html, '>Boost</button>') === ($label === ''), 'A note to ' . $what . ': ' . bts_show($label) . ($label === '' ? ', with' : ', without') . ' Boost');
        $refused = '';
        try {
            bms_activitypub_owner_interact('Announce', $note['id'], $GLOBALS['apd_fetcher'], $GLOBALS['apd_resolver']);
        } catch (Throwable $e) {
            $refused = $e->getMessage();
        }
        bts_check($refused === ($label === '' ? '' : 'This post wasn\'t sent to the public, so it can\'t be boosted.'), 'The server ' . ($label === '' ? 'boosts it' : 'refuses a Boost of it') . ' (' . bts_show($refused) . ')');
    }
    bts_check((int)apd_sql("SELECT COUNT(*) AS n FROM {p}activitypub_owner_interactions WHERE interaction_type = 'Announce'")[0]['n'] === 2, 'Only the public ones were boosted');
    bts_check(apd_receive($ann, ['type' => 'Create', 'to' => [APC_ACTOR], 'object' => array_diff_key($bare = apc_note($ann, '<p>Bare</p>'), ['to' => 1, 'cc' => 1])]) === '202 remote_note_cached' && apc_following($bare)['visibility_label'] === 'Private: sent only to you', 'A note that names nobody is for whom its activity names');

    // One an earlier version cached: its server is asked.
    $old = apd_note($annId, 'masto.example', 'ann', '');
    $row = apc_following(['id' => $old]);
    bts_check($row['visibility_label'] === '' && $row['can_boost'], 'One an earlier version cached says nothing');
    foreach ([['https://x.example/y'], [APC_PUBLIC]] as $to) {
        $GLOBALS['apd_profiles'][$old] = ['id' => $old, 'type' => 'Note', 'attributedTo' => $ann, 'content' => 'Hi', 'to' => $to];
        apd_sql("UPDATE {p}activitypub_remote_objects SET metadata_json = '{}' WHERE object_uri = ?", [$old]);
        try {
            $boosted = bms_activitypub_owner_interact('Announce', $old, $GLOBALS['apd_fetcher'], $GLOBALS['apd_resolver'])['interaction']['state'] ?? '';
        } catch (Throwable $e) {
            $boosted = 'refused';
        }
        bts_check($boosted === ($to === [APC_PUBLIC] ? 'active' : 'refused'), 'A Boost of it asks its server, which says that it is ' . ($to === [APC_PUBLIC] ? 'public' : 'not'));
    }
});

bts_section('Following: sensitive pictures, answers to others, and a note that can\'t be cleaned again', static function () use ($ann): void {
    $sensitive = apc_note($ann, '<p>Marked as sensitive</p>', ['sensitive' => true, 'attachment' => [APC_PICTURE]]);
    apc_create($ann, $sensitive);
    $html = apc_following_page([apc_following($sensitive)]);
    bts_check(preg_match('#<details class="following-sensitive"><summary>[^<]+</summary>\s*<div class="following-media.*?cat\.jpg.*?</details>#s', $html) === 1 && strpos($html, 'Marked as sensitive</p>') < strpos($html, '<details'), 'A sensitive picture waits for a press, and the text doesn\'t');
    foreach (['https://social.example/users/zed/statuses/9' => 'a post on social.example', $ann . '/statuses/1' => 'their own post'] as $parent => $label) {
        $answer = apc_note($ann, '<p>Yes, exactly!</p>', ['inReplyTo' => $parent]);
        apc_create($ann, $answer);
        bts_check(str_contains(apc_following_page([apc_following($answer)]), 'In reply to <a href="' . $parent . '" rel="nofollow noopener noreferrer">' . $label . '</a>'), 'An answer says that it is one: ' . $label);
    }
    $answer = apc_note($ann, '<p>To an object</p>', ['inReplyTo' => ['id' => 'https://social.example/9', 'type' => 'Note']]);
    apc_create($ann, $answer);
    bts_check(apc_following($answer)['in_reply_to'] === 'https://social.example/9', 'also when it names it as an object');
    $odd = apc_note($ann, '<p></p><script>x</script>');
    bts_expect(apc_create($ann, $odd) === '202 remote_note_cached', 'A note that cleans to nothing is taken');
    $large = apc_note($ann, '<p>Large</p>');
    apc_create($ann, $large);
    apd_sql('UPDATE {p}activitypub_remote_objects SET content_html = ?, content_text = ? WHERE object_uri = ?', [str_repeat('&quot;', 20000), 'All <quotes>', $large['id']]);
    bts_check(apc_following($odd)['content_html'] === '<p>x</p>', 'It is shown as its text (' . bts_show(apc_following($odd)['content_html']) . ')');
    bts_check(apc_following($large)['content_html'] === '<p>All &lt;quotes&gt;</p>', 'So is one an earlier version kept that is too large to clean again');
    bts_check(count(bms_activitypub_following_conversation($odd['id'])) === 1, 'Its conversation opens');
});

bts_section('The account says how follows are taken, and how many it follows', static function (): void {
    foreach (['manual' => true, 'automatic' => false] as $policy => $waits) {
        apx_setting('activitypub_follow_policy', $policy);
        bts_check((bms_activitypub_current_actor_document()['manuallyApprovesFollowers'] ?? null) === $waits, 'With ' . $policy . ' approval: ' . bts_show($waits));
    }
    bts_check(function_exists('bms_activitypub_following_count_document') && array_diff_key(bms_activitypub_following_count_document(3), ['@context' => 1]) === ['id' => 'https://example.test/activitypub/following', 'type' => 'OrderedCollection', 'totalItems' => 3], 'The Following collection has the number and no account');
});

bts_finish('ActivityPub content test');
