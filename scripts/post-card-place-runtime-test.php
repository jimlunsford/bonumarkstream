<?php
/**
 * A Stream Post's link card and place through its saves: HTTP regression
 * test (Work 81B).
 *
 * - A save in the full editor, and its preview, keep the card and the place
 *   of the post being edited, also while another post, published or
 *   scheduled, has its address, as after a draft is restored from Trash.
 * - The card goes with its link: when a save takes the card's address out of
 *   the text, in the full editor, its preview or the Stream's Quick edit,
 *   the post has the card no longer. It stays when the link only moved, in
 *   whatever way it is written, and when its address was never in the text.
 *   A revision has it as it was, and Link Recovery leaves it alone.
 * - The full editor shows the card, with a way to remove it. A post the card
 *   was all of isn't left empty.
 * - A post keeps its own copy of its place until a place is picked again, and
 *   "Show as" changes how that copy shows. A place name keeps no hidden
 *   spaces (Work 85C). A place without an ID, as from a Markdown file written
 *   by hand, stays through every save until Remove takes it off.
 * - A form that is refused, as another save changed the post meanwhile, comes
 *   back with the place, by the name it had, and the card it was opened with.
 *
 * BMS_POST_CARD_TEST_SOURCE optionally selects the application tree to test,
 * for example a checkout of an earlier commit. Requires BMS_DB_HOST,
 * BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and BMS_DB_DANGER_RESET=1. Only
 * random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_POST_CARD_TEST_SOURCE') ?: dirname(__DIR__);

/** The composer's fields for a card of $url. */
function pc_card(string $url, string $title): array
{
    return ['link_preview_enabled' => '1', 'link_preview_url' => $url, 'link_preview_title' => $title, 'link_preview_description' => 'About ' . $title, 'link_preview_image' => '', 'link_preview_site_name' => 'Example'];
}

/** Send the composer's form; returns the new post's id. */
function pc_compose(string $site, array &$owner, array $fields, string $action = 'draft'): int
{
    $composer = bts_request($site, '/admin/stream-composer.php', $owner);
    $key = preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $composer['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
    $last = (int)(bts_row($site, 'posts', '1 = 1', [], 'id DESC')['id'] ?? 0);
    bts_request($site, '/admin/quick-post.php', $owner, $fields + ['csrf_token' => bts_token($composer['body']), 'composer_request_key' => $key, 'stream_submit_action' => $action, 'location_control_present' => '1']);
    $id = (int)(bts_row($site, 'posts', '1 = 1', [], 'id DESC')['id'] ?? 0);
    if ($id <= $last) {
        throw new RuntimeException('The composer saved no post.');
    }
    return $id;
}

/** The post as it is stored: its status, slug and text, the address and title of its card, and its place. */
function pc_post(string $site, int $id): array
{
    $row = bts_row($site, 'posts', 'id = ?', [$id]);
    $front = (array)json_decode((string)($row['content_front_matter'] ?? ''), true);
    return ['status' => (string)$row['status'], 'slug' => (string)$row['slug'], 'body' => trim((string)$row['content_body']), 'card' => (string)($front['link_preview_url'] ?? ''), 'card title' => (string)($front['link_preview_title'] ?? ''), 'place' => (string)($front['location_name'] ?? '')];
}

/** The full editor's form for the post, as it opens. */
function pc_form(string $site, array &$owner, int $id): array
{
    return bts_form_fields(bts_request($site, '/admin/edit.php?id=' . $id, $owner)['body'], 'name="stream_title"');
}

/** Save the post in the full editor with $changes; returns the notices after it. */
function pc_save(string $site, array &$owner, int $id, array $changes = []): string
{
    bts_request($site, '/admin/edit.php?id=' . $id, $owner, array_merge(pc_form($site, $owner, $id), $changes));
    preg_match_all('#<div class="(?:flash )?notice[^"]*"[^>]*>.*?</div>#s', bts_request($site, '/admin/edit.php?id=' . $id, $owner)['body'], $notices);
    return trim((string)preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(implode(' ', $notices[0])), ENT_QUOTES, 'UTF-8')));
}

/** The full editor's preview of the post with $changes. */
function pc_preview(string $site, array &$owner, int $id, array $changes = []): string
{
    return bts_request($site, '/admin/preview-current.php', $owner, array_merge(pc_form($site, $owner, $id), $changes))['body'];
}

/** Run an Admin action of the post, such as delete.php. */
function pc_act(string $site, array &$owner, string $script, array $fields): void
{
    bts_request($site, '/admin/' . $script, $owner, ['csrf_token' => bts_token(bts_request($site, '/admin/content.php', $owner)['body'])] + $fields);
}

