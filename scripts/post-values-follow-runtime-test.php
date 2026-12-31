<?php
/**
 * A post's title, search title, description and address follow it: HTTP
 * regression test (Works 77A and 77B).
 *
 * A Stream Post saved with these fields blank gets them from its text, its
 * media or its place. Each save of the post in the full editor, the Stream's
 * Quick edit or Admin's Quick Edit makes each of them again, from the post
 * as it is being saved, while it is still what the site made:
 *
 * - A draft's first text, and the name of a place a check-in showed before
 *   it was set to City only, are in nothing a visitor, a feed reader, a
 *   search engine or a follower gets once the post is published. The posts
 *   are changed and published by each way the sections below name.
 * - A title, a search title, a description or a Slug the owner wrote stays
 *   letter for letter through every one of those saves, one changed in the
 *   form being saved included.
 * - The address follows only while the post was never public. A post that is
 *   out keeps its address, and so does one that was out and is back in
 *   Drafts. Where it names a place the post no longer shows, the full editor
 *   says so at Slug.
 * - So does one with a number at its end, such as hello-2, when hello is what
 *   the site makes from the text or the place, also once no post has hello
 *   any more. One made from an Internal title follows only while another post
 *   has, or had, the address without the number.
 * - One save is one write, one revision and one ActivityPub Update, and a
 *   second Quick edit from the same open page still saves.
 * - A title or a description an earlier version stored with a backslash
 *   before each quote counts as the site's, and so does the description of a
 *   photo that went out on another day than it was saved. Only the exact
 *   value does: one the owner made of it is the owner's. A draft made from a
 *   revision of such a post has them as a save makes them now.
 * - So do those v0.8.7 and earlier made by the day of a post that begins with
 *   an HTML tag, where an old export or a revision brings one back: with one
 *   of the post's own days, or the name the site gave a photo's file. Another
 *   day, any other words, and such a title typed since are the owner's
 *   (Work 91).
 * - They follow the text that Recovery puts back too, and an imported draft
 *   follows as one written here: the number an import gives an address that
 *   is taken is the site's.
 * - A photo posted without words is called "Media post from" its day, never by
 *   the name the site gave its file, wherever a visitor or Admin's lists show
 *   a title, and its address is stream-post with a number. A post that has
 *   that name from v0.8.11 or earlier reads the same, keeps it stored and
 *   keeps a public address until words are added, which it then follows. The
 *   name of another file, or any other words, are the owner's (Work 92).
 * - The composer, the full editor and Quick Edit say under the Internal title
 *   that the address is made from it while Slug is blank, and it is.
 * - No post gets /stream/page/ or /stream/stream/, the archive's addresses:
 *   one the site makes is numbered, one the owner types is refused with the
 *   reason, and a post that has one already keeps it (Work 78).
 *
 * BMS_POST_VALUES_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit. Requires BMS_DB_HOST,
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

$source = (string)getenv('BMS_POST_VALUES_TEST_SOURCE') ?: dirname(__DIR__);
const PV_FIRST = 'Thinking of leaving Kowalskifirm in March.';
const PV_MADE = ['title', 'seo_title', 'description', 'slug'];

/** Send the composer's form, with $photos new photos; returns the new post's id. */
function pv_compose(string $site, array &$owner, array $fields, string $action = 'draft', int $photos = 0): int
{
    static $shade = 0;
    $files = [];
    for ($number = 0; $number < $photos; $number++) {
        $image = imagecreatetruecolor(60, 40);
        imagefill($image, 0, 0, (int)imagecolorallocate($image, ++$shade % 256, 90, 160));
        ob_start();
        imagepng($image);
        $files["stream_media[{$number}]"] = ['pier-' . $shade . '.png', 'image/png', (string)ob_get_clean()];
    }
    $composer = bts_request($site, '/admin/stream-composer.php', $owner);
    $key = preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $composer['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
    $last = (int)(bts_row($site, 'posts', '1 = 1', [], 'id DESC')['id'] ?? 0);
    bts_request($site, '/admin/quick-post.php', $owner, $fields + ['csrf_token' => bts_token($composer['body']), 'composer_request_key' => $key, 'stream_submit_action' => $action, 'location_control_present' => '1'], ['files' => $files]);
    $id = (int)(bts_row($site, 'posts', '1 = 1', [], 'id DESC')['id'] ?? 0);
    if ($id <= $last) {
        throw new RuntimeException('The composer saved no post.');
    }
    return $id;
}

/** The post as it is stored: the four values, its text, its status and how its place shows. */
function pv_post(string $site, int $id): array
{
    $row = bts_row($site, 'posts', 'id = ?', [$id]);
    $front = (array)json_decode((string)($row['content_front_matter'] ?? ''), true);
    return ['title' => (string)$row['title'], 'seo_title' => (string)($front['seo_title'] ?? ''), 'description' => (string)$row['description'], 'slug' => (string)$row['slug'],
        'body' => trim((string)$row['content_body']), 'status' => (string)$row['status'], 'mode' => (string)($front['location_display_mode'] ?? ''), 'front' => $front];
}

/** The notices an Admin page shows. */
function pv_notices(string $html): string
{
    preg_match_all('#<div class="(?:flash )?notice[^"]*"[^>]*>.*?</div>#s', $html, $notices);
    return trim((string)preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(implode(' ', $notices[0])), ENT_QUOTES, 'UTF-8')));
}

/** The fields of an Admin form for the post, as the screen opens. */
function pv_form(string $site, array &$owner, string $screen, int $id): array
{
    return bts_form_fields(bts_request($site, '/admin/' . $screen . '.php?id=' . $id, $owner)['body'], 'name="stream_title"');
}

/**
 * Save the post in the full editor or Admin's Quick Edit ($screen) with
 * $changes; $form is one that was opened before. Where the post changed
 * since, the full editor comes back with what was sent (Work 85A), and is
 * saved again. Returns the notice.
 */
function pv_save(string $site, array &$owner, string $screen, int $id, array $changes = [], ?array $form = null): string
{
    $form ??= pv_form($site, $owner, $screen, $id);
    $answer = bts_request($site, '/admin/' . $screen . '.php?id=' . $id, $owner, array_merge($form, $changes));
    if (preg_match('/[?&]typed=[0-9a-f]+/', (string)$answer['location'], $typed) === 1) {
        $address = '/admin/' . $screen . '.php?id=' . $id . '&' . substr($typed[0], 1);
        $refused = bts_request($site, $address, $owner)['body'];
        if (!str_contains($refused, 'data-editor-changed')) {
            return pv_notices($refused);
        }
        bts_request($site, $address, $owner, bts_form_fields($refused, 'name="stream_title"'));
    }
    return pv_notices(bts_request($site, '/admin/' . $screen . '.php?id=' . $id, $owner)['body']);
}

/** Save the published post with the Stream's Quick edit; $hash is the one an earlier answer gave the open page. Returns the answer. */
function pv_quick(string $site, array &$owner, int $id, string $body, ?string $hash = null): array
{
    $card = bts_form_fields(bts_request($site, '/stream/' . pv_post($site, $id)['slug'] . '/', $owner)['body'], 'data-stream-quick-edit-hash');
    $response = bts_request($site, '/admin/stream-quick-edit.php', $owner, ['body' => $body] + ($hash !== null ? ['content_hash' => $hash] : []) + $card, ['headers' => ['Accept: application/json']]);
    return ['status' => $response['status']] + (array)json_decode($response['body'], true);
}

/** Publish the draft from Admin -> Content. */
function pv_publish(string $site, array &$owner, int $id): void
{
    $token = pv_form($site, $owner, 'edit', $id)['csrf_token'];
    bts_request($site, '/admin/publish.php', $owner, ['csrf_token' => $token, 'post_id' => (string)$id]);
}

/** Where $word shows, among everything a visitor, a feed reader, a search engine or a follower gets of the published post. */
function pv_shown(string $site, int $id, string $word): array
{
    $post = pv_post($site, $id);
    $jar = [];
    $found = $post['status'] === 'published' ? [] : ['the post is ' . $post['status']];
    foreach (['the page' => '/stream/' . $post['slug'] . '/', 'Home' => '/', 'the Stream' => '/stream/', 'the feed' => '/feed.xml', 'the Stream feed' => '/stream/feed.xml', 'the sitemap' => '/sitemap.xml',
        'the federated post' => '/activitypub/objects/' . $id, 'the outbox' => '/activitypub/outbox?page=1'] as $name => $path) {
        $response = bts_request($site, $path, $jar, null, str_starts_with($path, '/activitypub') ? ['headers' => ['Accept: application/activity+json']] : []);
        if ($response['status'] !== 200) {
            $found[] = $name . ' answers HTTP ' . $response['status'];
        } elseif (stripos($response['body'], $word) !== false) {
            $found[] = $name;
        }
    }
    $search = bts_request($site, '/search/?q=' . rawurlencode($word), $jar);
    if (str_contains($search['body'], '/stream/' . $post['slug'] . '/')) {
        $found[] = 'search';
    }
    return $found;
}

/** The revisions of the post, and the ActivityPub activities stored for it. */
function pv_counts(string $site, int $id): array
{
    $prefix = bts_site($site)['prefix'];
    $activities = bts_pdo()->prepare('SELECT payload_json FROM `' . $prefix . "activitypub_publication_events` WHERE post_id = ? AND payload_json IS NOT NULL ORDER BY id");
    $activities->execute([$id]);
    return ['revisions' => (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . $prefix . 'revisions` WHERE post_id = ' . $id)->fetchColumn(),
        'activities' => array_map(static fn(string $payload): string => (string)(json_decode($payload, true)['type'] ?? ''), $activities->fetchAll(PDO::FETCH_COLUMN))];
}

// ActivityPub answers only for an HTTPS site address.
$site = bts_site_start(['source' => $source, 'config' => ['base_url' => 'https://stream.example', 'activitypub_enabled' => '1', 'activitypub_paused' => '0', 'activitypub_delivery_suspended' => '0']]);
$owner = bts_login($site);
$place = (int)bts_run($site, <<<'PHP'
    require_once __DIR__ . '/_bonumark_stream/app/places.php';
    bts_out((int)bms_place_save(['name' => 'Kowalski Bar', 'category' => 'bar', 'area_label' => 'Old Town', 'locality' => 'Tempe', 'region' => 'Arizona', 'country' => 'United States', 'latitude' => '33.4255', 'longitude' => '-111.94', 'default_display_mode' => 'exact'])['id']);
    PHP);

bts_section('A draft\'s first text is in nothing public once its text has changed', static function () use ($site, &$owner): void {
    $ways = [
        'the full editor, then Publish' => static function (int $id) use ($site, &$owner): void {
            pv_save($site, $owner, 'edit', $id, ['body_markdown' => 'Thinking about spring.']);
            pv_publish($site, $owner, $id);
        },
        'the full editor\'s Post Now, in the save that changes it' => static function (int $id) use ($site, &$owner): void {
            pv_save($site, $owner, 'edit', $id, ['body_markdown' => 'Thinking about summer.', 'stream_submit_action' => 'publish']);
        },
        'the full editor, then Published in Quick Edit' => static function (int $id) use ($site, &$owner): void {
            pv_save($site, $owner, 'edit', $id, ['body_markdown' => 'Thinking about autumn.']);
            pv_save($site, $owner, 'quick-edit', $id, ['stream_status' => 'published']);
        },
        'the full editor while it is scheduled, then its time' => static function (int $id) use ($site, &$owner): void {
            pv_save($site, $owner, 'quick-edit', $id, ['stream_status' => 'scheduled', 'stream_scheduled_at' => gmdate('Y-m-d\TH:i', time() + 86400)]);
            pv_save($site, $owner, 'edit', $id, ['body_markdown' => 'Thinking about winter.']);
            bts_pdo()->exec('UPDATE `' . bts_site($site)['prefix'] . "posts` SET scheduled_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE id = {$id} AND status = 'scheduled'");
            bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/scheduler.php'; bts_out(bms_run_due_scheduled_posts());");
        },
    ];
    foreach ($ways as $way => $change) {
        $id = pv_compose($site, $owner, ['stream_body' => PV_FIRST]);
        $first = pv_post($site, $id);
        bts_expect(str_contains(strtolower(implode(' ', array_intersect_key($first, array_flip(PV_MADE)))), 'kowalskifirm') && $first['slug'] === 'thinking-of-leaving-kowalskifirm-in-march', 'A draft\'s blank fields are made from its first text');
        $change($id);
        $post = pv_post($site, $id);
        bts_check(pv_shown($site, $id, 'kowalskifirm') === [], 'Changed and published by ' . $way . ', its first text shows nowhere (' . (implode(', ', pv_shown($site, $id, 'kowalskifirm')) ?: 'nowhere') . ')');
        $text = rtrim($post['body'], '.');
        bts_check_same([$post['title'], $post['seo_title'], $post['description'], $post['slug']], [$text, $text, $post['body'], strtolower(str_replace(' ', '-', $text))], 'Its title, search title, description and address');
    }
});

