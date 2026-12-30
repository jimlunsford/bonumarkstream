<?php
/**
 * The Location card, the Add Media tiles and the Publish card: HTTP and
 * browser regression test (Work 85C).
 *
 * - A post keeps its own copy of its place. A new place gets the position of
 *   the moment it is saved, and "Show as" changes how one post shows it.
 *   A place without an ID, as from a Markdown file, stays until Remove.
 * - The Add a Place dialog's heading has the dialog's own style.
 * - The Add Media tiles have one layout in both editors, and the Publish card
 *   covers nothing as the page scrolls, at either width.
 *
 * BMS_EDITOR_PLACES_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit. The browser part needs
 * Chrome and the playwright-core module (NODE_PATH). Requires BMS_DB_HOST,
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

$source = (string)getenv('BMS_EDITOR_PLACES_TEST_SOURCE') ?: dirname(__DIR__);

bts_section('The Location card, the tiles and the Publish card', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $owner = bts_login($site);

    // A post at a place that has been renamed in Local Places since.
    $ids = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/places.php';
        $input = ['name' => 'Old Diner', 'category' => 'cafe', 'locality' => 'Columbus', 'region' => 'Indiana', 'latitude' => '39.2', 'longitude' => '-85.9', 'default_display_mode' => 'exact'];
        $place = bms_place_save($input);
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        bms_upsert_database_content(['slug' => 'at-the-diner', 'title' => 'At the diner', 'description' => '', 'body' => 'Pie.', 'date' => '2026-01-01', 'stream_created_at' => '2026-01-01 08:00:00'] + bms_place_snapshot_fields($place), 'published', 'at-the-diner.md', $owner);
        $post = (int)$pdo->query('SELECT id FROM `' . $prefix . "posts` WHERE slug = 'at-the-diner'")->fetchColumn();
        bms_upsert_database_content(['slug' => 'refused-at-the-diner', 'title' => 'Refused at the diner', 'description' => '', 'body' => 'Coffee.', 'date' => '2026-01-01', 'stream_created_at' => '2026-01-01 09:00:00'] + bms_place_snapshot_fields($place), 'published', 'refused-at-the-diner.md', $owner);
        $refused = (int)$pdo->query('SELECT id FROM `' . $prefix . "posts` WHERE slug = 'refused-at-the-diner'")->fetchColumn();
        bms_place_save(['name' => 'New Flat', 'locality' => 'Seymour'] + $input, $place['id']);
        require_once __DIR__ . '/_bonumark_stream/app/pages.php';
        bms_upsert_database_content(['slug' => 'tiles-page', 'title' => 'Tiles', 'description' => '', 'body' => str_repeat("A line.\n\n", 40), 'date' => '2026-01-01'], 'pages/drafts', 'tiles-page.md', $owner);
        bms_upsert_database_content(['slug' => 'by-hand', 'title' => 'By hand', 'description' => '', 'body' => 'Flour.', 'date' => '2026-01-01', 'stream_created_at' => '2026-01-01 10:00:00', 'location_name' => 'Old Mill', 'location_locality' => 'Hope'], 'published', 'by-hand.md', $owner);
        bts_out(['hand' => (int)$pdo->query('SELECT id FROM `' . $prefix . "posts` WHERE slug = 'by-hand'")->fetchColumn(), 'post' => $post, 'refused' => $refused, 'place' => (int)$place['id'], 'page' => (int)$pdo->query('SELECT id FROM `' . $prefix . "posts` WHERE slug = 'tiles-page'")->fetchColumn()]);
        PHP);
    // The place is picked again in a form whose save is refused: the post
    // changed elsewhere after the form was opened.
    $url = '/admin/edit.php?id=' . (int)$ids['refused'];
    $open = static fn(string $address): array => bts_form_fields(bts_request($site, $address, $owner)['body'], 'name="body_markdown"');
    $older = $open($url);
    bts_request($site, $url, $owner, ['body_markdown' => 'Tea.'] + $open($url));
    $refused = bts_request($site, $url, $owner, ['location_place_picked' => '1', 'location_place_id' => (string)(int)$ids['place']] + $older);
    $back = (string)parse_url((string)$refused['location'], PHP_URL_PATH) . '?' . (string)parse_url((string)$refused['location'], PHP_URL_QUERY);
    $returned = $open($back);
    bts_request($site, $back, $owner, $returned);
    $after = (array)json_decode((string)bts_row($site, 'posts', 'id = ?', [(int)$ids['refused']])['content_front_matter'], true);
    bts_check(str_contains($back, 'typed=') && ($returned['location_place_picked'] ?? '') === '1' && ($after['location_name'] ?? '') === 'New Flat',
        'A place picked in a form whose save was refused is still picked when the form is sent again: ' . bts_show([$returned['location_place_picked'] ?? null, $after['location_name'] ?? null]));

    $image = imagecreatetruecolor(64, 40);
    ob_start();
    imagepng($image);
    $png = (string)ob_get_clean();
    $form = bts_request($site, '/admin/media-upload.php', $owner);
    bts_request($site, '/admin/media-upload.php', $owner, ['csrf_token' => bts_token($form['body']), 'alt_text' => 'A picture'], ['files' => ['media_file' => ['front-porch-evening-light-september.png', 'image/png', $png]]]);

    if (!bts_check(bts_node_module('playwright-core'), 'Node.js can load playwright-core (set NODE_PATH)')) {
        bts_site_stop($site);
        return;
    }
    $report = sys_get_temp_dir() . '/bms-editor-places-' . bin2hex(random_bytes(4));
    mkdir($report, 0700, true);
    $status = bts_command(['node', __DIR__ . '/editor-places-media-browser-test.cjs', bts_site($site)['base'], BTS_OWNER_PASSWORD, (string)(int)$ids['post'], (string)(int)$ids['page'], $report, (string)(int)$ids['hand']], $report . '/browser.log')['status'];
    $result = json_decode((string)@file_get_contents($report . '/results.json'), true) ?: [];
    if (!bts_check($status === 0 && $result !== [], 'Chrome ran the checks')) {
        fwrite(STDOUT, (string)@file_get_contents($report . '/browser.log'));
    }

    $places = bts_pdo()->query('SELECT name, latitude FROM `' . bts_site($site)['prefix'] . "places` WHERE name IN ('Cafe One', 'Museum Two') ORDER BY name")->fetchAll(PDO::FETCH_KEY_PAIR);
    bts_check(isset($places['Cafe One'], $places['Museum Two']) && round((float)$places['Cafe One'], 4) === 39.2014 && round((float)$places['Museum Two'], 4) === 40.5,
        'Each new place gets the position of the moment it is saved: ' . bts_show($places));
    bts_check(($result['picked_mode'] ?? '') === 'exact' && ($result['picked_shown'] ?? '') === 'Museum Two | Gary' && ($result['city_shown'] ?? '') === 'Gary | ',
        'A newly picked place starts with its own setting, and Show as changes what the composer shows: ' . bts_show([$result['picked_mode'] ?? null, $result['picked_shown'] ?? null, $result['city_shown'] ?? null]));
    $composed = (array)json_decode((string)(bts_row($site, 'posts', "content_body LIKE '%Composed at a place.%'")['content_front_matter'] ?? ''), true);
    bts_check(($composed['location_name'] ?? '') === 'Museum Two' && ($composed['location_display_mode'] ?? '') === 'city', 'The composed post shows its place as chosen there: ' . bts_show([$composed['location_name'] ?? null, $composed['location_display_mode'] ?? null]));
    bts_check(($result['copy_shown'] ?? '') === 'Old Diner | Columbus, Indiana' && ($result['copy_city_shown'] ?? '') === 'Columbus | Indiana',
        'The editor shows the post\'s own copy of its place, also as Show as changes it: ' . bts_show([$result['copy_shown'] ?? null, $result['copy_city_shown'] ?? null]));
    $saved = (array)json_decode((string)bts_row($site, 'posts', 'id = ?', [(int)$ids['post']])['content_front_matter'], true);
    bts_check(($saved['location_name'] ?? '') === 'Old Diner' && ($saved['location_display_mode'] ?? '') === 'city', 'Saved, the post keeps its copy and shows it the new way: ' . bts_show([$saved['location_name'] ?? null, $saved['location_display_mode'] ?? null]));
    bts_check_same([$result['hand'] ?? null, $result['hand_area'] ?? null, $result['hand_removed'] ?? null], [[['Old Mill | Hope', true], ['Old Mill | Hope', true], [' | ', false]], 'Hope | ', ' | '],
        'A place without an ID is shown by its name, with Remove, stays through a save, and goes with Remove:');
    bts_check(($result['change_value'] ?? null) === '', 'After Change the list has no place chosen, so choosing the post\'s own place again picks it (' . bts_show($result['change_value'] ?? null) . ')');
    bts_check(($result['heading'] ?? '') === '0px 0px 0px 0px', 'The Add a Place heading has no card heading line or margins (' . ($result['heading'] ?? 'none') . ')');
    $tile = ['grid', 'rgb(13, 13, 13)', 'rgb(255, 255, 255)', true, true];
    foreach (['post@1440', 'page@1440', 'post@390', 'page@390'] as $screen) {
        $of = $result['screens'][$screen] ?? [];
        bts_check(($of['tile'] ?? null) === $tile && ($of['found'] ?? -1) === 0, 'The Add Media tile has its picture above its name, in the Admin tokens, and Search still hides it (' . $screen . ': ' . bts_show($of['tile'] ?? null) . ')');
        bts_check(($of['covered']['position'] ?? '') === 'static' && ($of['covered']['under'] ?? -1) === 0, 'The Publish card scrolls with the page and covers no card (' . $screen . ': ' . bts_show($of['covered'] ?? null) . ')');
    }
    $violations = (array)($result['violations'] ?? []);
    bts_check($violations === [], 'Chrome reports no Content Security Policy violation' . ($violations === [] ? '' : ': ' . implode(' | ', array_slice($violations, 0, 3))));
    bts_remove_tree($report);
    bts_site_stop($site);
});

bts_finish('Editor places and media test');