/** A visitor's copy of the published post's page. */
function pc_visit(string $site, int $id): string
{
    $jar = [];
    return bts_request($site, '/stream/' . pc_post($site, $id)['slug'] . '/', $jar)['body'];
}

$site = bts_site_start(['source' => $source]);
$owner = bts_login($site);

bts_section('A post keeps its own card and place while another has its address', static function () use ($site, &$owner): void {
    $later = ['stream_scheduled_at' => gmdate('Y-m-d\TH:i', time() + 86400)];
    foreach (['schedule' => 'scheduled', 'publish' => 'published'] as $action => $status) {
        $place = static fn(string $name): int => (int)bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/places.php'; bts_out((int)bms_place_save(['name' => \$arguments['name'], 'category' => 'bar', 'locality' => 'Tempe', 'country' => 'United States', 'latitude' => \$arguments['name'][0] === 'H' ? '33.4255' : '34.4255', 'longitude' => '-111.94', 'default_display_mode' => 'exact'])['id']);", ['name' => $name]);
        $bar = $place('Harbor Bar ' . $status);
        $pier = $place('Pier ' . $status);
        $slug = 'harbor-' . $status;
        $id = pc_compose($site, $owner, ['stream_body' => 'The harbor.', 'stream_slug' => $slug, 'location_place_id' => (string)$bar, 'location_display_mode' => 'exact'] + pc_card('https://example.com/mine', 'My card'));
        pc_act($site, $owner, 'delete.php', ['post_id' => (string)$id, 'type' => 'draft']);
        $other = pc_compose($site, $owner, ['stream_body' => 'Not yet.', 'stream_slug' => $slug, 'location_place_id' => (string)$pier, 'location_display_mode' => 'exact'] + pc_card('https://example.com/theirs', 'Their card') + $later, $action);
        bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/places.php'; bms_place_delete((int)\$arguments['id']); bts_out(true);", ['id' => $bar]);
        pc_act($site, $owner, 'restore.php', ['trash_id' => (string)(bts_row($site, 'trash', 'post_id = ?', [$id])['id'] ?? 0)]);
        bts_expect(pc_post($site, $id)['status'] === 'draft' && pc_post($site, $id)['slug'] === $slug && pc_post($site, $other)['slug'] === $slug, 'A draft is restored beside a ' . $status . ' post that has taken its address');
        $preview = pc_preview($site, $owner, $id);
        bts_check(str_contains($preview, 'My card') && str_contains($preview, 'Harbor Bar') && !str_contains($preview, 'Their card') && !str_contains($preview, 'Pier'), 'The preview shows the draft\'s own card and place');
        pc_save($site, $owner, $id, ['stream_slug' => $slug . '-again']);
        $post = pc_post($site, $id);
        bts_check_same([$post['slug'], $post['card'], $post['card title'], $post['place']], [$slug . '-again', 'https://example.com/mine', 'My card', 'Harbor Bar ' . $status], 'Saved under another address, it has its own card, and its place, which is no longer in Local Places:');
        pc_save($site, $owner, $id, ['stream_submit_action' => 'publish']);
        $page = pc_visit($site, $id);
        bts_check(str_contains($page, 'My card') && !str_contains($page, 'Their card') && !str_contains($page, 'https://example.com/theirs'), 'So does its page once it is published');
        bts_check_same([pc_post($site, $other)['card'], pc_post($site, $other)['place']], ['https://example.com/theirs', 'Pier ' . $status], 'The other post is as it was:');
    }
    // One without a card gets none.
    $id = pc_compose($site, $owner, ['stream_body' => 'No card.', 'stream_slug' => 'harbor-none']);
    pc_act($site, $owner, 'delete.php', ['post_id' => (string)$id, 'type' => 'draft']);
    pc_compose($site, $owner, ['stream_body' => 'Not yet.', 'stream_slug' => 'harbor-none'] + pc_card('https://example.com/theirs', 'Their card') + $later, 'schedule');
    pc_act($site, $owner, 'restore.php', ['trash_id' => (string)(bts_row($site, 'trash', 'post_id = ?', [$id])['id'] ?? 0)]);
    pc_save($site, $owner, $id, ['stream_slug' => 'harbor-none-again']);
    bts_check_same([pc_post($site, $id)['slug'], pc_post($site, $id)['card']], ['harbor-none-again', ''], 'A draft without a card, saved the same way, has none:');
});