bts_section('A post that is out: the title, search title and description follow each edit, and the address stays', static function () use ($site, &$owner): void {
    $id = pv_compose($site, $owner, ['stream_body' => 'Lunch with Zebulonian at noon.'], 'publish');
    $before = pv_counts($site, $id);
    $slug = pv_post($site, $id)['slug'];
    $answer = pv_quick($site, $owner, $id, 'Lunch at noon.');
    $post = pv_post($site, $id);
    bts_check_same([$answer['status'], $post['title'], $post['seo_title'], $post['description'], $post['slug']], [200, 'Lunch at noon', 'Lunch at noon', 'Lunch at noon.', $slug], 'After the Stream\'s Quick edit, the answer, the title, search title, description and address');
    $after = pv_counts($site, $id);
    bts_check_same([$after['revisions'] - $before['revisions'], $after['activities']], [1, ['Create', 'Update']], 'That save kept and sent');
    $fresh = bts_run($site, "bts_out(hash('sha256', (string)bms_find_database_content_by_id((int)\$arguments['id'], ['published'])['raw']));", ['id' => $id]);
    bts_check(($answer['content_hash'] ?? '') === $fresh, 'The answer names the post as it is stored now');
    $second = pv_quick($site, $owner, $id, 'Lunch at one.', (string)($answer['content_hash'] ?? ''));
    $post = pv_post($site, $id);
    bts_check_same([$second['status'], $post['title'], $post['description'], pv_counts($site, $id)['activities']], [200, 'Lunch at one', 'Lunch at one.', ['Create', 'Update', 'Update']], 'A second Quick edit from the same open page saves');
    $same = pv_quick($site, $owner, $id, 'Lunch at one.', (string)($second['content_hash'] ?? ''));
    bts_check_same([$same['status'], pv_counts($site, $id)['revisions'] - $before['revisions']], [200, 2], 'A Quick edit that changes nothing keeps no revision');
    $before = pv_counts($site, $id);
    pv_save($site, $owner, 'edit', $id, ['body_markdown' => 'Lunch at two.']);
    $post = pv_post($site, $id);
    $after = pv_counts($site, $id);
    bts_check_same([$post['title'], $post['seo_title'], $post['description'], $post['slug'], $after['revisions'] - $before['revisions'], count($after['activities']) - count($before['activities'])], ['Lunch at two', 'Lunch at two', 'Lunch at two.', $slug, 1, 1], 'After the full editor, the title, search title, description, address, revisions kept and activities sent');
    foreach (['the page\'s head' => '/stream/' . $slug . '/', 'the feed' => '/feed.xml'] as $name => $path) {
        $jar = [];
        $html = str_replace('/stream/' . $slug, '', bts_request($site, $path, $jar)['body']);
        bts_check(!str_contains($html, 'Zebulonian') && str_contains($html, 'Lunch at two'), 'In ' . $name . ', only the address still has the first words');
    }
});

bts_section('A check-in set to City only names its place nowhere', static function () use ($site, &$owner, $place): void {
    $checkIn = ['stream_body' => '', 'location_place_id' => (string)$place, 'location_display_mode' => 'exact'];
    foreach (['Publish' => null, 'Post Now' => 'publish'] as $way => $submit) {
        $id = pv_compose($site, $owner, $checkIn);
        bts_expect(pv_post($site, $id)['title'] === 'Checked in at Kowalski Bar' && str_starts_with(pv_post($site, $id)['slug'], 'checked-in-at-kowalski-bar'), 'A check-in is named after its place as it shows it');
        pv_save($site, $owner, 'edit', $id, ['location_display_mode' => 'city'] + ($submit !== null ? ['stream_submit_action' => $submit] : []));
        if ($submit === null) {
            pv_publish($site, $owner, $id);
        }
        $post = pv_post($site, $id);
        bts_check(pv_shown($site, $id, 'kowalski') === [], 'Set to City only and published by ' . $way . ', its place shows nowhere (' . (implode(', ', pv_shown($site, $id, 'kowalski')) ?: 'nowhere') . ')');
        bts_check(preg_match('/^checked-in-at-tempe(?:-\d+)?$/', $post['slug']) === 1 && $post['title'] === 'Checked in at Tempe' && $post['description'] === 'Checked in at Tempe.', 'It is named after the city (' . $post['title'] . ', ' . $post['slug'] . ')');
    }
    // As an earlier version left it: hidden after its first save, still named after the place.
    $hiddenEarlier = static function (string $status) use ($site, &$owner, $checkIn): int {
        $id = pv_compose($site, $owner, $checkIn, $status === 'published' ? 'publish' : 'draft');
        $front = pv_post($site, $id)['front'];
        $front['location_display_mode'] = 'city';
        bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . 'posts` SET content_front_matter = ? WHERE id = ?')->execute([json_encode($front, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $id]);
        return $id;
    };
    foreach (['the full editor' => 'edit', 'Quick Edit' => 'quick-edit'] as $name => $screen) {
        $id = $hiddenEarlier('draft');
        pv_save($site, $owner, $screen, $id);
        $post = pv_post($site, $id);
        bts_check(!str_contains(strtolower($post['title'] . $post['seo_title'] . $post['description'] . $post['slug'] . json_encode($post['front']['title'] ?? '')), 'kowalski'), 'A draft whose place was hidden earlier is put right by its next save in ' . $name . ' (' . $post['title'] . ', ' . $post['slug'] . ')');
    }
    $id = $hiddenEarlier('published');
    $slug = pv_post($site, $id)['slug'];
    pv_quick($site, $owner, $id, '');
    $post = pv_post($site, $id);
    bts_check_same([$post['title'], $post['seo_title'], $post['description'], $post['slug']], ['Checked in at Tempe', 'Checked in at Tempe', 'Checked in at Tempe.', $slug], 'One that is out is put right by a Quick edit in the Stream, all but its address');
    $editor = bts_request($site, '/admin/edit.php?id=' . $id, $owner)['body'];
    $note = html_entity_decode(strip_tags(preg_match('#<div[^>]*id="stream-slug-hidden-place".*?</div>#s', $editor, $match) === 1 ? $match[0] : ''), ENT_QUOTES, 'UTF-8');
    bts_check(str_contains($note, 'This address names “Kowalski Bar”.') && str_contains($note, 'is public') && str_contains($note, 'until you change Slug'), 'The full editor says at Slug that the address names the place, is public, and stays');
    pv_save($site, $owner, 'edit', $id, ['stream_slug' => 'an-evening-out', 'confirm_slug_change' => '1']);
    bts_check(pv_post($site, $id)['slug'] === 'an-evening-out' && !str_contains(bts_request($site, '/admin/edit.php?id=' . $id, $owner)['body'], 'stream-slug-hidden-place'), 'Once the owner has changed Slug, it says nothing');
    $id = pv_compose($site, $owner, $checkIn, 'publish');
    bts_check(!str_contains(bts_request($site, '/admin/edit.php?id=' . $id, $owner)['body'], 'stream-slug-hidden-place'), 'It says nothing about a place the post shows');
    pv_save($site, $owner, 'edit', $id, ['location_place_id' => '0', 'body_markdown' => 'A quiet evening.']);
    bts_check(str_contains(bts_request($site, '/admin/edit.php?id=' . $id, $owner)['body'], 'This address names “Kowalski Bar”.'), 'It says so too once the place is taken off the post');
});

bts_section('What the owner wrote stays letter for letter', static function () use ($site, &$owner, $place): void {
    $own = ['stream_title' => 'My own title: "A & B" \\ 100%', 'stream_seo_title' => 'My search title', 'stream_description' => 'My description, <kept> as it is.', 'stream_slug' => 'my-own-slug'];
    $stored = [$own['stream_title'], $own['stream_seo_title'], $own['stream_description'], $own['stream_slug']];
    $values = static fn(int $id): array => array_values(array_intersect_key(pv_post($site, $id), array_flip(PV_MADE)));
    $id = pv_compose($site, $owner, $own + ['stream_body' => PV_FIRST, 'location_place_id' => (string)$place, 'location_display_mode' => 'exact']);
    bts_expect($values($id) === $stored, 'A draft is saved with the owner\'s own title, search title, description and Slug');
    pv_save($site, $owner, 'edit', $id, ['body_markdown' => 'Another text.', 'location_display_mode' => 'city']);
    bts_check_same($values($id), $stored, 'After the full editor, with another text and City only,');
    pv_save($site, $owner, 'quick-edit', $id, ['stream_robots' => 'noindex,follow']);
    bts_check_same($values($id), $stored, 'After Quick Edit');
    pv_publish($site, $owner, $id);
    pv_quick($site, $owner, $id, 'A third text.');
    bts_check_same($values($id), $stored, 'After Publish and the Stream\'s Quick edit');
    pv_save($site, $owner, 'edit', $id, ['body_markdown' => 'A fourth text.']);
    bts_check_same($values($id), $stored, 'After the full editor once it is out');

    // Changed in the form being saved, with the text.
    foreach (['edit' => 'the full editor', 'quick-edit' => 'Quick Edit'] as $screen => $name) {
        $id = pv_compose($site, $owner, ['stream_body' => PV_FIRST]);
        $typed = array_replace($stored, [3 => 'my-own-slug-' . $screen]);
        pv_save($site, $owner, $screen, $id, array_combine(array_keys($own), $typed) + ($screen === 'edit' ? ['body_markdown' => 'Another text.'] : []));
        bts_check_same($values($id), $typed, 'Typed in ' . $name . ' over what the site made,');
        pv_save($site, $owner, 'edit', $id, ['body_markdown' => 'Yet another text.']);
        bts_check_same($values($id), $typed, 'And at the next save, with another text,');
    }
    // A title that begins as those of versions before v0.5.0 did, and an
    // address with a number at its end: words of the owner's stay, and the
    // site's own words with a number follow the text (the owner's call).
    $id = pv_compose($site, $owner, ['stream_body' => 'Kyoto notes.']);
    pv_save($site, $owner, 'edit', $id, ['stream_title' => 'Stream Post: my trip', 'stream_slug' => 'my-kyoto-notes-7']);
    pv_save($site, $owner, 'edit', $id, ['body_markdown' => 'Osaka notes.']);
    bts_check_same([pv_post($site, $id)['title'], pv_post($site, $id)['slug'], pv_post($site, $id)['description']], ['Stream Post: my trip', 'my-kyoto-notes-7', 'Osaka notes.'], 'A title that begins with Stream Post:, a Slug of the owner\'s that ends in a number, and the description');
    $id = pv_compose($site, $owner, ['stream_body' => 'Kyoto notes.']);
    pv_save($site, $owner, 'edit', $id, ['stream_slug' => 'kyoto-notes-7']);
    bts_expect(pv_post($site, $id)['slug'] === 'kyoto-notes-7', 'A Slug that is the site\'s own words and a number is saved as it is typed');
    pv_save($site, $owner, 'quick-edit', $id, ['stream_robots' => 'noindex,follow']);
    bts_check_same(pv_post($site, $id)['slug'], 'kyoto-notes-7', 'It stays while the text does:');
    pv_save($site, $owner, 'edit', $id, ['body_markdown' => 'Osaka notes.']);
    bts_check_same(pv_post($site, $id)['slug'], 'osaka-notes', 'It follows the text once that has changed:');
    // Typed on a draft that has its address: the address goes on from the text.
    $id = pv_compose($site, $owner, ['stream_body' => 'Gardens in April.']);
    pv_save($site, $owner, 'edit', $id, ['stream_title' => 'Zebulon biopsy call', 'body_markdown' => 'Gardens in May.']);
    bts_check_same([pv_post($site, $id)['title'], pv_post($site, $id)['slug']], ['Zebulon biopsy call', 'gardens-in-may'], 'An Internal title typed on a draft whose address came from its text, and the address');
    // One the address was made from: they go together.
    $id = pv_compose($site, $owner, ['stream_body' => 'A call today.', 'stream_title' => 'Zebulon biopsy call']);
    bts_expect(pv_post($site, $id)['slug'] === 'zebulon-biopsy-call', 'With Slug blank, a new post\'s address is made from its Internal title');
    pv_save($site, $owner, 'quick-edit', $id, ['stream_title' => 'Phone call']);
    bts_check_same(pv_post($site, $id)['slug'], 'phone-call', 'The address made from the Internal title, once the owner changes that title,');
    // One the editor filled in from the title, on a draft with no address of
    // its own yet. Its script makes small letters of every script, so an "İ"
    // leaves an "i".
    $id = pv_compose($site, $owner, ['stream_body' => 'A visit today.']);
    bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . 'posts` SET slug = ? WHERE id = ?')->execute(['untitled-20260101-101010', $id]);
    pv_save($site, $owner, 'edit', $id, ['stream_title' => 'İzmir Kowalskifirm', 'stream_slug' => 'i-zmir-kowalskifirm']);
    bts_expect(pv_post($site, $id)['slug'] === 'i-zmir-kowalskifirm', 'The editor fills Slug in from a title that begins with an İ');
    pv_save($site, $owner, 'edit', $id, ['stream_title' => 'Boats']);
    bts_check_same(pv_post($site, $id)['slug'], 'boats', 'That address, once the owner changes the title,');
});

