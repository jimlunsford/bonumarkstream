<?php
/**
 * Edit Profile (Work 85B): HTTP regression test.
 *
 * A member's Profile form, and what the public pages make of it, on a
 * disposable install:
 *
 * - Links and texts. The last link removed is gone from the Profile, also
 *   for an account from before user_profiles. A link has at most 2,048
 *   characters and the website 255. A line break counts as one character.
 * - A refused save keeps what was typed: every field, and the links, the
 *   photos' text and Featured work added on the page. A picture that came
 *   with it has to be chosen again, and nothing was saved. Each item of the
 *   form's lists is read as text, also where PHP shows its warnings.
 * - A page opened before a newer save stops once: nothing is written, what
 *   was typed stays, and the page says what differs. A second press saves.
 * - What pages show. "Joined" is on the site's clock. My stream posts and
 *   its counts leave Pages out, and Featured work goes on suggesting Pages
 *   past 250 newer posts.
 *
 * The photos, the picture, the cover and the ZIP are in
 * profile-export-runtime-test.php, and comments in
 * comments-stream-posts-runtime-test.php. Requires BMS_DB_HOST, BMS_DB_NAME,
 * BMS_DB_USER, BMS_DB_PASS and BMS_DB_DANGER_RESET=1. Only random bms_t*
 * tables are created and removed. BMS_EDIT_PROFILE_TEST_SOURCE optionally
 * names another application tree, such as a checkout of an earlier commit.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

function ep_xpath(string $html): DOMXPath
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    return new DOMXPath($document);
}

/** The message of the page's notice, with its kind before it, or ''. */
function ep_notice(string $html): string
{
    $notice = ep_xpath($html)->query('//div[contains(concat(" ", @class, " "), " account-notice ")]')->item(0);
    return $notice instanceof DOMElement ? preg_replace('/^.*account-notice-/', '', $notice->getAttribute('class')) . ': ' . trim(preg_replace('/\s+/u', ' ', $notice->textContent) ?? '') : '';
}

/** Every field of the Edit Profile form in $html as a browser sends it, a repeated name numbered, or null when the page has no such form. */
function ep_fields(string $html): ?array
{
    $xpath = ep_xpath($html);
    $form = $xpath->query('//form[contains(concat(" ", @class, " "), " profile-edit-form ")]')->item(0);
    if (!$form instanceof DOMElement) {
        return null;
    }
    $fields = [];
    $rows = [];
    foreach ($xpath->query('.//input[@name] | .//textarea[@name] | .//select[@name]', $form) as $element) {
        $name = $element->getAttribute('name');
        $type = strtolower($element->getAttribute('type'));
        if ($xpath->query('ancestor::template', $element)->length > 0 || in_array($type, ['file', 'submit', 'button'], true) || ($type === 'checkbox' && !$element->hasAttribute('checked'))) {
            continue;
        }
        if ($element->nodeName === 'select') {
            $selected = $xpath->query('.//option[@selected]', $element)->item(0) ?? $xpath->query('.//option', $element)->item(0);
            $value = $selected instanceof DOMElement ? $selected->getAttribute('value') : '';
        } else {
            $value = $element->nodeName === 'textarea' ? $element->textContent : $element->getAttribute('value');
        }
        if (str_ends_with($name, '[]')) {
            $list = substr($name, 0, -2);
            $rows[$list] = ($rows[$list] ?? -1) + 1;
            $name = $list . '[' . $rows[$list] . ']';
        }
        $fields[$name] = $value;
    }
    return $fields;
}

/** The fields of Edit Profile as it opens now. */
function ep_open(string $site, array &$jar): array
{
    $page = bts_request($site, '/account.php?section=profile', $jar);
    $fields = ep_fields($page['body']);
    if ($fields === null) {
        throw new RuntimeException('Edit Profile has no form (HTTP ' . $page['status'] . ').');
    }
    return $fields;
}

/** $fields with the rows of $list, such as profile_links, replaced by $rows (column => value). */
function ep_rows(array $fields, string $list, array $rows): array
{
    $fields = array_filter($fields, static fn(string $name): bool => !str_starts_with($name, $list . '['), ARRAY_FILTER_USE_KEY);
    foreach (array_values($rows) as $index => $row) {
        foreach ($row as $column => $value) {
            $fields[$list . '[' . $column . '][' . $index . ']'] = (string)$value;
        }
    }
    return $fields;
}

