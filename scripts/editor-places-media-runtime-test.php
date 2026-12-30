<?php
/**
 * The Location card, the Add Media tiles and the Publish card: HTTP and
 * browser regression test (Work 85C).
 *
 * - A post keeps its own copy of its place. A new place gets the position of
 *   the moment it is saved, and "Show as" changes how one post shows it.
 *   A place without an ID, as from a Markdown file, stays until Remove.
 * - Admin's Local Places lists, counts and searches every place, and the
 *   picker's search by name reaches those its list doesn't have.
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
    // More places than one list has.
    bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/places.php';
        $insert = $pdo->prepare('INSERT INTO `' . $prefix . "places` (name, category, area_label, locality, region, country, latitude, longitude, default_display_mode, created_at, updated_at) VALUES (?, ?, ?, ?, '', '', 10, 10, ?, NOW(), NOW())");
        for ($number = 1; $number <= 600; $number++) {
            $insert->execute([sprintf('Place %03d', $number), $number % 2 ? 'store' : 'park', $number % 3 ? '' : 'Riverside', 'Hope', $number % 5 ? 'exact' : 'city']);
        }
        for ($number = 1; $number <= 40; $number++) {
            $insert->execute([sprintf('Zulu %02d', $number), 'other', '', 'Hope', 'exact']);
        }
        $insert->execute(['Zulu Cafe', 'cafe', '', 'Hope', 'exact']);
        $insert->execute(['100% Pure', 'store', '', 'Tempe', 'exact']);
        bts_out(true);
        PHP);
    $total = (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . 'places`')->fetchColumn();
    /** What Local Places says and lists at $address: its count of all, its line above the list, the names, and its pages. */
    $directory = static function (string $address) use ($site, $owner): array {
        $html = bts_request($site, $address, $owner)['body'];
        preg_match_all('#<h2><a href="[^"]*place-edit\.php\?id=\d+">(.*?)</a></h2>#s', $html, $names);
        preg_match_all('#<a class="button-link secondary" rel="(prev|next)" href="([^"]*)"#', $html, $links);
        return ['saved' => preg_match('#<span>Saved places</span><strong>(\d+)</strong>#', $html, $m) === 1 ? (int)$m[1] : 0,
            'says' => preg_match('#<div class="places-list-summary">\s*<span>(.*?)</span>#s', $html, $m) === 1 ? $m[1] : '',
            'names' => array_map(static fn(string $name): string => html_entity_decode($name, ENT_QUOTES, 'UTF-8'), $names[1]), 'links' => array_map('html_entity_decode', array_combine($links[1], $links[2]))];
    };
    $first = $directory('/admin/places.php');
    $all = $first['names'];
    for ($page = $first, $pages = 1; isset($page['links']['next']) && $pages < 40; $pages++) {
        $page = $directory((string)$page['links']['next']);
        $all = array_merge($all, $page['names']);
    }
    bts_check($first['saved'] === $total && $first['says'] === 'Places 1 to 50 of ' . $total && count($all) === $total && count(array_unique($all)) === $total,
        'Local Places counts and lists every place, in pages (' . $first['saved'] . ' of ' . $total . ', ' . count($all) . ' listed on ' . $pages . ')');
    bts_check($all[0] === '100% Pure' && end($all) === 'Zulu Cafe' && !isset($page['links']['next'], $first['links']['prev']) && isset($page['links']['prev']), 'They go by name, from the first page to the last');
    $searches = [];
    foreach (['q=zulu+caf%C3%A9' => ['Zulu Cafe'], 'q=100%25' => ['100% Pure'], 'q=00_' => [], 'q=ZULU+07' => ['Zulu 07'], 'q=city+only&category=store' => 60, 'category=cafe' => 2, 'q=riverside&category=park' => 100, 'q=tempe' => ['100% Pure']] as $query => $expected) {
        $found = $directory('/admin/places.php?' . $query);
        $seen = is_array($expected) ? $found['names'] : (int)preg_replace('/^.* of /', '', $found['says']);
        $searches[$query] = $seen === $expected ? 'right' : $found['says'] . ' ' . bts_show($found['names']);
    }
    bts_check(array_unique(array_values($searches)) === ['right'], 'A search goes through every place, in each of its words, and a category too: ' . bts_show($searches));
    $second = $directory('/admin/places.php?q=riverside&page=2');
    bts_check(count($second['names']) === 50 && str_contains((string)($second['links']['prev'] ?? ''), 'q=riverside') && str_contains((string)($second['links']['next'] ?? ''), 'page=3'), 'The pages of a search keep it');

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
    foreach (['editor', 'composer'] as $where) {
        $seen = $result['found'][$where] ?? [];
        bts_check(($seen['listed'][0] ?? null) === 0 && preg_match('/^\d+ more places: search by name$/', (string)($seen['listed'][1] ?? '')) === 1 && ($seen['many'] ?? null) === [25, 'The first 25 of 41. Type more of the name to find the others.']
            && ($seen['stayed'] ?? false) && ($seen['shown'] ?? '') === 'Zulu Cafe | Hope' && ($seen['left'] ?? 1) === 0 && ($seen['wide'] ?? false), 'In the ' . $where . ' the search by name finds a place the list doesn\'t have, and picks it: ' . bts_show($seen));
    }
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