bts_section('An address that is public, or was, never changes by itself', static function () use ($site, &$owner): void {
    // One that was out and is back in Drafts, by each way back.
    $back = [
        'Move to Drafts' => static function (int $id) use ($site, &$owner): void {
            bts_request($site, '/admin/unpublish.php', $owner, ['csrf_token' => pv_form($site, $owner, 'edit', $id)['csrf_token'], 'post_id' => (string)$id]);
        },
        'Quick Edit, scheduled for later, and its schedule canceled' => static function (int $id) use ($site, &$owner): void {
            pv_save($site, $owner, 'quick-edit', $id, ['stream_status' => 'scheduled', 'stream_scheduled_at' => gmdate('Y-m-d\TH:i', time() + 86400)]);
            pv_save($site, $owner, 'quick-edit', $id, ['stream_status' => 'draft']);
        },
    ];
    foreach ($back as $way => $move) {
        $id = pv_compose($site, $owner, ['stream_body' => 'Out for a while, ' . $way . '.'], 'publish');
        $slug = pv_post($site, $id)['slug'];
        $move($id);
        bts_expect(pv_post($site, $id)['status'] === 'draft', 'A post is back in Drafts by ' . $way);
        pv_save($site, $owner, 'edit', $id, ['body_markdown' => 'Another text altogether.']);
        bts_check_same([pv_post($site, $id)['title'], pv_post($site, $id)['slug']], ['Another text altogether', $slug], 'Its title and its address, once its text has changed,');
    }
    // An address an earlier version gave a post without text, which a new
    // post's form reads as blank.
    foreach (['quick-edit' => 'Quick Edit', 'edit' => 'the full editor'] as $screen => $name) {
        $id = pv_compose($site, $owner, ['stream_body' => 'An early post, ' . $name . '.'], 'publish');
        bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . 'posts` SET slug = ? WHERE id = ?')->execute(['stream-post-2026070' . strlen($screen) % 9, $id]);
        $slug = pv_post($site, $id)['slug'];
        $notice = pv_save($site, $owner, $screen, $id, ['stream_robots' => 'noindex,follow']);
        bts_check_same([pv_post($site, $id)['slug'], pv_post($site, $id)['front']['robots'] ?? ''], [$slug, 'noindex,follow'], 'A post at /stream/' . $slug . '/ saved in ' . $name . ': its address, and what was saved');
    }
    // A draft's own Slug and Post Now, in one save.
    $id = pv_compose($site, $owner, ['stream_body' => 'Named late.']);
    pv_save($site, $owner, 'edit', $id, ['stream_slug' => 'named-now', 'stream_submit_action' => 'publish']);
    bts_check_same([pv_post($site, $id)['status'], pv_post($site, $id)['slug']], ['published', 'named-now'], 'A draft given a Slug and posted in one save');
    $notice = pv_save($site, $owner, 'edit', $id, ['stream_slug' => 'named-again']);
    bts_check(pv_post($site, $id)['slug'] === 'named-now' && str_contains($notice, 'Confirm the live URL change'), 'Once it is out, another Slug waits for the owner to confirm it');
});

bts_section('An address the site numbered, and a form opened before another save', static function () use ($site, &$owner): void {
    $first = pv_compose($site, $owner, ['stream_body' => 'The Kowalskifirm offer.']);
    $second = pv_compose($site, $owner, ['stream_body' => 'The Kowalskifirm offer.']);
    bts_expect(pv_post($site, $second)['slug'] === 'the-kowalskifirm-offer-2', 'Two drafts begin the same: the second address gets a number');
    pv_save($site, $owner, 'edit', $first, ['body_markdown' => 'An offer.']);
    pv_save($site, $owner, 'edit', $second, ['body_markdown' => 'Another offer.']);
    bts_check_same([pv_post($site, $first)['slug'], pv_post($site, $second)['slug']], ['an-offer', 'another-offer'], 'Both follow, the numbered one also once the first is gone:');

    // Two windows: the second save comes from a form that still holds what
    // the site made from the first text.
    $id = pv_compose($site, $owner, ['stream_body' => PV_FIRST]);
    $open = pv_form($site, $owner, 'edit', $id);
    pv_save($site, $owner, 'edit', $id, ['body_markdown' => 'From the other window.']);
    pv_save($site, $owner, 'edit', $id, ['body_markdown' => 'From this window.'], $open);
    $post = pv_post($site, $id);
    bts_check_same([$post['title'], $post['seo_title'], $post['description'], $post['slug']], ['From this window', 'From this window', 'From this window.', 'from-this-window'], 'Saved from a form opened before another save');
    // Restore Over Current puts the first text back: the address goes back
    // with it, and the owner's own stays.
    $restore = static function (int $id, string $text, string $mode) use ($site, &$owner): void {
        $revision = (int)(bts_row($site, 'revisions', 'post_id = ? AND content_body LIKE ?', [$id, '%' . $text . '%'])['id'] ?? 0);
        bts_request($site, '/admin/restore-revision.php', $owner, ['csrf_token' => pv_form($site, $owner, 'edit', $id)['csrf_token'], 'revision_id' => (string)$revision, 'restore_mode' => $mode]);
    };
    $kept = pv_compose($site, $owner, ['stream_body' => 'Seen by nobody yet.']);
    pv_save($site, $owner, 'edit', $kept, ['body_markdown' => 'The Kowalskifirm notice.']);
    bts_expect(pv_post($site, $kept)['slug'] === 'the-kowalskifirm-notice', 'A draft\'s address follows its text');
    $restore($kept, 'Seen by nobody', 'current');
    bts_check_same([pv_post($site, $kept)['body'], pv_post($site, $kept)['title'], pv_post($site, $kept)['slug']], ['Seen by nobody yet.', 'Seen by nobody yet', 'seen-by-nobody-yet'], 'Restored over with its first text, its text, title and address');
    pv_save($site, $owner, 'edit', $kept, ['body_markdown' => 'A last text.', 'stream_slug' => 'typed-by-me']);
    $restore($kept, 'Seen by nobody', 'current');
    bts_check_same([pv_post($site, $kept)['body'], pv_post($site, $kept)['slug']], ['Seen by nobody yet.', 'typed-by-me'], 'Restored over once more, its text and the Slug the owner typed');

    // A revision of the first text, restored as a draft, and changed.
    pv_compose($site, $owner, ['stream_body' => PV_FIRST]);
    $restore($id, 'Kowalskifirm', 'draft');
    $draft = (int)(bts_row($site, 'posts', '1 = 1', [], 'id DESC')['id'] ?? 0);
    bts_expect(str_contains(pv_post($site, $draft)['slug'], 'kowalskifirm-in-march-revision-'), 'A revision restored as a draft gets an address marked as one');
    // A revision of that draft, restored as another, has two marks.
    pv_save($site, $owner, 'edit', $draft, ['stream_robots' => 'noindex,follow']);
    $restore($draft, 'Kowalskifirm', 'draft');
    $twice = (int)(bts_row($site, 'posts', '1 = 1', [], 'id DESC')['id'] ?? 0);
    bts_expect($twice > $draft && preg_match('/kowalskifirm-in-march-revision-\d{8}-\d{6}-revision-\d{8}-\d{6}$/D', pv_post($site, $twice)['slug']) === 1, 'One of its own revisions restored so gets two marks (' . pv_post($site, $twice)['slug'] . ')');
    pv_save($site, $owner, 'edit', $twice, ['body_markdown' => 'A text restored twice.']);
    bts_check_same(pv_post($site, $twice)['slug'], 'a-text-restored-twice', 'Its address, once its text has changed,');
    pv_save($site, $owner, 'edit', $draft, ['body_markdown' => 'A restored text.']);
    bts_check_same(pv_post($site, $draft)['slug'], 'a-restored-text', 'And the first one\'s');
});

bts_section('An address the site numbered, once no post has it without the number', static function () use ($site, &$owner): void {
    $place = (int)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/places.php';
        bts_out((int)bms_place_save(['name' => 'Quillon Loft', 'category' => 'bar', 'area_label' => 'Old Town', 'locality' => 'Tempe', 'region' => 'Arizona', 'country' => 'United States', 'latitude' => '33.4256', 'longitude' => '-111.95', 'default_display_mode' => 'exact'])['id']);
        PHP);
    /** Delete the post for good, in Admin -> Content. */
    $delete = static function (int $id) use ($site, &$owner): void {
        $token = pv_form($site, $owner, 'edit', $id)['csrf_token'];
        bts_request($site, '/admin/delete.php', $owner, ['csrf_token' => $token, 'post_id' => (string)$id, 'type' => 'draft']);
        bts_request($site, '/admin/delete-permanent.php', $owner, ['csrf_token' => $token, 'trash_id' => (string)(bts_row($site, 'trash', 'post_id = ?', [$id])['id'] ?? 0)]);
        bts_expect(bts_row($site, 'posts', 'id = ?', [$id]) === [], 'The first draft is deleted for good');
    };
    $rename = static function (int $id) use ($site, &$owner): void {
        pv_save($site, $owner, 'quick-edit', $id, ['stream_slug' => 'renamed-' . $id]);
        bts_expect(pv_post($site, $id)['slug'] === 'renamed-' . $id, 'The first draft gets another Slug in Quick Edit');
    };
    foreach (['is deleted for good' => $delete, 'gets another Slug in Quick Edit' => $rename] as $way => $leave) {
        // The same draft, saved twice.
        [$first, $second] = [pv_compose($site, $owner, ['stream_body' => PV_FIRST]), pv_compose($site, $owner, ['stream_body' => PV_FIRST])];
        bts_expect(preg_match('/^thinking-of-leaving-kowalskifirm-in-march-\d+$/', pv_post($site, $second)['slug']) === 1, 'A draft saved twice: the second address gets a number (' . pv_post($site, $second)['slug'] . ')');
        $leave($first);
        pv_save($site, $owner, 'edit', $second, ['body_markdown' => 'Thinking about ' . ($way === 'is deleted for good' ? 'lunch' : 'dinner') . '.']);
        pv_publish($site, $owner, $second);
        bts_check(pv_shown($site, $second, 'kowalskifirm') === [], 'Once the first draft ' . $way . ', the second, changed and published, shows its first text nowhere (' . (implode(', ', pv_shown($site, $second, 'kowalskifirm')) ?: 'nowhere') . ')');
        bts_check_same(pv_post($site, $second)['slug'], $way === 'is deleted for good' ? 'thinking-about-lunch' : 'thinking-about-dinner', 'Its address');

        // Two check-ins at one place, the second set to City only.
        $checkIn = ['stream_body' => '', 'location_place_id' => (string)$place, 'location_display_mode' => 'exact'];
        [$first, $second] = [pv_compose($site, $owner, $checkIn), pv_compose($site, $owner, $checkIn)];
        bts_expect(preg_match('/^checked-in-at-quillon-loft-\d+$/', pv_post($site, $second)['slug']) === 1, 'Two check-ins at one place: the second address gets a number (' . pv_post($site, $second)['slug'] . ')');
        $leave($first);
        pv_save($site, $owner, 'edit', $second, ['location_display_mode' => 'city']);
        pv_publish($site, $owner, $second);
        bts_check(pv_shown($site, $second, 'quillon') === [] && preg_match('/^checked-in-at-tempe(?:-\d+)?$/', pv_post($site, $second)['slug']) === 1, 'Once the first check-in ' . $way . ', the second, set to City only and published, names its place nowhere (' . pv_post($site, $second)['slug'] . ')');
    }
    // As the thousandth post with the same words gets it.
    $id = pv_compose($site, $owner, ['stream_body' => 'Coffee at the Zebulon.']);
    bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . 'posts` SET slug = ? WHERE id = ?')->execute(['coffee-at-the-zebulon-1001', $id]);
    pv_save($site, $owner, 'edit', $id, ['body_markdown' => 'Coffee at home.']);
    bts_check_same(pv_post($site, $id)['slug'], 'coffee-at-home', 'An address that ends in 1001, once the text has changed');

    // One made from an Internal title keeps its rule.
    $titled = ['stream_body' => 'A call today.', 'stream_title' => 'Zebulon budget'];
    [$first, $second] = [pv_compose($site, $owner, $titled), pv_compose($site, $owner, $titled)];
    bts_expect(pv_post($site, $second)['slug'] === 'zebulon-budget-2', 'Two drafts with one Internal title: the second address gets a number');
    pv_save($site, $owner, 'quick-edit', $second, ['stream_title' => 'Phone budget']);
    bts_check_same(pv_post($site, $second)['slug'], 'phone-budget', 'It follows its title while the first draft has the address without the number:');
    [$first, $second] = [$first, pv_compose($site, $owner, $titled)];
    bts_expect(pv_post($site, $second)['slug'] === 'zebulon-budget-2', 'A third draft with that title');
    $rename($first);
    pv_save($site, $owner, 'quick-edit', $second, ['stream_title' => 'Paper budget']);
    bts_check_same(pv_post($site, $second)['slug'], 'zebulon-budget-2', 'Once no post has it, or had it, the number counts as the owner\'s, and the address stays:');
});