function ep_send(string $site, array &$jar, array $fields, array $files = [], array $headers = []): array
{
    return bts_request($site, '/account.php?section=profile', $jar, $fields, ['files' => $files + ['avatar' => ['', 'application/octet-stream', '']], 'timeout' => 120, 'headers' => $headers]);
}

/** Save $fields: '' when the save went through, or the notice the page answers with. */
function ep_save(string $site, array &$jar, array $fields, array $files = []): string
{
    $answer = ep_send($site, $jar, $fields, $files);
    if ($answer['status'] === 302) {
        return '';
    }
    return ep_notice($answer['body']) ?: 'HTTP ' . $answer['status'] . ': ' . substr(trim(strip_tags($answer['body'])), 0, 80);
}

/** A plain PNG $width × $height. */
function ep_png(int $width, int $height, int $red = 60): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefilledrectangle($image, 0, 0, $width, $height, (int)imagecolorallocate($image, $red, 90, 120));
    ob_start();
    imagepng($image);
    return (string)ob_get_clean();
}

const EP_CHOOSE_AGAIN = ' Nothing was saved, and a picture has to be chosen again.';

$source = rtrim((string)(getenv('BMS_EDIT_PROFILE_TEST_SOURCE') ?: ''), '/') ?: null;
$site = bts_site_start(['source' => $source, 'php_ini' => ['opcache.enable=0'], 'accounts' => ['mallory' => 'commenter', 'alice' => 'commenter']]);
$prefix = bts_site($site)['prefix'];
$pdo = bts_pdo();
$owner = bts_login($site);
$mallory = bts_login($site, 'mallory');
$alice = bts_login($site, 'alice');
$guest = [];
$ids = array_map('intval', array_column($pdo->query('SELECT username, id FROM `' . $prefix . 'users`')->fetchAll(PDO::FETCH_ASSOC), 'id', 'username'));

bts_section('Links', static function () use ($site, $pdo, $prefix, $ids, &$mallory, &$guest): void {
    // An account as migration 0015 left it: the links its own row held, copied.
    $pdo->prepare('UPDATE `' . $prefix . 'users` SET social_links = ? WHERE id = ?')->execute(['[{"label":"Old site","url":"https://old.example/me"}]', $ids['mallory']]);
    bts_check(str_contains(bts_request($site, '/profile/mallory', $guest)['body'], 'https://old.example/me'), 'An account without a stored Profile shows the links its row holds');
    $pdo->exec('INSERT INTO `' . $prefix . "user_profiles` (user_id, headline, about_markdown, location, now_text, cover_image_path, links_json, interests_json, created_at, updated_at) SELECT id, '', '', '', '', '', social_links, '[]', NOW(), NOW() FROM `" . $prefix . 'users` WHERE id = ' . $ids['mallory']);
    bts_check_same(ep_save($site, $mallory, ep_rows(ep_open($site, $mallory), 'profile_links', [['label' => '', 'url' => '']])), '', 'Removing the only link: the notice');
    bts_check(!str_contains(bts_request($site, '/profile/mallory', $guest)['body'], 'https://old.example/me'), 'The removed link is gone from the Profile');
    bts_check(!in_array('Old site', ep_open($site, $mallory), true), 'and from Edit Profile');

    $long = static fn(int $length): string => str_pad('https://example.com/?', $length, 'a');
    $links = static fn(int $length): array => ep_rows(ep_open($site, $mallory), 'profile_links', [['label' => 'Long', 'url' => $long($length)]]);
    bts_check_same(ep_save($site, $mallory, $links(2048)), '', 'A link of 2,048 characters: the notice');
    bts_check_same(ep_save($site, $mallory, $links(2049)), 'error: Profile link URL is too long. Keep it under 2048 characters.', 'One of 2,049: the notice');
    $featured = static fn(int $length): array => ep_rows(ep_open($site, $mallory), 'featured_items', [['type' => 'external', 'target' => $long($length), 'title' => 'Long', 'description' => '']]);
    bts_check_same(ep_save($site, $mallory, $featured(2049)), 'error: Featured link URL is too long. Keep it under 2048 characters.', 'A featured link of 2,049: the notice');
    bts_check_same(ep_save($site, $mallory, ['website' => $long(255)] + ep_open($site, $mallory)), '', 'A website of 255 characters: the notice');
    bts_check_same(ep_save($site, $mallory, ['website' => $long(256)] + ep_open($site, $mallory)), 'error: Website URL is too long. Keep it under 255 characters.', 'One of 256: the notice');
    // Longer ones that an earlier version stored.
    $pdo->prepare('UPDATE `' . $prefix . 'user_profiles` SET links_json = ?, featured_items_json = ? WHERE user_id = ?')->execute([json_encode([['label' => 'Long', 'url' => $long(300000)], ['label' => 'Short', 'url' => 'https://short.example/']]), json_encode([['type' => 'external', 'target' => $long(300000), 'title' => 'Long', 'description' => '']]), $ids['mallory']]);
    $page = bts_request($site, '/profile/mallory', $guest);
    bts_check($page['status'] === 200 && $page['bytes'] < 100000 && str_contains($page['body'], 'https://short.example/'), 'A Profile leaves out longer links stored before (' . $page['bytes'] . ' bytes)');
    ep_save($site, $mallory, ep_rows(ep_rows(ep_open($site, $mallory), 'profile_links', []), 'featured_items', []));
});