/** Save the published post with the Stream's Quick edit. Returns the answer. */
function pc_quick(string $site, array &$owner, int $id, string $body): array
{
    $card = bts_form_fields(bts_request($site, '/stream/' . pc_post($site, $id)['slug'] . '/', $owner)['body'], 'data-stream-quick-edit-hash');
    $response = bts_request($site, '/admin/stream-quick-edit.php', $owner, ['body' => $body] + $card, ['headers' => ['Accept: application/json']]);
    return ['status' => $response['status']] + (array)json_decode($response['body'], true);
}

const PC_URL = 'https://kowalskifirm.example/offer_letter/?a=1&b=2';

bts_section('The card goes with its link', static function () use ($site, &$owner): void {
    $card = pc_card(PC_URL, 'Kowalskifirm offer');
    $with = 'Reading this: ' . PC_URL . '.';
    $id = pc_compose($site, $owner, ['stream_body' => $with] + $card);
    bts_expect(pc_post($site, $id)['card'] === PC_URL, 'A draft has its link\'s card');
    pc_save($site, $owner, $id, ['body_markdown' => 'Reading more: ' . PC_URL]);
    bts_check_same(pc_post($site, $id)['card'], PC_URL, 'It stays while the link is in the text:');
    bts_check(!str_contains(pc_preview($site, $owner, $id, ['body_markdown' => 'Reading.']), 'Kowalskifirm offer') && str_contains(pc_preview($site, $owner, $id), 'Kowalskifirm offer'), 'With the link taken out, the preview has no card');
    pc_save($site, $owner, $id, ['body_markdown' => 'Reading.', 'stream_submit_action' => 'publish']);
    $page = pc_visit($site, $id);
    bts_check(pc_post($site, $id)['card'] === '' && pc_post($site, $id)['card title'] === '' && str_contains($page, 'Reading.') && stripos($page, 'kowalskifirm') === false, 'Saved without it and published, the post has none');
    $id = pc_compose($site, $owner, ['stream_body' => $with] + $card, 'publish');
    $revisions = (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . 'revisions` WHERE post_id = ' . $id)->fetchColumn();
    $answer = pc_quick($site, $owner, $id, 'Reading still: ' . PC_URL);
    bts_check_same([$answer['status'], $answer['link_preview'] ?? null, pc_post($site, $id)['card']], [200, true, PC_URL], 'The Stream\'s Quick edit keeps the card while the link is in the text:');
    $answer = pc_quick($site, $owner, $id, 'Reading.');
    bts_check_same([$answer['status'], $answer['link_preview'] ?? null, pc_post($site, $id)['card'], pc_post($site, $id)['body']], [200, false, '', 'Reading.'], 'And takes it off with the link, and says so to the open page:');
    bts_check(!str_contains(pc_visit($site, $id), 'Kowalskifirm offer') && !str_contains(pc_visit($site, $id), 'https://kowalskifirm.example'), 'The post\'s page has no card');
    $kept = bts_row($site, 'revisions', 'post_id = ?', [$id]);
    bts_check((int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . 'revisions` WHERE post_id = ' . $id)->fetchColumn() === $revisions + 2, 'Each of the two saves kept one revision');
    bts_request($site, '/admin/restore-revision.php', $owner, ['csrf_token' => bts_token(bts_request($site, '/admin/revisions.php?post_id=' . $id, $owner)['body']), 'revision_id' => (string)$kept['id'], 'restore_mode' => 'current']);
    bts_check_same([pc_post($site, $id)['card'], pc_post($site, $id)['card title']], [PC_URL, 'Kowalskifirm offer'], 'Restoring the revision from before brings it back:');
});