bts_section('What an earlier version made is the site\'s too', static function () use ($site, &$owner): void {
    // As that version stored it: $values over what the post has now.
    $store = static function (int $id, array $values) use ($site): void {
        $post = pv_post($site, $id);
        $values += array_intersect_key($post, array_flip(PV_MADE));
        $front = ['seo_title' => $values['seo_title'], 'title' => $values['title'], 'description' => $values['description'], 'slug' => $values['slug']] + $post['front'];
        bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . 'posts` SET title = ?, description = ?, slug = ?, markdown_path = ?, content_front_matter = ? WHERE id = ?')
            ->execute([$values['title'], $values['description'], $values['slug'], 'content/drafts/' . $values['slug'] . '.md', json_encode($front, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $id]);
    };
    $values = static fn(int $id): array => array_values(array_intersect_key(pv_post($site, $id), array_flip(PV_MADE)));

    // Through v0.8.5, with a backslash before each quote, once for each save.
    foreach (['saved once' => 'My boss said \\"leave Kowalskifirm\\" today', 'saved twice' => 'My boss said \\\\\\"leave Kowalskifirm\\\\\\" today'] as $saves => $title) {
        $id = pv_compose($site, $owner, ['stream_body' => 'My boss said "leave Kowalskifirm" today.']);
        $store($id, ['title' => $title, 'seo_title' => $title, 'description' => $title . '.']);
        $slug = pv_post($site, $id)['slug'];
        pv_save($site, $owner, 'quick-edit', $id, ['stream_robots' => 'noindex,follow']);
        bts_check_same($values($id), [$title, $title, $title . '.', $slug], 'Quoted, and ' . $saves . ' by v0.8.3, after a save with the same text');
        pv_save($site, $owner, 'edit', $id, ['body_markdown' => 'Thinking, ' . $saves . '.']);
        bts_check_same($values($id), ['Thinking, ' . $saves, 'Thinking, ' . $saves, 'Thinking, ' . $saves . '.', 'thinking-' . str_replace(' ', '-', $saves)], 'And with another text');
    }
    // Such a version dropped a quote or an apostrophe at either end.
    foreach (['They call it "Kowalskifirm"' => ['They call it \\"Kowalskifirm\\', 'They call it \\"Kowalskifirm\\'], '\'Tis Kowalskifirm season.' => ['Tis Kowalskifirm season', 'Tis Kowalskifirm season.']] as $text => [$title, $description]) {
        $id = pv_compose($site, $owner, ['stream_body' => $text]);
        $store($id, ['title' => $title, 'seo_title' => $title, 'description' => $description]);
        pv_save($site, $owner, 'edit', $id, ['body_markdown' => 'We call it a day ' . $id . '.']);
        bts_check_same($values($id), ['We call it a day ' . $id, 'We call it a day ' . $id, 'We call it a day ' . $id . '.', 'we-call-it-a-day-' . $id], $text . ' as v0.8.3 stored it, with another text');
    }
    // Before Work 93, without the underscores inside words, which the page
    // shows. The address is made as it was.
    $text = 'Set max_input_vars to 5000 for Kowalskifirm.';
    $id = pv_compose($site, $owner, ['stream_body' => $text]);
    bts_check_same($values($id), ['Set max_input_vars to 5000 for Kowalskifirm', 'Set max_input_vars to 5000 for Kowalskifirm', $text, 'set-max-input-vars-to-5000-for-kowalskifirm'], 'What the site makes of ' . $text);
    // A post made while the site ran that version.
    $before = static fn(int $id) => bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . "posts` SET created_at = '2026-01-02 03:04:05' WHERE id = ?")->execute([$id]);
    $earlier = ['title' => 'Set max input vars to 5000 for Kowalskifirm', 'seo_title' => 'Set max input vars to 5000 for Kowalskifirm', 'description' => 'Set max input vars to 5000 for Kowalskifirm.'];
    foreach (['edit' => 'body_markdown', 'quick-edit' => 'body_markdown'] as $screen => $field) {
        $id = pv_compose($site, $owner, ['stream_body' => $text]);
        $store($id, $earlier);
        $before($id);
        $slug = pv_post($site, $id)['slug'];
        pv_save($site, $owner, $screen, $id, ['stream_robots' => 'noindex,follow']);
        bts_check_same($values($id), [...array_values($earlier), $slug], 'As v0.8.11 stored it, after a save in ' . $screen . ' with the same text');
        pv_save($site, $owner, $screen === 'edit' ? $screen : 'edit', $id, [$field => 'Then post_max_size, in ' . $screen . '.']);
        bts_check_same($values($id), ['Then post_max_size, in ' . $screen, 'Then post_max_size, in ' . $screen, 'Then post_max_size, in ' . $screen . '.', 'then-post-max-size-in-' . $screen], 'And with another text');
    }
    $id = pv_compose($site, $owner, ['stream_body' => $text], 'publish');
    $store($id, $earlier);
    $before($id);
    $slug = pv_post($site, $id)['slug'];
    pv_quick($site, $owner, $id, 'Then upload_max_filesize.');
    bts_check_same($values($id), ['Then upload_max_filesize', 'Then upload_max_filesize', 'Then upload_max_filesize.', $slug], 'So does one that is out, by the Stream\'s Quick edit, and its address stays');
    // In one made since, those words are the owner's.
    foreach (['title', 'seo_title', 'description'] as $number => $field) {
        $id = pv_compose($site, $owner, ['stream_body' => $text]);
        pv_save($site, $owner, 'edit', $id, ['stream_' . $field => $earlier[$field]]);
        $typed = pv_post($site, $id)[$field];
        pv_save($site, $owner, 'edit', $id, ['body_markdown' => 'Then post_max_size, number ' . $number . '.']);
        $made = array_replace(array_combine(PV_MADE, ['Then post_max_size, number ' . $number, 'Then post_max_size, number ' . $number, 'Then post_max_size, number ' . $number . '.', 'then-post-max-size-number-' . $number]), [$field => $earlier[$field]]);
        bts_check_same([$typed, $values($id)], [$earlier[$field], array_values($made)], 'A ' . $field . ' typed without the underscores in a post made since stays with another text, and the others follow:');
    }
    // A long word is cut between its parts, and an address is made as it was.
    $long = 'See https://en.wikipedia.org/wiki/List_of_lists_of_lists_and_other_lists_that_are_long_ones_too';
    $id = pv_compose($site, $owner, ['stream_body' => $long]);
    bts_check_same($values($id), ['See https://en.wikipedia.org/wiki/List_of_lists_of_lists_and_other…', 'See https://en.wikipedia.org/wiki/List_of_lists_of_lists_and_other…', $long, 'see-https-en-wikipedia-org-wiki-list-of-lists-of-lists-and-other-lists'], 'What the site makes of a long address with underscores');
    $id = pv_compose($site, $owner, ['stream_body' => $text, 'stream_title' => 'Set max input vars', 'stream_seo_title' => 'max input vars', 'stream_description' => 'About max input vars.']);
    $typed = $values($id);
    pv_save($site, $owner, 'edit', $id, ['body_markdown' => 'Another text.']);
    bts_check_same(array_slice($values($id), 0, 3), array_slice($typed, 0, 3), 'Any other words without underscores are the owner\'s, and stay');

    // A draft of such a site whose title the owner put right since: the two
    // others follow. In a post made since, one in that form is the owner's
    // beside others of theirs.
    foreach (['2026-07-01 09:00:00' => ['Thinking of June', 'Thinking of June', 'Thinking of June.'], '' => ['Thinking of June', 'He said \\"leave Kowalskifirm\\', 'He said \\"leave Kowalskifirm\\']] as $made => $then) {
        $id = pv_compose($site, $owner, ['stream_body' => 'He said "leave Kowalskifirm"']);
        $store($id, ['title' => 'He said "leave Kowalskifirm"', 'seo_title' => 'He said \\"leave Kowalskifirm\\', 'description' => 'He said \\"leave Kowalskifirm\\']);
        if ($made !== '') {
            bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . 'posts` SET created_at = ? WHERE id = ?')->execute([$made, $id]);
        }
        pv_save($site, $owner, 'edit', $id, ['body_markdown' => 'Thinking of June.']);
        bts_check_same(array_slice($values($id), 0, 3), $then, 'With its title put right, a draft ' . ($made !== '' ? 'made before the site left v0.8.3' : 'made since') . ', with another text');
    }
    // Such a draft, with a title of the owner's, brought back from a revision
    // as a new draft, which is dated now: by its post's age, or, once the
    // post is gone, by the revision's own.
    $quoted = 'He said "leave Kowalskifirm" twice.';
    $spelled = ['seo_title' => 'He said \\"leave Kowalskifirm\\" twice', 'description' => 'He said \\"leave Kowalskifirm\\" twice.'];
    $prefix = bts_site($site)['prefix'];
    foreach (['its post is there' => ['posts'], 'its post is gone' => ['revisions'], 'it was made since' => []] as $when => $old) {
        $id = pv_compose($site, $owner, ['stream_body' => $quoted, 'stream_title' => 'My notes, ' . $when]);
        $store($id, $spelled);
        pv_save($site, $owner, 'edit', $id, ['stream_title' => 'My later notes, ' . $when]);
        $revision = (int)bts_row($site, 'revisions', 'post_id = ?', [$id])['id'];
        if ($old === ['posts']) {
            bts_pdo()->exec("UPDATE `{$prefix}posts` SET created_at = '2026-07-01 09:00:00' WHERE id = {$id}");
        } elseif ($old === ['revisions']) {
            bts_pdo()->exec("UPDATE `{$prefix}revisions` SET created_at = '2026-07-01 09:00:00' WHERE id = {$revision}");
            bts_pdo()->exec("DELETE FROM `{$prefix}posts` WHERE id = {$id}");
        }
        bts_request($site, '/admin/restore-revision.php', $owner, ['csrf_token' => bts_token(bts_request($site, '/admin/content.php', $owner)['body']), 'revision_id' => (string)$revision, 'restore_mode' => 'draft']);
        $draft = (int)(bts_row($site, 'posts', '1 = 1', [], 'id DESC')['id'] ?? 0);
        bts_expect($draft !== $id && pv_post($site, $draft)['title'] === 'My notes, ' . $when, 'A revision restored as a draft, when ' . $when);
        $front = pv_post($site, $draft)['front'];
        bts_check_same([pv_post($site, $draft)['seo_title'], pv_post($site, $draft)['description'], $front['description'] ?? ''], $old === [] ? [$spelled['seo_title'], $spelled['description'], $spelled['description']] : ['He said "leave Kowalskifirm" twice', $quoted, $quoted], $old === [] ? 'Its search title and description are the owner\'s, letter for letter' : 'Its search title and description are stored as a save makes them now');
        pv_save($site, $owner, 'edit', $draft, ['body_markdown' => 'Thinking of July.']);
        $made = pv_post($site, $draft);
        bts_check_same([$made['title'], $made['seo_title'], $made['description']], array_merge(['My notes, ' . $when], $old === [] ? array_values($spelled) : ['Thinking of July', 'Thinking of July.']), 'With another text, its title, search title and description');
    }
    // The helpers of those versions read a "_" in code as a space, left out
    // what follows a "<" and kept the rest of a link's address with
    // parentheses, and each save added backslashes. Each found by saving such
    // a draft there.
    $tenth = 'He said "Kowalskifirm" ten times';
    for ($save = 1; $save <= 10; $save++) {
        $tenth = str_replace(['\\', '"'], ['\\\\', '\\"'], $tenth);
    }
    foreach ([
        'code' => ['He said "no" at Kowalskifirm because of `foo_bar` today.', 'He said \\"no\\" at Kowalskifirm because of foo bar today'],
        'a "<"' => ['He said "no" at Kowalskifirm <3 always.', 'He said \\"no\\" at Kowalskifirm'],
        'a link with parentheses' => ['He said "no" at [Kowalskifirm](https://example.com/Foo_(bar)) today.', 'He said \\"no\\" at Kowalskifirm) today'],
        'ten saves' => ['He said "Kowalskifirm" ten times.', $tenth],
    ] as $what => [$text, $stored]) {
        $id = pv_compose($site, $owner, ['stream_body' => $text, 'stream_title' => 'My notes on ' . $what]);
        $store($id, ['seo_title' => $stored, 'description' => $stored . ($what === 'a "<"' ? '' : '.')]);
        bts_pdo()->exec("UPDATE `{$prefix}posts` SET created_at = '2026-07-01 09:00:00' WHERE id = {$id}");
        pv_save($site, $owner, 'edit', $id, ['body_markdown' => 'Thinking of October.']);
        bts_check_same(array_slice($values($id), 1, 2), ['Thinking of October', 'Thinking of October.'], 'A quoted draft of v0.8.3 with ' . $what . ', with another text, its search title and description');
    }
    // One that v0.8.11 made a draft of, or that an earlier version brought
    // back from Trash: its row is new, and its document says when it was made.
    $id = pv_compose($site, $owner, ['stream_body' => $quoted, 'stream_title' => 'My oldest notes']);
    $store($id, $spelled);
    bts_pdo()->exec("UPDATE `{$prefix}posts` SET content_front_matter = JSON_SET(content_front_matter, '$.stream_created_at', '2026-07-01 09:00:00') WHERE id = {$id}");
    pv_save($site, $owner, 'edit', $id, ['body_markdown' => 'Thinking of September.']);
    bts_check_same(array_slice($values($id), 0, 3), ['My oldest notes', 'Thinking of September', 'Thinking of September.'], 'One written again by an earlier version, with another text, its title, search title and description');
    // A photo that went out by its schedule, two days after it was saved.
    $id = pv_compose($site, $owner, ['stream_body' => 'A caption.']);
    $front = pv_post($site, $id)['front'];
    bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . "posts` SET content_body = '', status = 'published', published_at = UTC_TIMESTAMP(), created_at = '2026-12-02 12:00:00', content_front_matter = ? WHERE id = ?")->execute([json_encode(['featured_media' => '/media/2026/12/harbor-dusk.jpg', 'media_gallery' => ['/media/2026/12/harbor-dusk.jpg']] + $front, JSON_UNESCAPED_SLASHES), $id]);
    $made = 'Media post from Disposable Test Site on December 2, 2026.';
    $store($id, ['title' => 'harbor dusk', 'seo_title' => 'harbor dusk', 'description' => $made, 'slug' => 'harbor-dusk']);
    pv_save($site, $owner, 'quick-edit', $id, ['stream_robots' => 'noindex,follow']);
    bts_check_same($values($id)[2], $made, 'A photo\'s description, made the day it was saved, after a save that changes nothing it is made from');
    pv_quick($site, $owner, $id, 'Sunrise over the harbor.');
    bts_check_same($values($id), ['Sunrise over the harbor', 'Sunrise over the harbor', 'Sunrise over the harbor.', 'harbor-dusk'], 'And once the photo has a caption');

    // What the owner made of such a value is the owner's.
    foreach ([
        'a short Slug the text begins with, before a tag' => [['stream_body' => 'Paris <3 always', 'stream_slug' => 'paris'], 'slug', 'paris'],
        'a title with its own backslashes' => [['stream_body' => 'Say "hi" to Bob.', 'stream_title' => 'Say \\"hi\\" to Bob'], 'title', 'Say \\"hi\\" to Bob'],
        'a title the text has after an apostrophe' => [['stream_body' => '\'Tis the season.', 'stream_title' => 'Tis the season'], 'title', 'Tis the season'],
        'such a title beside the owner\'s own search title and description' => [['stream_body' => '\'Tis a good year.', 'stream_title' => 'Tis a good year', 'stream_seo_title' => 'Good year', 'stream_description' => 'What a year.'], 'title', 'Tis a good year'],
    ] as $what => [$fields, $field, $typed]) {
        $id = pv_compose($site, $owner, $fields);
        bts_expect(pv_post($site, $id)[$field] === $typed, 'A draft has ' . $what);
        pv_save($site, $owner, 'edit', $id, ['body_markdown' => 'Another text for ' . $what . '.']);
        bts_check_same(pv_post($site, $id)[$field], $typed, 'With another text, ' . $what);
    }
    $id = pv_compose($site, $owner, ['stream_body' => 'A caption.']);
    bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . "posts` SET content_body = '', content_front_matter = ? WHERE id = ?")->execute([json_encode(['featured_media' => '/media/2026/12/lake.jpg', 'media_gallery' => ['/media/2026/12/lake.jpg']] + $front, JSON_UNESCAPED_SLASHES), $id]);
    pv_save($site, $owner, 'edit', $id, ['stream_description' => 'Media post from Lake Tahoe on July 4, 2026.']);
    pv_save($site, $owner, 'edit', $id, ['body_markdown' => 'Fireworks.']);
    bts_check_same($values($id)[2], 'Media post from Lake Tahoe on July 4, 2026.', 'With a caption, a photo\'s description the owner wrote over the site\'s');
});