bts_section('A line break is one character', static function () use ($site, $pdo, $prefix, $ids, &$mallory): void {
    // As a browser sends a field that is full, with line breaks in it.
    $full = static fn(int $length, int $breaks): string => str_repeat("a\r\n", $breaks) . str_repeat('é', $length - 2 * $breaks);
    foreach (['bio' => 1000, 'now_text' => 800, 'about_markdown' => 12000] as $field => $limit) {
        bts_check_same(ep_save($site, $mallory, [$field => $full($limit, 40)] + ep_open($site, $mallory)), '', $field . ' with ' . $limit . ' characters, 40 line breaks among them: the notice');
        bts_check(str_starts_with(ep_save($site, $mallory, [$field => $full($limit + 1, 40)] + ep_open($site, $mallory)), 'error: '), $field . ' with one more is refused');
    }
    $row = bts_row($site, 'user_profiles', 'user_id = ?', [$ids['mallory']], 'user_id');
    bts_check_same([mb_strlen((string)$row['now_text']), substr_count((string)$row['now_text'], "\n")], [800, 40], 'What is stored of Now: its characters and line breaks');
    ep_save($site, $mallory, ['bio' => '', 'now_text' => '', 'about_markdown' => ''] + ep_open($site, $mallory));
});

bts_section('A refused save keeps what was typed', static function () use ($site, $pdo, $prefix, $ids, &$alice): void {
    $folder = bts_site($site)['root'] . '/media/profile-photos/' . $ids['alice'];
    // Two stored photos and a cover first.
    $fields = ep_open($site, $alice);
    bts_check_same(ep_save($site, $alice, array_replace($fields, ['profile_photos[0][alt]' => 'Harbor']), ['profile_photo_files[0]' => ['a.png', 'image/png', ep_png(300, 200)], 'cover_image' => ['c.png', 'image/png', ep_png(700, 300)]]), '', 'A photo and a cover: the notice');
    bts_check_same(ep_save($site, $alice, array_replace(ep_open($site, $alice), ['profile_photos[1][alt]' => 'Tide']), ['profile_photo_files[1]' => ['b.png', 'image/png', ep_png(300, 210)]]), '', 'A second photo: the notice');
    $before = [bts_row($site, 'users', 'id = ?', [$ids['alice']]), bts_row($site, 'user_profiles', 'user_id = ?', [$ids['alice']], 'user_id')];
    $opened = ep_open($site, $alice);
    [$first, $second] = [$opened['profile_photos[0][existing_path]'], $opened['profile_photos[1][existing_path]']];

    // Everything typed anew, with rows added on the page, one interest too long.
    $typed = array_replace($opened, [
        'display_name' => 'Alice & Co', 'headline' => 'A "new" headline', 'location' => 'Köln', 'bio' => "Two\r\nlines", 'website' => 'https://alice.example/', 'about_markdown' => "Half an hour\r\n\r\nof **About** <text>", 'now_text' => 'Reading',
        'interests' => "Tea\r\n" . str_repeat('x', 51), 'profile_visibility' => 'private', 'show_member_since' => '1', 'remove_cover_image' => '1',
        'profile_photos[1][caption]' => 'A caption typed now',
    ]);
    $typed = ep_rows($typed, 'profile_links', [['label' => 'One', 'url' => 'https://one.example/'], ['label' => 'Two', 'url' => 'https://two.example/'], ['label' => 'Three', 'url' => 'https://three.example/']]);
    $typed = ep_rows($typed, 'featured_items', [['type' => 'external', 'target' => 'https://work.example/', 'title' => 'Work', 'description' => 'Why it matters'], ['type' => 'external', 'target' => 'https://talk.example/', 'title' => 'Talk', 'description' => 'A second row']]);
    // The first photo removed as the page's script does, and a new row with a file.
    unset($typed['profile_photos[0][existing_path]'], $typed['profile_photos[0][alt]'], $typed['profile_photos[0][caption]'], $typed['profile_photo_order[0]']);
    $typed['profile_photo_remove_paths[0]'] = $first;
    $typed['profile_photos[2][alt]'] = 'A new photo\'s text';
    $answer = ep_send($site, $alice, $typed, ['profile_photo_files[2]' => ['n.png', 'image/png', ep_png(320, 200)], 'avatar' => ['p.png', 'image/png', ep_png(200, 200)]]);
    bts_check_same([$answer['status'], ep_notice($answer['body'])], [200, 'error: Interest is too long. Keep it under 50 characters.' . EP_CHOOSE_AGAIN], 'An interest of 51 characters: the answer');
    $shown = ep_fields($answer['body']) ?? [];
    $expected = $typed;
    foreach (['csrf_token', 'action', 'profile_photo_order', 'profile_photos'] as $name) {
        $expected = array_filter($expected, static fn(string $field): bool => !str_starts_with($field, $name), ARRAY_FILTER_USE_KEY);
        $shown = array_filter($shown, static fn(string $field): bool => !str_starts_with($field, $name), ARRAY_FILTER_USE_KEY);
    }
    $lines = static fn(array $fields): array => array_map(static fn(string $value): string => str_replace("\r\n", "\n", $value), $fields);
    ksort($expected);
    ksort($shown);
    bts_check_same($lines($shown), $lines($expected), 'Every field, link and row of Featured work, the photo removed and the boxes ticked: the page');
    $photos = [];
    foreach (ep_fields($answer['body']) ?? [] as $name => $value) {
        if (preg_match('/^profile_photos\[(\d)\]\[(existing_path|alt|caption)\]$/', $name, $match) === 1) {
            $photos[(int)$match[1]][$match[2]] = $value;
        }
    }
    bts_check_same($photos, [['existing_path' => $second, 'alt' => 'Tide', 'caption' => 'A caption typed now'], ['existing_path' => '', 'alt' => 'A new photo\'s text', 'caption' => ''], ['existing_path' => '', 'alt' => '', 'caption' => '']], 'The photos\' rows');
    bts_check_same(preg_match_all('/Choose (?:the profile picture|this photo|the cover image) again/', $answer['body']), 2, 'The fields that say to choose a picture again');
    bts_check_same([bts_row($site, 'users', 'id = ?', [$ids['alice']]), bts_row($site, 'user_profiles', 'user_id = ?', [$ids['alice']], 'user_id')], $before, 'What is stored is as before');
    bts_check_same(count(array_filter(scandir($folder) ?: [], static fn(string $name): bool => str_starts_with($name, 'photo-'))), 2, 'The files stored');

    // Sent again with the interest put right, and no picture chosen again.
    $again = array_replace(ep_fields($answer['body']) ?? [], ['interests' => 'Tea']);
    bts_check_same(ep_save($site, $alice, $again), '', 'Put right and saved: the notice');
    $user = bts_row($site, 'users', 'id = ?', [$ids['alice']]);
    $profile = bts_row($site, 'user_profiles', 'user_id = ?', [$ids['alice']], 'user_id');
    bts_check_same([$user['display_name'], $user['bio'], $user['profile_visibility'], $profile['about_markdown'], count(json_decode($profile['links_json'], true)), count(json_decode($profile['featured_items_json'], true)), array_column(json_decode($profile['profile_photos_json'], true), 'caption', 'path'), $profile['cover_image_path']],
        ['Alice & Co', "Two\nlines", 'private', "Half an hour\n\nof **About** <text>", 3, 2, [$second => 'A caption typed now'], ''], 'What is stored then');
    bts_check(!is_file(bts_site($site)['root'] . '/' . $first) && is_file(bts_site($site)['root'] . '/' . $second), 'The removed photo\'s file is gone, and the other is there');

    foreach ([
        'a link without an address' => [ep_rows($again, 'profile_links', [['label' => 'One', 'url' => '']]), 'Each profile link needs a URL.'],
        'a post that isn\'t there' => [ep_rows($again, 'featured_items', [['type' => 'stream', 'target' => 'nowhere', 'title' => '', 'description' => 'Kept too']]), 'Choose a published Stream post for featured work.'],
        'a photo\'s text of 241 characters' => [array_replace($again, ['profile_photos[0][alt]' => str_repeat('a', 241)]), 'Profile photo alt text is too long. Keep it under 240 characters.'],
        'no display name' => [array_replace($again, ['display_name' => ' ']), 'Display name cannot be empty.'],
    ] as $what => [$fields, $reason]) {
        $fields['about_markdown'] = 'Typed before ' . $what;
        $answer = ep_send($site, $alice, $fields);
        bts_check_same([ep_notice($answer['body']), (ep_fields($answer['body']) ?? [])['about_markdown'] ?? ''], ['error: ' . $reason, $fields['about_markdown']], ucfirst($what) . ': the notice, and About');
    }
});