bts_section('The card stays when its link only moved, or was never in the text', static function () use ($site, &$owner): void {
    $card = pc_card(PC_URL, 'Kowalskifirm offer');
    $written = [
        'as it is, at the end' => 'Read it. ' . PC_URL,
        'as a Markdown link' => 'Read [their offer](' . PC_URL . ' "A title").',
        'as a link with entities' => 'Read [it](' . str_replace('&', '&amp;', PC_URL) . ').',
        'written out with entities' => 'Read ' . str_replace('&', '&#38;', PC_URL) . ' now.',
        'in angle brackets' => 'Read <' . PC_URL . '>.',
        'in bold' => 'Read **' . PC_URL . '** now.',
        'in italics' => 'Read _' . PC_URL . '_, now.',
        'in a quote and a list' => "> - " . PC_URL . "\n",
    ];
    foreach ($written as $way => $text) {
        $id = pc_compose($site, $owner, ['stream_body' => 'First ' . PC_URL . ' then.'] + $card, 'publish');
        pc_save($site, $owner, $id, ['body_markdown' => $text]);
        $kept = pc_post($site, $id)['card'];
        pc_quick($site, $owner, $id, 'Again: ' . PC_URL);
        bts_check_same([$kept, pc_post($site, $id)['card']], [PC_URL, PC_URL], 'With the link ' . $way . ', and then moved back,');
        pc_save($site, $owner, $id, ['body_markdown' => $text]);
        pc_quick($site, $owner, $id, 'Nothing.');
        bts_check_same(pc_post($site, $id)['card'], '', 'Taken out of a text that has it ' . $way . ', the card goes:');
    }
    $id = pc_compose($site, $owner, ['stream_body' => 'See ' . PC_URL . ' here.'] + $card);
    pc_save($site, $owner, $id, ['body_markdown' => 'See ' . PC_URL . '3 here.']);
    bts_check_same(pc_post($site, $id)['card'], '', 'A longer address is another one:');
    $id = pc_compose($site, $owner, ['stream_body' => 'A thought.'] + $card);
    pc_save($site, $owner, $id, ['body_markdown' => 'Another thought.', 'stream_submit_action' => 'publish']);
    pc_quick($site, $owner, $id, 'A third thought.');
    bts_check_same(pc_post($site, $id)['card'], PC_URL, 'A card whose address was never in the text stays:');
    $id = pc_compose($site, $owner, ['stream_body' => 'See ' . PC_URL] + $card, 'publish');
    bts_run($site, <<<'PHP'
        $page = bms_find_database_content_by_id((int)$arguments['id'], ['published']);
        bms_update_stream_post_body($page, 'See https://elsewhere.example/', ['exact' => true, 'source' => 'link_recovery']);
        bts_out(true);
        PHP, ['id' => $id]);
    bts_check_same([pc_post($site, $id)['body'], pc_post($site, $id)['card']], ['See https://elsewhere.example/', PC_URL], 'A write of the exact text, as Link Recovery makes it, leaves the card:');
});

