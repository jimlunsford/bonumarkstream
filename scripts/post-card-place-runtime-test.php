<?php
/**
 * A Stream Post's link card and place through its saves: HTTP regression
 * test (Work 81B).
 *
 * - A save in the full editor, and its preview, keep the card and the place
 *   of the post being edited, also while another post, published or
 *   scheduled, has its address, as after a draft is restored from Trash.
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

bts_finish('Post card and place HTTP regression test');