bts_section('An Edit Profile page left open while the Profile changes', static function () use ($site, $ids, &$alice): void {
    $stored = static function () use ($site, $ids): array {
        $user = bts_row($site, 'users', 'id = ?', [$ids['alice']]);
        $profile = bts_row($site, 'user_profiles', 'user_id = ?', [$ids['alice']], 'user_id');
        return [$user['profile_visibility'], $profile['about_markdown'], $profile['headline'], implode('|', array_column(json_decode((string)$profile['profile_photos_json'], true), 'caption'))];
    };
    $newer = static fn(string $differs): string => 'error: Your Profile was changed elsewhere after this page was opened, so nothing was saved. What you typed is still here. Press Save Profile again to put it over the newer Profile, which differs in: ' . $differs . '.';
    ep_save($site, $alice, array_replace(ep_open($site, $alice), ['profile_visibility' => 'public', 'about_markdown' => 'Old', 'headline' => 'Old', 'interests' => 'Tea', 'profile_photos[0][caption]' => 'Old']));
    $phone = bts_login($site, 'alice');
    $computer = ep_open($site, $alice);
    bts_check_same(ep_save($site, $phone, array_replace(ep_open($site, $phone), ['profile_visibility' => 'private', 'about_markdown' => 'New'])), '', 'A new About and Private, set on the phone: the notice');

    $sent = array_replace($computer, ['headline' => 'From the computer']);
    // Refused for another reason first: the page still knows what it was opened with.
    $answer = ep_send($site, $alice, array_replace($sent, ['interests' => str_repeat('x', 51)]));
    bts_check_same(ep_notice($answer['body']), 'error: Interest is too long. Keep it under 50 characters.', 'The computer\'s older page with an interest too long: the notice');
    $answer = ep_send($site, $alice, array_replace(ep_fields($answer['body']) ?? [], ['interests' => 'Tea']));
    bts_check_same([$answer['status'], ep_notice($answer['body'])], [200, $newer('Headline, About, Profile visibility')], 'Its save of a headline: the answer');
    bts_check_same($stored(), ['private', 'New', 'Old', 'Old'], 'What is stored');
    $again = ep_fields($answer['body']) ?? [];
    bts_check_same([$again['headline'] ?? '', $again['about_markdown'] ?? '', $again['profile_visibility'] ?? ''], ['From the computer', 'Old', 'public'], 'What the page shows');
    bts_check_same(ep_save($site, $alice, $again), '', 'Save Profile pressed again: the notice');
    bts_check_same($stored(), ['public', 'Old', 'From the computer', 'Old'], 'What is stored then');

    // The same save sent twice, and one that changes nothing the other did.
    $twice = array_replace(ep_open($site, $alice), ['headline' => 'Twice']);
    bts_check_same([ep_save($site, $alice, $twice), ep_save($site, $alice, $twice)], ['', ''], 'One save sent twice: the notices');
    // Changed once more while the page that was stopped is open.
    $computer = ep_open($site, $alice);
    ep_save($site, $phone, array_replace(ep_open($site, $phone), ['headline' => 'Third']));
    $answer = ep_send($site, $alice, array_replace($computer, ['headline' => 'Fourth']));
    ep_save($site, $phone, array_replace(ep_open($site, $phone), ['about_markdown' => 'Newer still']));
    bts_check_same(ep_save($site, $alice, ep_fields($answer['body']) ?? []), $newer('Headline, About'), 'Changed again before the second press: the notice');

    // A photo's text.
    $computer = ep_open($site, $alice);
    ep_save($site, $phone, array_replace(ep_open($site, $phone), ['profile_photos[0][caption]' => 'From the phone']));
    $answer = ep_send($site, $alice, array_replace($computer, ['profile_photos[0][caption]' => 'From the computer']));
    bts_check_same([ep_notice($answer['body']), $stored()[3]], [$newer('the text of a photo'), 'From the phone'], 'A photo\'s caption changed in both: the notice, and the stored one');
    bts_check_same([ep_save($site, $alice, ep_fields($answer['body']) ?? []), $stored()[3]], ['', 'From the computer'], 'Pressed again: the notice, and the stored one');

    // A page from before the upgrade carries no marks.
    $before = array_filter(ep_open($site, $alice), static fn(string $name): bool => $name !== 'profile_mark' && !str_ends_with($name, '[mark]'), ARRAY_FILTER_USE_KEY);
    ep_save($site, $phone, array_replace(ep_open($site, $phone), ['headline' => 'Phone']));
    bts_check_same([ep_save($site, $alice, array_replace($before, ['headline' => 'Before the upgrade'])), $stored()[2]], ['', 'Before the upgrade'], 'A form without marks: the notice, and the stored headline');
});