bts_section('The full editor shows the card, and can remove it', static function () use ($site, &$owner): void {
    $card = pc_card(PC_URL, 'Kowalskifirm <offer>');
    $shown = static function (int $id) use ($site, &$owner): string {
        $html = bts_request($site, '/admin/edit.php?id=' . $id, $owner)['body'];
        return preg_match('#<section[^>]*data-editor-card="link-card".*?</section>#s', $html, $match) === 1 ? $match[0] : '';
    };
    $id = pc_compose($site, $owner, ['stream_body' => 'A thought.'] + $card);
    $html = $shown($id);
    $text = trim((string)preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8')));
    bts_check(str_starts_with($text, 'Link Card ' . pc_post($site, $id)['card title'] . ' ' . PC_URL . ' Remove this link card') && str_contains($html, 'name="link_preview_remove"'), 'It shows the card\'s title and address, and Remove this link card (' . $text . ')');
    pc_save($site, $owner, $id);
    bts_check_same(pc_post($site, $id)['card'], PC_URL, 'Left alone, the card stays:');
    bts_check(!str_contains(pc_preview($site, $owner, $id, ['link_preview_remove' => '1']), 'https://kowalskifirm.example'), 'The preview leaves it out once that is ticked');
    pc_save($site, $owner, $id, ['link_preview_remove' => '1']);
    bts_check_same([pc_post($site, $id)['card'], pc_post($site, $id)['body'], $shown($id)], ['', 'A thought.', ''], 'Saved, the post has no card, and the editor shows none:');
    // A post the card was all of.
    $id = pc_compose($site, $owner, ['stream_body' => PC_URL] + $card, 'publish');
    foreach (['its link taken out' => ['body_markdown' => ''], 'Remove this link card ticked' => ['body_markdown' => '', 'link_preview_remove' => '1']] as $way => $changes) {
        $notice = pc_save($site, $owner, $id, $changes);
        bts_check(str_contains($notice, 'Stream post cannot be empty.') && pc_post($site, $id)['body'] === PC_URL && pc_post($site, $id)['card'] === PC_URL, 'With ' . $way . ' and nothing else left, the save is refused, and the post is as it was (' . $notice . ')');
    }
    $answer = pc_quick($site, $owner, $id, '');
    bts_check_same([$answer['status'], $answer['message'] ?? '', pc_post($site, $id)['card']], [422, 'A Stream Post cannot be completely empty.', PC_URL], 'The Stream\'s Quick edit refuses it as well:');
    // One the card was all of from the start keeps it with no text.
    $id = pc_compose($site, $owner, ['stream_body' => 'A thought.'] + $card, 'publish');
    $answer = pc_quick($site, $owner, $id, '');
    bts_check_same([$answer['status'], pc_post($site, $id)['body'], pc_post($site, $id)['card']], [200, '', PC_URL], 'With a card whose address was never in the text, the text can go:');
});

bts_section('A post keeps its own copy of its place', static function () use ($site, &$owner): void {
    $place = static fn(array $fields, int $id = 0): int => (int)bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/places.php'; bts_out((int)bms_place_save(\$arguments['fields'], (int)\$arguments['id'])['id']);",
        ['id' => $id, 'fields' => $fields + ['name' => "Joe's Diner", 'category' => 'bar', 'locality' => 'Columbus', 'region' => 'Indiana', 'latitude' => '39.2', 'longitude' => '-85.9', 'default_display_mode' => 'exact']]);
    $at = static function (int $id) use ($site): array {
        $front = (array)json_decode((string)bts_row($site, 'posts', 'id = ?', [$id])['content_front_matter'], true);
        return [(string)($front['location_name'] ?? ''), (string)($front['location_locality'] ?? ''), (string)($front['location_display_mode'] ?? '')];
    };
    $joe = $place([]);
    $id = pc_compose($site, $owner, ['stream_body' => 'Good pei here.', 'location_place_id' => (string)$joe, 'location_display_mode' => 'exact'], 'publish');
    bts_check_same($at($id), ["Joe's Diner", 'Columbus', 'exact'], 'A new post takes a copy of its place:');
    $place(['name' => 'My New Flat', 'locality' => 'Seymour', 'default_display_mode' => 'city'], $joe);
    pc_save($site, $owner, $id, ['body_markdown' => 'Good pie here.']);
    bts_check_same($at($id), ["Joe's Diner", 'Columbus', 'exact'], 'The saved place renamed, a save of the post keeps its copy:');
    // A form opened before the upgrade says nothing of a pick.
    $form = pc_form($site, $owner, $id);
    unset($form['location_place_picked']);
    bts_request($site, '/admin/edit.php?id=' . $id, $owner, array_merge($form, ['body_markdown' => 'Good pie, again.']));
    bts_check_same($at($id), ["Joe's Diner", 'Columbus', 'exact'], 'So does a form without the pick field:');
    pc_save($site, $owner, $id, ['location_display_mode' => 'city']);
    $page = pc_visit($site, $id);
    bts_check($at($id) === ["Joe's Diner", 'Columbus', 'city'] && str_contains($page, 'Columbus') && !str_contains($page, 'Joe'), 'Show as "City only" changes how this post shows its copy (' . bts_show($at($id)) . ')');
    bts_check_same(bts_row($site, 'places', 'id = ?', [$joe])['default_display_mode'], 'city', 'The saved place is as it was:');
    pc_save($site, $owner, $id, ['location_place_picked' => '1', 'location_display_mode' => 'city']);
    bts_check_same($at($id), ['My New Flat', 'Seymour', 'city'], 'Picked again in the form, the post takes a new copy:');
    $editor = bts_request($site, '/admin/edit.php?id=' . $id, $owner)['body'];
    bts_check(preg_match('#<select name="location_display_mode"[^>]*>.*?<option value="city" selected>City only</option>#s', $editor) === 1 && str_contains($editor, 'data-place-name="My New Flat"'), 'The editor shows Show as, at the post\'s own setting, beside its place');

    // A place name keeps no hidden spaces at its ends, and an earlier name
    // with one can still be deleted.
    $rose = $place(['name' => "\u{200B}Rose Clinic\u{00A0}\u{200B}"]);
    bts_check_same(bts_row($site, 'places', 'id = ?', [$rose])['name'], 'Rose Clinic', 'A pasted name loses its hidden spaces:');
    bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . 'places` SET name = ? WHERE id = ?')->execute(['Rose Clinic ', $rose]);
    bts_request($site, '/admin/place-delete.php?id=' . $rose, $owner, ['csrf_token' => bts_token(bts_request($site, '/admin/place-delete.php?id=' . $rose, $owner)['body']), 'id' => (string)$rose, 'confirm_name' => 'Rose Clinic']);
    bts_check((int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . 'places` WHERE id = ' . $rose)->fetchColumn() === 0, 'Delete Place takes the name as it shows');
});

/** The place the post holds, each field of it that has something in it. */
function pc_place(string $site, int $id): array
{
    $front = (array)json_decode((string)(bts_row($site, 'posts', 'id = ?', [$id])['content_front_matter'] ?? ''), true);
    return array_filter(array_intersect_key($front, array_flip(['location_place_id', 'location_name', 'location_category', 'location_area', 'location_locality', 'location_region', 'location_country', 'location_display_mode'])), static fn(mixed $value): bool => trim((string)$value) !== '');
}