bts_section('What Recovery puts back, the post follows', static function () use ($site, &$owner): void {
    $prefix = bts_site($site)['prefix'];
    // As an old editor left a numbered list, and the revision it was before, kept before the upgrade.
    foreach (['a draft' => 'draft', 'a post that is out' => 'publish'] as $what => $action) {
        $id = pv_compose($site, $owner, ['stream_body' => '1. Kowalskifirm is over, for ' . $what . '.'], $action);
        $slug = pv_post($site, $id)['slug'];
        bts_pdo()->prepare("INSERT INTO `{$prefix}revisions` (post_id, post_type, slug, title, status, original_filename, markdown_path, content_body, content_front_matter, content_source, content_hash, author_id, created_at) VALUES (?, 'stream', ?, 'x', ?, 'x.md', 'x', ?, '{}', 'database', 'x', 1, '2025-06-01 12:00:00')")
            ->execute([$id, $slug, $action === 'publish' ? 'published' : 'draft', "\n7. Kowalskifirm is over, for " . $what . ".\n"]);
        $form = '';
        foreach (preg_split('#(?=<form)#', bts_request($site, '/admin/editor-recovery.php', $owner)['body']) ?: [] as $part) {
            $form = $form === '' && str_contains($part, 'name="post_id" value="' . $id . '"') ? $part : $form;
        }
        bts_expect($form !== '', 'Recovery lists ' . $what . ' whose list was renumbered');
        bts_request($site, '/admin/editor-recovery.php', $owner, bts_form_fields($form, 'name="post_id"'));
        $post = pv_post($site, $id);
        $sentence = '7. Kowalskifirm is over, for ' . $what;
        bts_check_same([$post['body'], $post['title'], $post['seo_title'], $post['description'], $post['slug'], $post['front']['slug'] ?? ''], [$sentence . '.', $sentence, $sentence, $sentence . '.', $then = $action === 'publish' ? $slug : '7-kowalskifirm-is-over-for-a-draft', $then], 'Restored, its text, title, search title, description and address');
        bts_check_same((string)bts_row($site, 'posts', 'id = ?', [$id])['markdown_path'], 'content/' . ($action === 'publish' ? 'published' : 'drafts') . '/' . $then . '.md', 'Its record is named after its address');
        pv_save($site, $owner, 'edit', $id, ['body_markdown' => 'Nothing to add, for ' . $what . '.']);
        $post = pv_post($site, $id);
        bts_check_same([$post['title'], $post['description'], $post['slug']], ['Nothing to add, for ' . $what, 'Nothing to add, for ' . $what . '.', $action === 'publish' ? $slug : 'nothing-to-add-for-a-draft'], 'With another text, its title, description and address');
    }
});

/** The zip a Full export of $format, made by $version, is, with $drafts: entry => [front matter values, text]. */
function pv_export(int $format, array $drafts, string $version = '0.8.11'): string
{
    $file = bts_temp_file('export', '.zip');
    $zip = new ZipArchive();
    $zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('EXPORT.txt', "Bonumark Stream export\nType: full\nVersion: {$version}\n");
    $zip->addFromString('markdown/manifest.json', json_encode(['version' => 'x'] + ($format > 1 ? ['format_version' => $format] : []) + ['items' => []]));
    foreach ($drafts as $entry => [$values, $text]) {
        $front = '';
        foreach ($values + ['status' => 'draft', 'content_type' => str_contains($entry, 'pages/') ? 'page' : 'stream', 'date' => '2026-01-05'] as $key => $value) {
            $front .= $key . ': "' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . "\"\n";
        }
        $zip->addFromString('markdown/' . $entry, "---\n" . $front . "---\n\n" . $text . "\n");
    }
    $zip->close();
    return (string)file_get_contents($file);
}