bts_section('What pages show', static function () use ($site, $pdo, $prefix, $ids, &$owner, &$mallory, &$guest): void {
    bts_run($site, 'bms_set_setting("timezone", "America/Indiana/Indianapolis"); $pdo->exec("UPDATE `{$prefix}users` SET created_at = \'2026-07-05 02:30:00\' WHERE username = \'mallory\'");');
    ep_save($site, $mallory, ['show_member_since' => '1'] + ep_open($site, $mallory));
    $joined = static fn(string $html): string => preg_match('/(\w{3} \d{1,2}, 2026)/', $html, $match) === 1 ? $match[1] : '';
    $profile = ep_xpath(bts_request($site, '/profile/mallory', $guest)['body'])->query('//*[contains(text(), "Joined")]/ancestor::*[self::li or self::div or self::dl or self::section][1]')->item(0);
    bts_check_same($joined((string)$profile?->textContent), 'Jul 4, 2026', 'An account made July 4 at 10:30 p.m. on the site\'s clock: Joined');

    bts_run($site, <<<'PHP'
        $add = static function (string $slug, string $title, string $folder, string $date) use ($arguments): void {
            bms_upsert_database_content(['slug' => $slug, 'title' => $title, 'description' => '', 'body' => 'Text of ' . $title . '.', 'date' => substr($date, 0, 10)] + ($folder === 'published' ? ['stream_created_at' => $date] : []), $folder, $slug . '.md', $arguments[0]);
        };
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        $add('about-me', 'About me', 'pages/published', '2026-01-01 10:00:00');
        $add('first-post', 'First post', 'published', '2026-01-02 10:00:00');
        PHP, [$ids['owner']]);
    $account = bts_request($site, '/account.php', $owner)['body'];
    $xpath = ep_xpath($account);
    $published = $xpath->query('//*[normalize-space(text())="Published posts"]/..')->item(0);
    bts_check(!str_contains($account, '/stream/about-me') && str_contains($account, '/stream/first-post'), 'My stream posts lists the Stream Post and not the Page');
    bts_check_same(preg_match('/\d+/', (string)$published?->textContent, $match) === 1 ? $match[0] : '', '1', 'Published posts');

    $pdo->exec('INSERT INTO `' . $prefix . "posts` (title, slug, post_type, status, author_id, content_body, content_front_matter, published_at, created_at, updated_at) SELECT CONCAT('Post ', seq.n), CONCAT('post-', seq.n), 'stream', 'published', " . $ids['owner'] . ", 'Text', '', '2026-02-01 10:00:00', '2026-02-01 10:00:00', NOW() FROM (SELECT a.d + 10 * b.d + 100 * c.d AS n FROM (SELECT 0 d UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) a, (SELECT 0 d UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) b, (SELECT 0 d UNION SELECT 1 UNION SELECT 2) c) seq WHERE seq.n <= 250");
    $xpath = ep_xpath(bts_request($site, '/account.php?section=profile', $owner)['body']);
    bts_check_same([$xpath->query('//datalist[@id="profile-featured-page-options"]/option')->length, $xpath->query('//datalist[@id="profile-featured-stream-options"]/option')->length], [1, 250], 'With 251 newer posts, the Pages and the posts Featured work suggests');
    $pdo->exec('DELETE FROM `' . $prefix . "posts` WHERE slug LIKE 'post-%'");
});