bts_section('A place without an ID stays', static function () use ($site, &$owner): void {
    /** A post as a Markdown file written by hand gives it: its place has a name and no ID. */
    $import = static fn(string $slug, string $place, string $status = 'published'): int => (int)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        $page = bms_parse_markdown_string("---\ntitle: By hand\nslug: {$arguments['slug']}\nstatus: {$arguments['status']}\ncontent_type: stream\ndate: 2026-12-01\nstream_created_at: 2026-12-01 10:00:00\n{$arguments['place']}\n---\n\nAt the mil.\n");
        bts_out(bms_upsert_database_content($page, $arguments['status'] === 'published' ? 'published' : 'drafts', $arguments['slug'] . '.md', $arguments['owner']));
        PHP, ['slug' => $slug, 'place' => $place, 'status' => $status, 'owner' => (int)bts_row($site, 'users', "username = 'owner'")['id']]);
    $mill = "location_name: Old Mill\nlocation_category: A mill\nlocation_locality: Hope\nlocation_region: Indiana";
    $id = $import('by-hand', $mill);
    $held = pc_place($site, $id);
    bts_expect(($held['location_name'] ?? '') === 'Old Mill' && !isset($held['location_place_id']), 'A Markdown file gives a post a place without an ID (' . bts_show($held) . ')');
    $editor = bts_request($site, '/admin/edit.php?id=' . $id, $owner)['body'];
    bts_check(preg_match('#<div class="local-places-selected is-selected"[^>]*data-place-name="Old Mill".*?<strong data-place-selected-primary>Old Mill</strong>.*?<button[^>]*data-place-remove>Remove</button>#s', $editor) === 1, 'The editor shows it by its name, with Remove');
    pc_save($site, $owner, $id, ['body_markdown' => 'At the mill.']);
    bts_check_same([pc_post($site, $id)['body'], pc_place($site, $id)], ['At the mill.', $held], 'A typo is put right, and the place is as it was:');
    bts_check(str_contains(pc_visit($site, $id), 'Old Mill') && str_contains(pc_preview($site, $owner, $id), 'Old Mill'), 'The post\'s page shows it, and so does the preview');
    // Every other way to save the post leaves it too.
    pc_quick($site, $owner, $id, 'At the mill again.');
    $quick = bts_form_fields(bts_request($site, '/admin/quick-edit.php?id=' . $id, $owner)['body'], 'name="stream_title"');
    bts_request($site, '/admin/quick-edit.php?id=' . $id, $owner, ['stream_title' => 'By hand, renamed', 'stream_status' => 'draft'] + $quick);
    bts_check_same([pc_post($site, $id)['status'], pc_post($site, $id)['body'], pc_place($site, $id)['location_name'] ?? ''], ['draft', 'At the mill again.', 'Old Mill'], 'Quick edit in the Stream and in Admin keep it:');
    pc_save($site, $owner, $id, ['location_display_mode' => 'city', 'stream_submit_action' => 'publish']);
    bts_check_same([pc_place($site, $id)['location_name'] ?? '', pc_place($site, $id)['location_display_mode'] ?? ''], ['Old Mill', 'city'], 'Show as changes how it shows, and no more:');
    // A form from before an upgrade says nothing of the place it was opened with.
    $form = pc_form($site, $owner, $id);
    unset($form['location_as_opened'], $form['link_card_as_opened']);
    bts_request($site, '/admin/edit.php?id=' . $id, $owner, ['body_markdown' => 'From an old form.'] + $form);
    bts_check_same([pc_post($site, $id)['body'], pc_place($site, $id)['location_name'] ?? ''], ['From an old form.', 'Old Mill'], 'A form opened before an upgrade keeps it as well:');
    pc_save($site, $owner, $id, ['location_place_id' => '']);
    bts_check_same(pc_place($site, $id), [], 'Removed, as the picker\'s Remove sends it, it is gone:');
    $place = (int)bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/places.php'; bts_out((int)bms_place_save(['name' => 'New Mill', 'category' => 'store', 'locality' => 'Hope', 'latitude' => '39.3', 'longitude' => '-85.7'])['id']);");
    $id = $import('by-hand-two', $mill, 'draft');
    pc_save($site, $owner, $id, ['location_place_id' => (string)$place, 'location_place_picked' => '1', 'location_display_mode' => 'exact']);
    bts_check_same([pc_place($site, $id)['location_name'], (int)pc_place($site, $id)['location_place_id']], ['New Mill', $place], 'Another place takes its place when it is picked:');
    // One that only has a town shows no name in the post. The editor still says what it is.
    $id = $import('by-hand-town', 'location_locality: Hope', 'draft');
    bts_check(str_contains(bts_request($site, '/admin/edit.php?id=' . $id, $owner)['body'], '<strong data-place-selected-primary>Hope</strong>'), 'A place that has a town and no name is shown by its town');
    pc_save($site, $owner, $id, ['body_markdown' => 'Still there.']);
    bts_check_same(pc_place($site, $id), ['location_locality' => 'Hope'], 'and stays through a save:');
    // The post changed elsewhere, so the save is refused and the form comes
    // back: with the place, or without it when it was removed there. Sent
    // again as it came back, the post has it so.
    $kept = [];
    foreach (['removed' => ['location_place_id' => ''], 'left alone' => []] as $what => $change) {
        $id = $import('by-hand-' . strtok($what, ' '), $mill);
        $open = pc_form($site, $owner, $id);
        pc_save($site, $owner, $id, ['body_markdown' => 'Changed elsewhere.']);
        $answer = bts_request($site, '/admin/edit.php?id=' . $id, $owner, $change + ['body_markdown' => 'Mine.'] + $open);
        $address = '/admin/edit.php?' . (string)parse_url($answer['location'], PHP_URL_QUERY);
        $back = bts_request($site, $address, $owner)['body'];
        bts_expect(str_contains($back, 'data-editor-changed'), 'The save of a post whose place was ' . $what . ' is refused, as it changed elsewhere');
        bts_request($site, $address, $owner, bts_form_fields($back, 'name="stream_title"'));
        $kept[$what] = [str_contains($back, 'data-place-name="Old Mill"'), pc_post($site, $id)['body'], pc_place($site, $id)['location_name'] ?? '', str_contains(pc_visit($site, $id), 'Old Mill')];
    }
    bts_check_same($kept, ['removed' => [false, 'Mine.', '', false], 'left alone' => [true, 'Mine.', 'Old Mill', true]], 'A refused form comes back without a place that was removed in it, and with one that was left alone, and the post is saved so:');
});