/** Import $bytes as the owner does, with $options. Returns the new posts' ids by their slugs. */
function pv_import(string $site, array &$owner, string $name, string $bytes, array $options = []): array
{
    $posts = '`' . bts_site($site)['prefix'] . 'posts`';
    $last = (int)bts_pdo()->query('SELECT MAX(id) FROM ' . $posts)->fetchColumn();
    $token = bts_token(bts_request($site, '/admin/import.php', $owner)['body']);
    bts_request($site, '/admin/import.php', $owner, ['csrf_token' => $token, 'import_action' => 'preview', 'import_source' => 'upload'], ['files' => ['import_file' => [$name, 'application/octet-stream', $bytes]]]);
    $page = bts_request($site, '/admin/import.php', $owner)['body'];
    bts_request($site, '/admin/import.php', $owner, array_merge(bts_form_fields($page, 'name="preview_token"'), ['target_status' => 'draft', 'preserve_dates' => '1', 'range_start' => '1', 'batch_size' => '0'], $options));
    return bts_pdo()->query('SELECT slug, id FROM ' . $posts . ' WHERE id > ' . $last . ' ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
}

bts_section('An imported draft follows its text and its title too', static function () use ($site, &$owner): void {
    // As v0.8.5 and earlier stored one with an Internal title of the owner's.
    $quoted = 'He said "leave Kowalskifirm" thrice.';
    $draft = static fn(string $title, string $slug, string $made): array => [['title' => $title, 'slug' => $slug, 'stream_created_at' => $made, 'seo_title' => 'He said \\"leave Kowalskifirm\\" thrice', 'description' => 'He said \\"leave Kowalskifirm\\" thrice.'], $quoted];
    $soon = date('Y-m-d H:i:s');
    foreach ([
        'an export of v0.8.5, made after this site left that version' => [1, $soon, true],
        'a later export, of a draft made before' => [2, '2026-01-05 10:00:00', true],
        'the same, without its dates' => [2, '2026-01-05 10:00:00', true, ['preserve_dates' => '0']],
        'a later export, of a draft made since' => [2, $soon, false],
    ] as $what => $case) {
        [$format, $made, $follows] = $case;
        $slug = 'my-notes-' . substr(md5($what), 0, 6);
        $id = (int)(pv_import($site, $owner, 'full-export.zip', pv_export($format, ['posts/drafts/' . $slug . '.md' => $draft('My notes', $slug, $made)]), $case[3] ?? [])[$slug] ?? 0);
        bts_expect($id > 0 && pv_post($site, $id)['title'] === 'My notes', 'A draft from ' . $what);
        pv_save($site, $owner, 'edit', $id, ['body_markdown' => 'Thinking of August.']);
        $post = pv_post($site, $id);
        bts_check_same([$post['title'], $post['seo_title'], $post['description']], $follows ? ['My notes', 'Thinking of August', 'Thinking of August.'] : ['My notes', 'He said \\"leave Kowalskifirm\\" thrice', 'He said \\"leave Kowalskifirm\\" thrice.'], 'With another text, its search title and description ' . ($follows ? 'follow it' : 'are the owner\'s') . ':');
    }
    // What the helpers of v0.8.7 and earlier made of a text, without a quote:
    // in an export of a later version, and in a file by itself, it's the owner's.
    $code = ['Because of `foo_bar` at Kowalskifirm.', 'Because of foo bar at Kowalskifirm'];
    foreach (['0.8.3' => 1, '0.8.7' => 2, '0.8.11' => 2] as $version => $format) {
        $slug = 'my-code-' . str_replace('.', '', (string)$version);
        $front = ['slug' => $slug, 'stream_created_at' => '2026-01-05 10:00:00', 'description' => $code[1] . '.'];
        $ids = pv_import($site, $owner, 'full-export.zip', pv_export($format, [
            'posts/drafts/' . $slug . '.md' => [$front + ['title' => 'My code', 'seo_title' => $code[1]], $code[0]],
            'posts/drafts/' . $slug . '-own.md' => [['slug' => $slug . '-own', 'title' => 'Paris', 'seo_title' => 'Paris', 'description' => 'Paris'] + $front, 'Paris <3 always'],
            'pages/drafts/' . $slug . '-page.md' => [['slug' => $slug . '-page', 'title' => 'My code page'] + $front, $code[0]],
        ], (string)$version));
        $follows = $version !== '0.8.11';
        pv_save($site, $owner, 'edit', (int)$ids[$slug], ['body_markdown' => 'Thinking of winter.']);
        $post = pv_post($site, (int)$ids[$slug]);
        bts_check_same([$post['seo_title'], $post['description']], $follows ? ['Thinking of winter', 'Thinking of winter.'] : [$code[1], $code[1] . '.'], 'A draft from an export of v' . $version . ', whose text has code, with another text, its search title and description');
        bts_check_same(pv_post($site, (int)$ids[$slug . '-page'])['description'], $follows ? 'Because of foo_bar at Kowalskifirm.' : $code[1] . '.', 'Such a Page\'s description as it is imported');
        if (!$follows) {
            $post = pv_post($site, (int)$ids[$slug . '-own']);
            bts_check_same([$post['title'], $post['seo_title'], $post['description']], ['Paris', 'Paris', 'Paris'], 'A title, search title and description the owner typed as the text begins, before a "<"');
        }
    }
    // Published posts too (Work 93): a "<" cut what was made of the text. The
    // address stays, and so does what the owner typed.
    $town = 'I <3 this town & Kowalskifirm.';
    foreach (['0.8.3' => 1, '0.8.7' => 2, '0.8.11' => 2] as $version => $format) {
        $slug = 'town-' . str_replace('.', '', (string)$version);
        $front = ['status' => 'published', 'date' => '2026-01-05', 'stream_created_at' => '2026-01-05 10:00:00', 'published_at' => '2026-01-05T15:00:00Z', 'title' => 'I', 'seo_title' => 'I', 'description' => 'I'];
        $ids = pv_import($site, $owner, 'full-export.zip', pv_export($format, [
            'posts/published/' . $slug . '.md' => [['slug' => $slug] + $front, $town],
            'posts/published/' . $slug . '-own.md' => [['slug' => $slug . '-own', 'title' => 'My town', 'seo_title' => 'A town', 'description' => 'Where I live.'] + $front, $town],
            'pages/published/' . $slug . '-page.md' => [['slug' => $slug . '-page', 'title' => 'A Page of the town'] + $front, $town],
        ], (string)$version), ['target_status' => 'original']);
        $old = $version !== '0.8.11';
        $post = pv_post($site, (int)$ids[$slug]);
        bts_check_same([$post['status'], $post['slug'], $post['title'], $post['seo_title'], $post['description']], ['published', $slug, ...($old ? ['I <3 this town & Kowalskifirm', 'I <3 this town & Kowalskifirm', 'I <3 this town & Kowalskifirm.'] : ['I', 'I', 'I'])], 'A published post from an export of v' . $version . ', whose text has a "<",');
        $post = pv_post($site, (int)$ids[$slug . '-own']);
        bts_check_same([$post['title'], $post['seo_title'], $post['description']], ['My town', 'A town', 'Where I live.'], 'One with a title, search title and description of the owner\'s');
        bts_check_same([pv_post($site, (int)$ids[$slug . '-page'])['title'], pv_post($site, (int)$ids[$slug . '-page'])['description']], ['A Page of the town', $old ? 'I <3 this town & Kowalskifirm.' : 'I'], 'Such a Page');
    }

    $file = "---\ntitle: \"My file\"\nslug: \"my-file\"\nstatus: \"draft\"\nstream_created_at: \"2026-01-05 10:00:00\"\ndescription: \"He said \\\\\\\"leave Kowalskifirm\\\\\\\" thrice.\"\n---\n\n" . $quoted . "\n";
    $id = (int)(pv_import($site, $owner, 'my-file.md', $file, ['preserve_dates' => '0'])['my-file'] ?? 0);
    bts_expect($id > 0, 'A draft from a Markdown file of v0.8.5');
    pv_save($site, $owner, 'edit', $id, ['body_markdown' => 'Thinking of autumn.']);
    bts_check_same([pv_post($site, $id)['seo_title'], pv_post($site, $id)['description']], ['Thinking of autumn', 'Thinking of autumn.'], 'With another text, its search title and description');

    // Two drafts with the same words, imported three times over: the number
    // each new one gets is the site's.
    $twins = [];
    foreach (['' => 'one', '-2' => 'two'] as $number => $which) {
        $twins['posts/drafts/quit-kowalskifirm' . $number . '.md'] = [['title' => 'Quit Kowalskifirm', 'slug' => 'quit-kowalskifirm' . $number, 'seo_title' => '', 'description' => ''], 'Quit Kowalskifirm.'];
        $twins['pages/drafts/about-kowalskifirm' . $number . '.md'] = [['title' => 'About Kowalskifirm', 'slug' => 'about-kowalskifirm' . $number, 'description' => ''], 'A Page, number ' . $which . '.'];
        $twins['pages/drafts/plan-2027' . $number . '.md'] = [['title' => 'Plan', 'slug' => 'plan-2027' . $number, 'description' => ''], 'A Page with a year, number ' . $which . '.'];
    }
    $zip = pv_export(2, $twins);
    $made = [];
    for ($time = 1; $time <= 3; $time++) {
        $made[$time] = pv_import($site, $owner, 'full-export.zip', $zip, ['duplicate_policy' => 'rename']);
    }
    $slugs = array_map(static fn(array $ids): array => array_keys($ids), $made);
    array_walk($slugs, static function (array &$list): void { sort($list); });
    bts_check_same($slugs, [
        1 => ['about-kowalskifirm', 'about-kowalskifirm-2', 'plan-2027', 'plan-2027-2', 'quit-kowalskifirm', 'quit-kowalskifirm-2'],
        2 => ['about-kowalskifirm-3', 'about-kowalskifirm-4', 'plan-2027-2-2', 'plan-2027-3', 'quit-kowalskifirm-3', 'quit-kowalskifirm-4'],
        3 => ['about-kowalskifirm-5', 'about-kowalskifirm-6', 'plan-2027-2-3', 'plan-2027-4', 'quit-kowalskifirm-5', 'quit-kowalskifirm-6'],
    ], 'Two drafts, imported three times, get the next number each time');
    foreach (['about-kowalskifirm-6' => ['page-edit', 'page_title', 'name="page_title"'], 'quit-kowalskifirm-6' => ['edit', 'stream_title', 'name="stream_title"']] as $slug => [$screen, $field, $marker]) {
        $id = (int)($made[3][$slug] ?? 0);
        $form = bts_form_fields(bts_request($site, '/admin/' . $screen . '.php?id=' . $id, $owner)['body'], $marker);
        bts_request($site, '/admin/' . $screen . '.php?id=' . $id, $owner, array_merge($form, ['body_markdown' => 'New words for ' . $screen . '.', $field => 'New words for ' . $screen]));
        bts_check_same(pv_post($site, $id)['slug'], 'new-words-for-' . $screen, 'The address of /' . $slug . '/, once its title and text have changed,');
    }
});

bts_section('What v0.8.7 made of a post that begins with a tag follows its text', static function () use ($source): void {
    // It found no text there and named the post by its day. Migration 0045
    // makes those stored on the site right; an old export, or a revision,
    // brings one back afterwards. The posts went out on December 5 at 8:30
    // p.m. on the site's clock, which in UTC is the day after.
    $site = bts_site_start(['source' => $source, 'timezone' => 'America/Indiana/Indianapolis']);
    $owner = bts_login($site);
    $posts = '`' . bts_site($site)['prefix'] . 'posts`';
    $dated = static fn(string $day): array => ['title' => 'Media post from ' . date('M j, Y', strtotime($day)), 'seo_title' => 'Media post from ' . date('M j, Y', strtotime($day)), 'description' => 'Short-form stream post from Disposable Test Site on ' . date('F j, Y', strtotime($day)) . '.'];
    $values = static fn(int $id): array => array_values(array_intersect_key(pv_post($site, $id), ['title' => 1, 'seo_title' => 1, 'description' => 1]));
    // As it is stored: $made over what the save made, $front over its document.
    $store = static function (int $id, array $made, array $front = []) use ($site, $posts): void {
        $post = pv_post($site, $id);
        $front += $made + ['stream_created_at' => '2026-12-06 01:30:00', 'date' => '2026-12-05'] + $post['front'];
        bts_pdo()->prepare('UPDATE ' . $posts . " SET title = ?, description = ?, date_published = ?, created_at = '2026-12-06 01:30:00', published_at = '2026-12-06 01:30:00', content_front_matter = ? WHERE id = ?")
            ->execute([$made['title'] ?? $post['title'], $made['description'] ?? $post['description'], $front['date'], json_encode($front, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $id]);
    };
    /** Save the post as it is, and then with another text, in the full editor or the Stream's Quick edit. $follow: which of the three have to follow. */
    $check = static function (string $what, int $id, array $follow, bool $quick = false) use ($site, &$owner, $values): void {
        $before = pv_post($site, $id);
        $stored = $values($id);
        pv_save($site, $owner, 'edit', $id);
        bts_check_same([$values($id), pv_post($site, $id)['slug']], [$stored, $before['slug']], $what . ', saved as it is:');
        if ($quick) {
            pv_quick($site, $owner, $id, '<p>The ferry is late.</p>');
        } else {
            pv_save($site, $owner, 'edit', $id, ['body_markdown' => '<p>The ferry is late.</p>']);
        }
        $made = ['The ferry is late', 'The ferry is late', 'The ferry is late.'];
        bts_check_same($values($id), array_map(static fn(int $field): string => $follow[$field] ? $made[$field] : $stored[$field], [0, 1, 2]), 'With another text, its title, search title and description');
        if ($before['status'] === 'published') {
            bts_check_same(pv_post($site, $id)['slug'], $before['slug'], 'Its address');
        }
    };
    $all = [true, true, true];
    $none = [false, false, false];
    $tagged = static fn(string $word): string => '<p>The ' . $word . ' moved from the old blog.</p>' . "\n\nMore of it.";
    $photo = static fn(string $file): array => ['featured_media' => 'media/2026/12/' . $file, 'media_gallery' => ['media/2026/12/' . $file]];

    // What an export of v0.8.7 brings, with the day it went out only in its publication time.
    $export = static fn(string $slug, array $made): array => [$made + ['slug' => $slug, 'status' => 'published', 'date' => '2026-12-06', 'stream_created_at' => '2026-12-06 01:30:00', 'published_at' => '2026-12-06T01:30:00Z'], $tagged($slug)];
    $ids = pv_import($site, $owner, 'full-export.zip', pv_export(2, [
        'posts/published/harbor.md' => $export('harbor', $dated('2026-12-05')),
        'posts/published/pier.md' => $export('pier', ['title' => 'My own words'] + $dated('2026-12-05')),
        'posts/published/buoy.md' => $export('buoy', $dated('2026-12-02')),
    ], '0.8.7'), ['target_status' => 'original']);
    bts_expect(count($ids) === 3 && $values((int)$ids['harbor']) === array_values($dated('2026-12-05')) && pv_post($site, (int)$ids['harbor'])['status'] === 'published', 'An export of v0.8.7 brings three posts, each value as it is there');
    $check('One from an export of v0.8.7', (int)$ids['harbor'], $all, true);
    $check('One with a title of the owner\'s', (int)$ids['pier'], [false, true, true]);
    $check('One with another day in all three, which are the owner\'s', (int)$ids['buoy'], $none);
    // Its first revision holds them still.
    $revision = (int)(bts_row($site, 'revisions', 'post_id = ?', [(int)$ids['harbor']], 'id ASC')['id'] ?? 0);
    bts_request($site, '/admin/restore-revision.php', $owner, ['csrf_token' => pv_form($site, $owner, 'edit', (int)$ids['harbor'])['csrf_token'], 'revision_id' => (string)$revision, 'restore_mode' => 'draft']);
    $draft = (int)(bts_row($site, 'posts', '1 = 1', [], 'id DESC')['id'] ?? 0);
    bts_expect(!in_array($draft, array_map('intval', $ids), true) && str_contains(pv_post($site, $draft)['body'], 'The harbor moved'), 'Restore as Draft makes a draft of its first revision');
    $check('That draft', $draft, $all);

    foreach ([
        'One that went out in the evening' => [$tagged('crane'), $dated('2026-12-05'), [], $all],
        'One with the day it has in UTC' => [$tagged('crane'), $dated('2026-12-06'), [], $all],
        'One with a photo, named by the file the site made of it' => [$tagged('crane'), ['title' => 'bms 0123456789abcdef01234567', 'seo_title' => 'bms 0123456789abcdef01234567', 'description' => 'Media post from Disposable Test Site on December 5, 2026.'], $photo('bms-0123456789abcdef01234567.png'), $all],
        'One with a title the photo\'s own name also has' => [$tagged('crane'), ['title' => 'sunset', 'seo_title' => 'sunset', 'description' => 'Media post from Disposable Test Site on December 5, 2026.'], $photo('sunset.png'), [false, false, true]],
        'One whose search title was cleared, and made from the text, since' => [$tagged('crane'), array_diff_key($dated('2026-12-05'), ['seo_title' => 1]), [], $all],
        'One with a title of the owner\'s, beside a search title made from the text' => [$tagged('crane'), ['title' => 'My own words', 'description' => $dated('2026-12-05')['description']], [], [false, true, false]],
        'One with words of the owner\'s that begin the same' => [$tagged('crane'), ['title' => 'Media post from Dec 5', 'seo_title' => 'Media post from Dec 5, 2026!', 'description' => 'Short-form stream post from here on December 5, 2026.'], [], $none],
        'One with such a day over plain text, typed by the owner' => ["The crane moved.\n\n<p>More of it.</p>", $dated('2026-12-05'), [], $none],
        'One whose document holds no date that can be read' => [$tagged('crane'), $dated(date('Y-m-d')), ['stream_created_at' => 'soon', 'date' => '2026-12-05'], $none],
    ] as $what => [$text, $made, $front, $follow]) {
        $id = pv_compose($site, $owner, ['stream_body' => $text], 'publish');
        $store($id, $made, $front);
        $check($what, $id, $follow);
    }

    // The same words with the post's own day, typed in this version: beside a
    // search title and a description made from the text, no such version can
    // have made them.
    $own = [false, true, true];
    $today = static fn(int $id): string => (new DateTimeImmutable((string)bts_row($site, 'posts', 'id = ?', [$id])['created_at'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/Indiana/Indianapolis'))->format('Y-m-d');
    foreach (['publish' => 'A post', 'draft' => 'A draft'] as $action => $which) {
        $id = pv_compose($site, $owner, ['stream_body' => $tagged('barge')], $action);
        pv_save($site, $owner, 'edit', $id, ['stream_title' => $dated($today($id))['title']]);
        $check($which . ' made today, and named by its day by the owner', $id, $own, $action === 'publish');
    }
    $id = pv_compose($site, $owner, ['stream_body' => 'The barge moved.']);
    pv_save($site, $owner, 'edit', $id, ['stream_title' => $dated($today($id))['title'], 'stream_slug' => $slug = 'named-by-its-day']);
    pv_save($site, $owner, 'edit', $id, ['body_markdown' => $tagged('barge')]);
    $check('One named so over plain text, which begins with a tag since', $id, $own);
    bts_check_same(pv_post($site, $id)['slug'], $slug, 'Its Slug');
    $id = pv_compose($site, $owner, ['stream_body' => $tagged('barge')], 'publish');
    $store($id, ['title' => $dated('2026-12-05')['title']]);
    $check('One from before, right since the upgrade, and named so by the owner', $id, $own);
    $file = "---\ntitle: \"Media post from Dec 5, 2026\"\nslug: \"from-a-file\"\nstatus: \"draft\"\nstream_created_at: \"2026-12-05 20:30:00\"\n---\n\n" . $tagged('barge') . "\n";
    $check('One from a Markdown file with that title alone', (int)(pv_import($site, $owner, 'from-a-file.md', $file)['from-a-file'] ?? 0), $own);

    // From a site whose name has quotation marks, where v0.8.5 made it after
    // this one was installed: all three are of those versions.
    bts_run($site, "bms_set_setting('site_name', 'The \"Boat\" Blog'); bts_out(true);");
    // An export has the site's own times, as this site's clock is that one's.
    $day = new DateTimeImmutable('now', new DateTimeZone('America/Indiana/Indianapolis'));
    $id = (int)(pv_import($site, $owner, 'full-export.zip', pv_export(1, ['posts/published/quoted.md' => [['title' => 'Media post from ' . $day->format('M j, Y'), 'seo_title' => 'Media post from ' . $day->format('M j, Y'), 'description' => 'Short-form stream post from The \\"Boat\\" Blog on ' . $day->format('F j, Y') . '.', 'slug' => 'quoted', 'status' => 'published', 'date' => $day->format('Y-m-d'), 'stream_created_at' => $day->format('Y-m-d H:i:s')], $tagged('barge')]], '0.8.5'), ['target_status' => 'original'])['quoted'] ?? 0);
    bts_expect($id > 0 && pv_post($site, $id)['status'] === 'published', 'An export of v0.8.5 brings one with a backslash before each quotation mark');
    bts_check_same($values($id), ['The barge moved from the old blog', 'The barge moved from the old blog', 'The barge moved from the old blog. More of it.'], 'What it is called here, made right as an upgrade makes it');
    $check('That one', $id, $all);
    // One from before, with a title of the owner's.
    $id = pv_compose($site, $owner, ['stream_body' => $tagged('barge')], 'publish');
    $store($id, ['title' => 'My own words', 'seo_title' => $dated('2026-12-05')['seo_title'], 'description' => 'Short-form stream post from The \\"Boat\\" Blog on December 5, 2026.']);
    $check('One such with a title of the owner\'s', $id, $own);
    bts_site_stop($site);
});

/** What names the published post to a visitor: its page's title, its share card, the feed and the read API's title. */
function pv_names(string $site, int $id): array
{
    $jar = [];
    $post = pv_post($site, $id);
    $page = bts_request($site, '/stream/' . $post['slug'] . '/', $jar)['body'];
    preg_match('#<title>(.*?) \|#s', $page, $tab);
    preg_match('#og:title" content="([^"]*)#', $page, $card);
    preg_match('#<title>([^<]*)</title>\s*<link>[^<]*/stream/' . preg_quote($post['slug'], '#') . '/</link>#', bts_request($site, '/feed.xml', $jar)['body'], $feed);
    $api = bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/api.php'; \$s = bms_db()->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE id = ?'); \$s->execute([\$arguments['id']]); bts_out(bms_api_stream_post_read_payload(\$s->fetch())['title']);", ['id' => $id]);
    return array_values(array_unique([$tab[1] ?? 'no title', $card[1] ?? 'no card', $feed[1] ?? 'not in the feed', $api]));
}

/** The post as v0.8.11 stored a photo without words: called, and with $slug addressed, by its first file's name. Returns that name. */
function pv_named_by_file(string $site, int $id, bool $slug = true, array $values = []): string
{
    $row = bts_row($site, 'posts', 'id = ?', [$id]);
    $front = json_decode((string)$row['content_front_matter'], true);
    $file = pathinfo((string)$front['featured_media'], PATHINFO_FILENAME);
    $name = str_replace('-', ' ', $file);
    $front = array_replace($front, ['title' => $name, 'seo_title' => $name], $values, ['slug' => $slug ? $file : $row['slug']]);
    bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . 'posts` SET title = ?, slug = ?, markdown_path = REPLACE(markdown_path, ?, ?), content_front_matter = ? WHERE id = ?')
        ->execute([$front['title'], $front['slug'], $row['slug'] . '.md', $front['slug'] . '.md', json_encode($front, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $id]);
    return $name;
}

bts_section('A photo without words is called by its day, not by its file\'s name', static function () use ($site, &$owner): void {
    $day = static fn(int $id): string => 'Media post from ' . date('M j, Y', (int)strtotime(pv_post($site, $id)['front']['stream_created_at']));
    $first = pv_compose($site, $owner, ['stream_body' => ''], 'publish', 1);
    $second = pv_compose($site, $owner, ['stream_body' => ''], 'publish', 2);
    foreach ([$first => 'stream-post', $second => 'stream-post-2'] as $id => $slug) {
        $post = pv_post($site, $id);
        bts_check_same([$post['title'], $post['seo_title'], $post['slug'], pv_names($site, $id)], [$day($id), $day($id), $slug, [$day($id)]], 'A new one: its title, search title and address, and what a visitor reads');
    }

    // As v0.8.11 left them: one published, one draft.
    $out = pv_compose($site, $owner, ['stream_body' => ''], 'publish', 2);
    $name = pv_named_by_file($site, $out);
    $address = pv_post($site, $out)['slug'];
    bts_expect(preg_match('/^bms-[0-9a-f]{24}$/D', $address) === 1 && str_replace('-', ' ', $address) === $name, 'The post is called and addressed as v0.8.11 stored it');
    bts_check_same(pv_names($site, $out), [$day($out)], 'What a visitor reads of a post with such a title');
    bts_run($site, "\$pdo->prepare('INSERT INTO `' . \$prefix . 'comments` (post_id, post_slug, user_id, body, status, created_at, updated_at) SELECT id, slug, author_id, \\'Nice.\\', \\'approved\\', NOW(), NOW() FROM `' . \$prefix . 'posts` WHERE id = ?')->execute([\$arguments['id']]);", ['id' => $out]);
    foreach (['/admin/content.php?status=published' => 'Content', '/admin/comments.php' => 'Comments', '/account.php' => 'My stream posts', '/admin/quick-edit.php?id=' . $out => 'Quick Edit\'s heading'] as $path => $list) {
        $html = bts_request($site, $path, $owner)['body'];
        bts_check(!preg_match('#>\s*' . $name . '\s*<#', $html) && preg_match('#>\s*' . preg_quote($day($out), '#') . '\s*<#', $html) === 1, $list . ' names it so too');
    }
    $before = bts_row($site, 'posts', 'id = ?', [$out]);
    pv_save($site, $owner, 'edit', $out);
    pv_save($site, $owner, 'quick-edit', $out);
    $post = pv_post($site, $out);
    bts_check_same([$post['title'], $post['seo_title'], $post['slug'], $post['description']], [$name, $name, $address, (string)$before['description']], 'Saved untouched in the full editor and in Quick Edit, its stored title, search title, address and description');
    pv_quick($site, $owner, $out, 'The pier at dawn.');
    $post = pv_post($site, $out);
    bts_check_same([$post['title'], $post['seo_title'], $post['slug'], pv_names($site, $out)], ['The pier at dawn', 'The pier at dawn', $address, ['The pier at dawn']], 'With words added, its title, search title and address, and what a visitor reads');

    $draft = pv_compose($site, $owner, ['stream_body' => ''], 'draft', 1);
    $name = pv_named_by_file($site, $draft);
    pv_save($site, $owner, 'edit', $draft);
    bts_check_same(array_intersect_key(pv_post($site, $draft), ['title' => 1, 'slug' => 1]), ['title' => $name, 'slug' => str_replace(' ', '-', $name)], 'A draft with such a title, saved untouched');
    pv_save($site, $owner, 'edit', $draft, ['body_markdown' => 'The pier at noon.']);
    $post = pv_post($site, $draft);
    bts_check_same([$post['title'], $post['seo_title'], $post['slug']], ['The pier at noon', 'The pier at noon', 'the-pier-at-noon'], 'With words added, the draft\'s title, search title and address');

    // Such a draft whose photos change places first: its address names the
    // photo that was first, so it gives way with it. A public one stays.
    foreach (['draft' => 'the-pier-at-dusk', 'publish' => ''] as $action => $follows) {
        $id = pv_compose($site, $owner, ['stream_body' => ''], $action, 2);
        pv_named_by_file($site, $id);
        $address = pv_post($site, $id)['slug'];
        $form = pv_form($site, $owner, 'edit', $id);
        pv_save($site, $owner, 'edit', $id, ['featured_media' => $form['media_gallery[]'], 'media_gallery[]' => $form['featured_media']]);
        $post = pv_post($site, $id);
        bts_check_same([basename((string)$post['front']['featured_media']) === basename($form['media_gallery[]']), $post['title'], $action === 'draft' ? (bool)preg_match('/^stream-post(-\d+)?$/D', $post['slug']) : $post['slug'] === $address], [true, $day($id), true], 'With its photos in another order, the ' . ($action === 'draft' ? 'draft' : 'public post') . '\'s first photo, its title and whether its address is right');
        pv_save($site, $owner, 'edit', $id, ['body_markdown' => 'The pier at dusk.']);
        $post = pv_post($site, $id);
        bts_check_same([$post['title'], $post['slug']], ['The pier at dusk', $follows ?: $address], 'And with words added after that, its title and address');
    }

    // A post that got words from an old version, which left the titles.
    $old = pv_compose($site, $owner, ['stream_body' => 'Fog on the pier.'], 'publish', 1);
    pv_named_by_file($site, $old, false);
    bts_check_same(pv_names($site, $old), ['Fog on the pier'], 'What a visitor reads of one that has words');

    // What the migrations and a restored revision do with it.
    $changes = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/generated-text-migration.php';
        $name = 'bms 0123456789abcdef01234567';
        $front = json_encode(['title' => $name, 'seo_title' => $name, 'featured_media' => '/media/2026/01/bms-0123456789abcdef01234567.jpg', 'stream_created_at' => '2025-11-05 12:00:00']);
        $o = [];
        foreach (['', '<p>Fog on the pier.</p>'] as $body) {
            foreach ([false, true] as $passedOver) {
                $o[] = bms_generated_text_changes(['post_type' => 'stream', 'title' => $name, 'description' => 'The owner\'s own.', 'content_body' => $body, 'content_front_matter' => $front, 'created_at' => '2025-11-05 12:00:00'], $passedOver);
            }
        }
        bts_out($o);
        PHP);
    bts_check_same($changes, [[], [], ['title' => 'Fog on the pier', 'seo_title' => 'Fog on the pier'], []], 'An upgrade leaves the stored name of a photo without words, and names one that has them as before');

    // The Title field cleared: the search title goes with it.
    $cleared = pv_compose($site, $owner, ['stream_body' => ''], 'publish', 1);
    pv_named_by_file($site, $cleared);
    pv_save($site, $owner, 'edit', $cleared, ['stream_title' => '']);
    $post = pv_post($site, $cleared);
    bts_check_same([$post['title'], $post['seo_title']], [$day($cleared), $day($cleared)], 'With the Title field cleared, the title and the search title');
    pv_quick($site, $owner, $cleared, 'Rain on the pier.');
    $post = pv_post($site, $cleared);
    bts_check_same([$post['title'], $post['seo_title']], ['Rain on the pier', 'Rain on the pier'], 'And with words added after that');
});

bts_section('Any other title of a photo is the owner\'s', static function () use ($site, &$owner): void {
    $other = 'bms 0123456789abcdef01234567';
    foreach (['My pier', $other, 'bms'] as $typed) {
        $id = pv_compose($site, $owner, ['stream_body' => ''], 'publish', 1);
        pv_named_by_file($site, $id, false, ['title' => $typed, 'seo_title' => $typed]);
        bts_check_same(pv_names($site, $id), [$typed], 'What a visitor reads of a photo with the title ' . $typed);
        pv_save($site, $owner, 'edit', $id, ['body_markdown' => 'Words that came later.']);
        $post = pv_post($site, $id);
        bts_check_same([$post['title'], $post['seo_title']], [$typed, $typed], 'With words added, its title and search title');
    }
    // v0.8.11 gave both titles the file's name, so a date beside it was typed.
    foreach (['title', 'seo_title'] as $field) {
        $id = pv_compose($site, $owner, ['stream_body' => ''], 'publish', 1);
        $typed = pv_post($site, $id)['title'];
        pv_named_by_file($site, $id, false, [$field => $typed]);
        pv_save($site, $owner, 'edit', $id, ['body_markdown' => 'Words that came later.']);
        $post = pv_post($site, $id);
        bts_check_same([$post[$field], $post[$field === 'title' ? 'seo_title' : 'title']], [$typed, 'Words that came later'], 'A typed ' . $field . ' with a date, and the other one, with words added');
    }
    $made = bts_run($site, <<<'PHP'
        $o = [];
        foreach (['2026/01/IMG_1234.jpg', '2026/01/bms-internationalization.png', '2026/01/bms-pier.png', '2026/01/bms-0123456789abcdef01234567.png', '2026/01/bms-0123456789abcdef01234567-1767000000.webp'] as $file) {
            $media = bms_stream_media_context_from_path('/media/' . $file);
            $o[] = [bms_stream_generated_post_title('', '2026-01-05 12:00:00', '/media/' . $file, $media), bms_stream_slug_base('', '', $media)];
        }
        bts_out($o);
        PHP);
    bts_check_same($made, [['IMG 1234', 'img-1234'], ['bms internationalization', 'bms-internationalization'], ['bms pier', 'bms-pier'], ['Media post from Jan 5, 2026', 'stream-post'], ['Media post from Jan 5, 2026', 'stream-post']], 'The title and address of files a person named, and of two the site named');
});

bts_section('A photo\'s title has the day its page shows, on the site\'s clock', static function () use ($site, &$owner): void {
    // A zone in which it is another day now than in UTC, which the publish time is stored in.
    $zone = (string)bts_run($site, "bts_out(bms_setting('timezone', '')); bms_set_setting('timezone', \$arguments['zone']);", ['zone' => (int)gmdate('G') < 10 ? 'Pacific/Honolulu' : 'Pacific/Kiritimati']);
    $id = pv_compose($site, $owner, ['stream_body' => ''], 'publish', 1);
    $jar = [];
    foreach (['a new one', 'one as v0.8.11 stored it'] as $which) {
        if ($which !== 'a new one') {
            pv_named_by_file($site, $id);
        }
        preg_match('#<time datetime="[^"]*"[^>]*>\s*(\w{3} \d+, \d{4})#', bts_request($site, '/stream/' . pv_post($site, $id)['slug'] . '/', $jar)['body'], $shown);
        bts_check_same(pv_names($site, $id), ['Media post from ' . ($shown[1] ?? 'no time')], 'What a visitor reads of ' . $which);
    }
    bts_check(!str_contains(pv_names($site, $id)[0], gmdate('M j, Y')), 'That day is not UTC\'s');
    bts_run($site, "bms_set_setting('timezone', \$arguments['zone']);", ['zone' => $zone]);
});

bts_section('Under the Internal title, the help says what a blank Slug does', static function () use ($site, &$owner): void {
    $id = pv_compose($site, $owner, ['stream_body' => 'Call the ferry office.', 'stream_title' => 'Ferry, second try']);
    bts_check_same(pv_post($site, $id)['slug'], 'ferry-second-try', 'A post with an Internal title and a blank Slug: its address');
    foreach (['/admin/stream-composer.php' => 'The composer', '/' => 'The composer on Home', '/admin/edit.php?id=' . $id => 'The full editor', '/admin/quick-edit.php?id=' . $id => 'Quick Edit'] as $path => $screen) {
        $html = bts_request($site, $path, $owner)['body'];
        $help = preg_match('/<input\b[^>]*name="stream_title"[^>]*aria-describedby="([a-z-]+)"/', $html, $named) === 1
            && preg_match('/<p\b[^>]*\bid="' . $named[1] . '"[^>]*>(.*?)<\/p>/s', $html, $text) === 1 ? str_replace('’', '\'', html_entity_decode(strip_tags($text[1]), ENT_QUOTES, 'UTF-8')) : '';
        bts_check(str_contains($help, 'When Slug is blank, the post\'s public address is made from this title.'), $screen . ' says it under the title (' . $help . ')');
    }
    pv_save($site, $owner, 'quick-edit', $id, ['stream_title' => 'Ferry, third try', 'stream_slug' => '']);
    bts_check_same(pv_post($site, $id)['slug'], 'ferry-third-try', 'Its address after Quick Edit, with another title and Slug blank');
    pv_save($site, $owner, 'edit', $id, ['stream_title' => 'Ferry, last try', 'stream_slug' => '']);
    bts_check_same(pv_post($site, $id)['slug'], 'ferry-last-try', 'Its address after the full editor, with another title and Slug blank');
});

bts_section('No post gets the archive\'s own addresses, /stream/page/ and /stream/stream/', static function () use ($site, &$owner): void {
    $count = static fn(): int => (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . 'posts`')->fetchColumn();
    // Made by the site, from the text or the Internal title.
    $made = [];
    foreach (['Stream' => ['stream_body' => 'Stream'], 'Page!' => ['stream_body' => 'Page!'], 'an Internal title' => ['stream_body' => 'Kestrel words.', 'stream_title' => 'Page']] as $way => $fields) {
        $made[$way] = pv_compose($site, $owner, $fields, 'publish');
    }
    bts_check_same([pv_post($site, $made['Stream'])['slug'], pv_post($site, $made['Page!'])['slug'], pv_post($site, $made['an Internal title'])['slug']], ['stream-2', 'page-2', 'page-3'], 'The addresses made from "Stream", "Page!" and the Internal title "Page"');
    $visitor = [];
    $opened = bts_request($site, '/stream/' . pv_post($site, $made['an Internal title'])['slug'] . '/', $visitor);
    bts_check($opened['status'] === 200 && str_contains($opened['body'], 'Kestrel words.') && str_contains(bts_request($site, '/stream/page/', $visitor)['body'], 'data-stream-card'), 'The post opens at its address, and /stream/page/ is still the archive');

    // Typed by the owner: refused, saying why.
    $why = static fn(string $slug): string => 'The Slug “' . $slug . '” can\'t be used, because /stream/' . $slug . '/ shows the Stream archive.';
    $before = $count();
    foreach (['page' => 'page', 'stream' => ' Stream! '] as $slug => $typed) {
        $composer = bts_request($site, '/admin/stream-composer.php', $owner);
        $key = preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $composer['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
        $answer = bts_request($site, '/admin/quick-post.php', $owner, ['csrf_token' => bts_token($composer['body']), 'composer_request_key' => $key, 'stream_submit_action' => 'draft', 'location_control_present' => '1', 'stream_body' => 'Typed.', 'stream_slug' => $typed]);
        $after = bts_request($site, $answer['location'] !== '' ? preg_replace('#^https?://[^/]+#', '', $answer['location']) : '/admin/stream-composer.php', $owner)['body'];
        bts_check(str_contains(html_entity_decode($after . $answer['body'], ENT_QUOTES, 'UTF-8'), $why($slug)), 'The composer refuses the Slug "' . $typed . '", saying why');
    }
    bts_check($count() === $before, 'The composer saved no post with them');

    $draft = pv_compose($site, $owner, ['stream_body' => 'A draft with its own address.']);
    $slug = pv_post($site, $draft)['slug'];
    foreach (['edit' => 'the full editor', 'quick-edit' => 'Quick Edit'] as $screen => $name) {
        $notice = pv_save($site, $owner, $screen, $draft, ['stream_slug' => 'page', 'stream_description' => 'Changed in ' . $name]);
        bts_check(str_contains($notice, $why('page')) && pv_post($site, $draft)['slug'] === $slug && pv_post($site, $draft)['description'] !== 'Changed in ' . $name, ucfirst($name) . ' refuses the Slug "page", saying why, and saves nothing (' . $notice . ')');
    }

    // A post that has one already keeps it.
    $has = pv_compose($site, $owner, ['stream_body' => 'An older post at its address.'], 'publish');
    $prefix = bts_site($site)['prefix'];
    bts_pdo()->prepare('UPDATE `' . $prefix . "posts` SET slug = 'page' WHERE id = ?")->execute([$has]);
    foreach (['edit' => 'the full editor', 'quick-edit' => 'Quick Edit'] as $screen => $name) {
        $notice = pv_save($site, $owner, $screen, $has, ['stream_robots' => $screen === 'edit' ? 'noindex,follow' : 'index,follow']);
        bts_check(pv_post($site, $has)['slug'] === 'page' && ($screen === 'edit' ? 'noindex,follow' : 'index,follow') === (string)(pv_post($site, $has)['front']['robots'] ?? '') && !str_contains($notice, 'can\'t be used'), 'Saved in ' . $name . ', a post at /stream/page/ keeps its address and saves (' . $notice . ')');
    }

    // A draft that was never public follows its text, as ever.
    $never = pv_compose($site, $owner, ['stream_body' => 'Page!']);
    bts_pdo()->prepare('UPDATE `' . $prefix . "posts` SET slug = 'stream' WHERE id = ?")->execute([$made['Stream']]);
    bts_pdo()->prepare('UPDATE `' . $prefix . "posts` SET slug = 'page' WHERE id = ?")->execute([$never]);
    pv_save($site, $owner, 'edit', $never);
    bts_check_same(pv_post($site, $never)['slug'], 'page', 'A draft at page keeps it in a save that changes nothing');
    pv_save($site, $owner, 'edit', $never, ['body_markdown' => 'Now about gulls.']);
    bts_check_same(pv_post($site, $never)['slug'], 'now-about-gulls', 'Its address once its text has changed');
    $numbered = pv_compose($site, $owner, ['stream_body' => 'Numbered.', 'stream_title' => 'Stream']);
    bts_check(str_starts_with(pv_post($site, $numbered)['slug'], 'stream-'), 'A draft named Stream gets a numbered address (' . pv_post($site, $numbered)['slug'] . ')');
    pv_save($site, $owner, 'quick-edit', $numbered, ['stream_title' => 'Gannet colony']);
    bts_check_same(pv_post($site, $numbered)['slug'], 'gannet-colony', 'Its address follows its new title, as the site numbered the old one');

    // A revision restored as a draft, once no post holds the address.
    $gone = pv_compose($site, $owner, ['stream_body' => 'Tern tides.'], 'publish');
    bts_pdo()->prepare('UPDATE `' . $prefix . "posts` SET slug = 'page' WHERE id = ?")->execute([$has]);
    pv_quick($site, $owner, $gone, 'Tern tides at noon.');
    bts_pdo()->prepare('UPDATE `' . $prefix . "revisions` SET slug = 'stream' WHERE post_id = ?")->execute([$gone]);
    bts_pdo()->exec('UPDATE `' . $prefix . "posts` SET slug = 'somewhere-else' WHERE id = {$made['Stream']}");
    $revision = (int)bts_row($site, 'revisions', 'post_id = ?', [$gone])['id'];
    bts_request($site, '/admin/restore-revision.php', $owner, ['csrf_token' => pv_form($site, $owner, 'edit', $gone)['csrf_token'], 'revision_id' => (string)$revision, 'restore_mode' => 'draft']);
    $restored = (int)(bts_row($site, 'posts', '1 = 1', [], 'id DESC')['id'] ?? 0);
    bts_check($restored !== $gone && preg_match('/^stream-revision-\d{8}-\d{6}$/D', pv_post($site, $restored)['slug']) === 1, 'A revision restored as a draft gets another address (' . pv_post($site, $restored)['slug'] . ')');

    // The Remote API, given either.
    $token = (string)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/api.php';
        bms_set_setting('remote_posting_enabled', '1');
        bms_set_setting('remote_posting_direct_publish_enabled', '1');
        bms_set_setting('remote_posting_publish_confirmation_required', '0');
        $made = bms_api_create_token('Addresses', ['stream:draft'], null, (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn());
        bts_out($made['plain_token']);
        PHP);
    foreach (['page', 'stream'] as $slug) {
        $none = [];
        $answer = bts_request($site, '/api/v1/stream/posts', $none, null, ['body' => (string)json_encode(['content' => 'Sent with a slug.', 'slug' => $slug, 'status' => 'draft']), 'headers' => ['Authorization: Bearer ' . $token, 'Content-Type: application/json']]);
        $post = pv_post($site, (int)(bts_row($site, 'posts', '1 = 1', [], 'id DESC')['id'] ?? 0));
        bts_check($answer['status'] === 201 && preg_match('/^' . $slug . '-\d+$/D', $post['slug']) === 1, 'The Remote API given the slug "' . $slug . '" saves the post at a numbered one (' . $post['slug'] . ', HTTP ' . $answer['status'] . ')');
    }

    // Pages aren't touched.
    bts_pdo()->prepare('INSERT INTO `' . $prefix . "posts` (title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, date_published, content_hash, created_at, updated_at, published_at) VALUES ('Page', 'page', 'published', 'page', '', 'A Page at page.', '{}', 'Page', 'page', 'content/pages/published/page.md', '2026-01-01', 'x', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())")->execute();
    $page = bts_request($site, '/pages/page/', $visitor);
    bts_check($page['status'] === 200 && str_contains($page['body'], 'A Page at page.'), '/pages/page/ opens its Page');
});

bts_finish('Post values follow the post test');