bts_site_stop($site);

// PHP's own messages go in a log of their own, on a second site.
$phpLog = bts_temp_file('php-messages', '.log');
$site = bts_site_start(['source' => $source, 'php_ini' => ['opcache.enable=0', 'log_errors=1', 'error_reporting=-1', 'error_log=' . $phpLog], 'accounts' => ['mallory' => 'commenter']]);
bts_section('Items in another shape', static function () use ($site, $phpLog): void {
    $mallory = bts_login($site, 'mallory');
    $png = ep_png(200, 200);
    $shapes = ['profile_photos[]' => [], 'profile_photo_remove_paths' => [], 'about_markdown[]' => [], 'profile_links' => [], 'featured_items[title]' => []];
    foreach (['profile_links[label]', 'profile_links[url]', 'featured_items[type]', 'featured_items[target]', 'featured_items[title]', 'featured_items[description]', 'profile_photos[0][alt]', 'profile_photos[0][caption]', 'profile_photos[0][existing_path]', 'profile_photo_order[0]', 'profile_photo_remove_paths[0]'] as $name) {
        $shapes[$name . (str_ends_with($name, '[0]') || str_starts_with($name, 'profile_photos') ? '[]' : '[0][]')] = [];
    }
    $shapes['the files'] = ['avatar[]' => ['a.png', 'image/png', $png], 'profile_photo_files[0][]' => ['a.png', 'image/png', $png], 'cover_image[x][y]' => ['a.png', 'image/png', $png]];
    foreach ($shapes as $name => $files) {
        file_put_contents($phpLog, '');
        $fields = array_filter(ep_open($site, $mallory), static fn(string $field): bool => $files !== [] || !str_starts_with($field, explode('[', $name)[0]), ARRAY_FILTER_USE_KEY);
        $answer = bts_request($site, '/account.php?section=profile', $mallory, $fields + ($files === [] ? [$name => 'x'] : []), ['files' => $files ?: ['avatar' => ['', 'application/octet-stream', '']]]);
        $shown = bts_request($site, '/account.php?section=profile', $mallory);
        bts_check_same([in_array($answer['status'], [200, 302], true), ep_fields($shown['body']) !== null, trim((string)preg_replace('/^\[[^]]*\] /m', '', (string)file_get_contents($phpLog)))], [true, true, ''], $name . ': whether it is answered, the form opens after it, and what PHP logs');
    }
    bts_check(bts_request($site, '/profile/mallory', $mallory)['status'] === 200, 'The Profile still opens');
});
bts_site_stop($site);

bts_finish('Edit Profile test');