bts_section('A refused form comes back with the place and the card it was opened with', static function () use ($site, &$owner): void {
    $place = (int)bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/places.php'; bts_out((int)bms_place_save(['name' => 'Harbor Hall', 'category' => 'store', 'locality' => 'Hope', 'latitude' => '39.3', 'longitude' => '-85.7'])['id']);");
    /** Send $form over a newer version; returns the form that comes back, and its page. */
    $refused = static function (int $id, array $form) use ($site, &$owner): array {
        $answer = bts_request($site, '/admin/edit.php?id=' . $id, $owner, $form);
        $html = bts_request($site, '/admin/edit.php?' . (string)parse_url($answer['location'], PHP_URL_QUERY), $owner)['body'];
        return ['form' => bts_form_fields($html, 'name="stream_title"'), 'html' => $html, 'stopped' => str_contains($html, 'data-editor-changed'), 'address' => '/admin/edit.php?' . (string)parse_url($answer['location'], PHP_URL_QUERY)];
    };
    foreach (['taken off the post' => '', 'picked again' => (string)$place] as $what => $sent) {
        bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . 'places` SET name = ? WHERE id = ?')->execute(['Harbor Hall', $place]);
        $id = pc_compose($site, $owner, ['stream_body' => 'At the hall.', 'location_place_id' => (string)$place, 'location_display_mode' => 'exact'], 'publish');
        $open = pc_form($site, $owner, $id);
        bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . 'places` SET name = ? WHERE id = ?')->execute(['Harbor House', $place]);
        pc_save($site, $owner, $id, ['location_place_id' => $sent, 'location_place_picked' => $sent === '' ? '0' : '1', 'body_markdown' => 'Changed elsewhere.']);
        $back = $refused($id, ['body_markdown' => 'At the hall, mine.'] + $open);
        bts_check($back['stopped'] && str_contains($back['html'], 'data-place-name="Harbor Hall"') && !str_contains(preg_replace('#<select data-place-select>.*?</select>#s', '', $back['html']), 'Harbor House'), 'A place renamed and ' . $what . ' meanwhile comes back by the name it had');
        bts_request($site, $back['address'], $owner, $back['form']);
        bts_check_same([pc_post($site, $id)['body'], pc_place($site, $id)['location_name'] ?? ''], ['At the hall, mine.', 'Harbor Hall'], 'Sent again, the post has it so:');
    }

    $with = 'Reading ' . PC_URL . ' today.';
    $id = pc_compose($site, $owner, ['stream_body' => $with] + pc_card(PC_URL, 'Kowalskifirm offer'), 'publish');
    foreach ([['Reading today.', $with . ' Mine.', PC_URL, 'with the link in the text'], ['Reading today.', 'Nothing to read.', '', 'without the link']] as [$elsewhere, $mine, $card, $what]) {
        $open = pc_form($site, $owner, $id);
        pc_save($site, $owner, $id, ['body_markdown' => $elsewhere]);
        bts_expect(pc_post($site, $id)['card'] === '', 'Another save took the link out, and the card with it');
        $back = $refused($id, ['body_markdown' => $mine] + $open);
        bts_check($back['stopped'] && str_contains($back['html'], 'Kowalskifirm offer</p>') === ($card !== ''), 'The form that comes back ' . $what . ' ' . ($card !== '' ? 'shows the card' : 'shows none'));
        bts_request($site, $back['address'], $owner, $back['form']);
        bts_check_same([pc_post($site, $id)['body'], pc_post($site, $id)['card'], pc_post($site, $id)['card title']], [$mine, $card, $card !== '' ? 'Kowalskifirm offer' : ''], 'Sent again, the post has what the form showed:');
        pc_save($site, $owner, $id, ['body_markdown' => $with]);
        if (pc_post($site, $id)['card'] === '') {
            $id = pc_compose($site, $owner, ['stream_body' => $with] + pc_card(PC_URL, 'Kowalskifirm offer'), 'publish');
        }
    }
    // Removed on purpose in the form itself, it doesn't come back.
    $open = pc_form($site, $owner, $id);
    pc_save($site, $owner, $id, ['body_markdown' => 'Reading today.']);
    $back = $refused($id, ['body_markdown' => $with, 'link_preview_remove' => '1'] + $open);
    bts_check(preg_match('#name="link_preview_remove" value="1" checked#', $back['html']) === 1, 'Remove this link card stays ticked');
    bts_request($site, $back['address'], $owner, $back['form']);
    bts_check_same([pc_post($site, $id)['body'], pc_post($site, $id)['card']], [$with, ''], 'and the card stays away:');
});

bts_section('Compare and View name what else a restore would change', static function () use ($site, &$owner): void {
    $place = (int)bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/places.php'; bts_out((int)bms_place_save(['name' => 'Rose Clinic', 'category' => 'healthcare', 'locality' => 'Columbus', 'region' => 'Indiana', 'latitude' => '39.2', 'longitude' => '-85.9', 'default_display_mode' => 'exact'])['id']);");
    $id = pc_compose($site, $owner, ['stream_body' => 'Waiting.', 'stream_title' => 'Before', 'location_place_id' => (string)$place, 'location_display_mode' => 'exact'] + pc_card('https://example.com/clinic', 'Clinic card'), 'publish');
    pc_save($site, $owner, $id, ['location_display_mode' => 'city', 'stream_title' => 'After', 'link_preview_remove' => '1']);
    $revision = (string)bts_row($site, 'revisions', 'post_id = ?', [$id], 'id DESC')['id'];
    foreach (['Compare' => '/admin/compare-revision.php?id=' . $revision, 'View' => '/admin/revisions.php?post_id=' . $id . '&view=' . $revision] as $screen => $address) {
        $html = bts_request($site, $address, $owner)['body'];
        $panel = preg_match('#<section class="panel revision-changes-panel">.*?</section>#s', $html, $m) === 1 ? html_entity_decode(strip_tags(str_replace(['<br>', '</dt>', '</div>'], ' ', $m[0])), ENT_QUOTES, 'UTF-8') : '';
        bts_check(str_contains($panel, 'Title Now: After This revision: Before') && str_contains($panel, 'Link card Now: none This revision: Clinic card (https://example.com/clinic)')
            && str_contains($panel, 'Place Now: Columbus, Indiana This revision: Rose Clinic, Columbus, Indiana') && str_contains($panel, 'The place’s name, Rose Clinic, would be public again.')
            && strpos($html, 'revision-changes-panel') < strpos($html, $screen === 'Compare' ? 'revision-diff-panel' : 'revision-source-view'),
            $screen . ' names the title, card and place, and the name that would be public again, above the text (' . bts_show($panel) . ')');
    }
    // A revision that differs in none of them lists nothing.
    $id = pc_compose($site, $owner, ['stream_body' => 'One.', 'stream_title' => 'Same', 'stream_description' => 'Kept.', 'stream_seo_title' => 'Kept'], 'publish');
    pc_save($site, $owner, $id, ['body_markdown' => 'Two.']);
    $revision = (string)bts_row($site, 'revisions', 'post_id = ?', [$id], 'id DESC')['id'];
    bts_check(!str_contains(bts_request($site, '/admin/compare-revision.php?id=' . $revision, $owner)['body'], 'revision-changes-panel'), 'A revision that differs only in its text lists nothing else');
});

bts_finish('Post card and place HTTP regression test');
