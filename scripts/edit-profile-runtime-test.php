<?php
/**
 * Edit Profile (Work 85B): HTTP regression test.
 *
 * A member's Profile form, and what the public pages make of it, on a
 * disposable install:
 *
 * - Links and texts. The last link removed is gone from the Profile, also
 *   for an account from before user_profiles. A link has at most 2,048
 *   characters and the website 255. An address with letters such as ö is
 *   stored as a browser sends it (Work 93). A line break counts as one
 *   character.
 * - A refused save keeps what was typed: every field, and the links, the
 *   photos' text and Featured work added on the page. A picture that came
 *   with it has to be chosen again, and nothing was saved. Each item of the
 *   form's lists is read as text, also where PHP shows its warnings.
 * - A page opened before a newer save stops once: nothing is written, what
 *   was typed stays, and the page says what differs. A second press saves.
 * - A form sent twice, as after a slow save was stopped in the browser and
 *   pressed again, stores a new photo once (Work 93), also when a text was
 *   changed in between. The page opened again stores the same photo again.
 * - Pictures and covers saved at the same moment leave no file but the ones
 *   the Profile names, and an account that is deleted leaves none.
 * - The page tells the truth. It gives the smaller of its own limit and the
 *   server's for a picture, and says when a picture or the whole form was
 *   too large. A saved Profile says so, and names what was left out: the
 *   interests past the twelfth, and text without a photo. Featured work that
 *   isn't public any more is marked, and never keeps the rest from being
 *   saved.
 * - A sign-in that ended while the page was open. The form is never answered
 *   with "Invalid request token.": signed in again, the page shows what was
 *   typed; signed out, the session keeps it for the account that wrote it,
 *   and Edit Profile shows it once that account signs in. No other account
 *   sees it, and a form from another site is refused. (In Chrome, the page
 *   itself keeps the form: sign-in-lifetime-text-runtime-test.php.)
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

/** Save $fields: '' when the save went through with "Profile saved.", or the notice the page answers with. */
function ep_save(string $site, array &$jar, array $fields, array $files = []): string
{
    $answer = ep_send($site, $jar, $fields, $files);
    if ($answer['status'] === 302) {
        $notice = ep_notice(bts_request($site, '/account.php?section=profile', $jar)['body']);
        return $notice === 'success: Profile saved.' ? '' : $notice;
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
    bts_check_same(ep_save($site, $mallory, $links(2049)), 'error: The URL of the Profile link "Long" is too long. Keep it under 2048 characters.', 'One of 2,049: the notice, which names the link');
    $featured = static fn(int $length): array => ep_rows(ep_open($site, $mallory), 'featured_items', [['type' => 'external', 'target' => $long($length), 'title' => 'Long', 'description' => '']]);
    bts_check_same(ep_save($site, $mallory, $featured(2049)), 'error: Featured link URL is too long. Keep it under 2048 characters.', 'A featured link of 2,049: the notice');
    bts_check_same(ep_save($site, $mallory, ['website' => $long(255)] + ep_open($site, $mallory)), '', 'A website of 255 characters: the notice');
    bts_check_same(ep_save($site, $mallory, ['website' => $long(256)] + ep_open($site, $mallory)), 'error: Website URL is too long. Keep it under 255 characters.', 'One of 256: the notice');
    // Longer ones that an earlier version stored.
    $pdo->prepare('UPDATE `' . $prefix . 'user_profiles` SET links_json = ?, featured_items_json = ? WHERE user_id = ?')->execute([json_encode([['label' => 'Long', 'url' => $long(300000)], ['label' => 'Short', 'url' => 'https://short.example/']]), json_encode([['type' => 'external', 'target' => $long(300000), 'title' => 'Long', 'description' => '']]), $ids['mallory']]);
    $page = bts_request($site, '/profile/mallory', $guest);
    bts_check($page['status'] === 200 && $page['bytes'] < 100000 && str_contains($page['body'], 'https://short.example/'), 'A Profile leaves out longer links stored before (' . $page['bytes'] . ' bytes)');
    $stored = static fn(): array => array_map(static fn(array $link): string => $link['label'] . ' ' . strlen($link['url']), json_decode((string)$pdo->query('SELECT links_json FROM `' . $prefix . 'user_profiles` WHERE user_id = ' . $ids['mallory'])->fetchColumn(), true));
    bts_check_same([ep_save($site, $mallory, ['headline' => 'Changed beside a long link'] + ep_open($site, $mallory)), $stored()], ['', ['Long 300000', 'Short ' . strlen('https://short.example/')]], 'A save that changes another field: the notice, and the links');
    bts_check_same([ep_save($site, $mallory, ep_rows(ep_open($site, $mallory), 'profile_links', [['label' => 'Long', 'url' => $long(300000)], ['label' => 'Newer', 'url' => $long(2050)]])), $stored()], ['error: The URL of the Profile link "Newer" is too long. Keep it under 2048 characters.', ['Long 300000', 'Short ' . strlen('https://short.example/')]], 'A new link that is too long beside it: the notice, and the links');
    ep_save($site, $mallory, ep_rows(ep_rows(ep_open($site, $mallory), 'profile_links', []), 'featured_items', []));
});

bts_section('A form sent twice stores a new photo once', static function () use ($site, $pdo, $prefix, $ids, &$mallory): void {
    $stored = static function () use ($pdo, $prefix, $ids): array {
        $photos = json_decode((string)$pdo->query('SELECT profile_photos_json FROM `' . $prefix . 'user_profiles` WHERE user_id = ' . $ids['mallory'])->fetchColumn(), true) ?: [];
        return array_column($photos, 'alt', 'path');
    };
    $with = static function (array $fields, array $photos): array {
        $files = $rows = [];
        foreach (array_values($photos) as $slot => [$alt, $png]) {
            $rows += ['profile_photo_order[' . $slot . ']' => (string)$slot, 'profile_photos[' . $slot . '][existing_path]' => '', 'profile_photos[' . $slot . '][alt]' => $alt, 'profile_photos[' . $slot . '][caption]' => ''];
            $files['profile_photo_files[' . $slot . ']'] = ['a.png', 'image/png', $png];
        }
        return [$rows + $fields, $files];
    };
    $png = ep_png(40, 30);
    $same = ep_png(41, 30);
    $form = $with(ep_open($site, $mallory), [['Harbor', $png], ['Twice', $same], ['Twice again', $same]]);
    bts_check_same([ep_save($site, $mallory, ...$form), array_values($stored())], ['', ['Harbor', 'Twice', 'Twice again']], 'Three new photos, two of them one picture: the notice, and what is stored');
    $first = $stored();
    bts_check_same([ep_save($site, $mallory, ...$form), $stored()], ['', $first], 'The same form sent again: the notice, and what is stored');
    $form[0]['profile_photos[0][alt]'] = 'Harbor at dusk';
    bts_check_same([ep_save($site, $mallory, ...$form), array_keys($stored()), array_values($stored())], ['', array_keys($first), ['Harbor at dusk', 'Twice', 'Twice again']], 'Sent once more with another text for a photo: the photos are the same, with that text');
    $form[0]['headline'] = 'Changed in between';
    ep_save($site, $mallory, ep_open($site, $mallory));
    $refused = ep_send($site, $mallory, ['headline' => 'Changed again'] + $form[0], $form[1]);
    $again = $with(ep_fields($refused['body']) ?? ep_open($site, $mallory), [['Harbor at dusk', $png], ['Twice', $same], ['Twice again', $same]]);
    ep_save($site, $mallory, ...$again);
    bts_check_same(array_keys($stored()), array_keys($first), 'The pages that answer it hold the same form: the photos chosen again there are the same');
    ep_save($site, $mallory, ...$with(array_filter(ep_open($site, $mallory), static fn(string $name): bool => !str_starts_with($name, 'profile_photos['), ARRAY_FILTER_USE_KEY), [['Harbor again', $png]]));
    bts_check_same(count($stored()), 4, 'The page opened again takes the same picture as a new photo');
    $files = array_filter(glob(bts_site($site)['root'] . '/media/profile-photos/' . $ids['mallory'] . '/*.png') ?: [], static fn(string $file): bool => !str_contains(basename($file), '-w'));
    bts_check_same(count(array_intersect(array_map('basename', $files), array_map('basename', array_keys($stored())))), 4, 'Each has its file');
    ep_save($site, $mallory, array_combine(array_map(static fn(int $slot): string => 'profile_photo_remove_paths[' . $slot . ']', array_keys(array_keys($stored()))), array_keys($stored())) + array_filter(ep_open($site, $mallory), static fn(string $name): bool => !str_starts_with($name, 'profile_photo'), ARRAY_FILTER_USE_KEY));
    bts_check_same($stored(), [], 'Removed again, for the checks below');
});

bts_section('An address with letters outside ASCII', static function () use ($site, $pdo, $prefix, $ids, &$mallory, &$guest): void {
    $stored = static function () use ($pdo, $prefix, $ids): array {
        $row = $pdo->query('SELECT u.website, p.links_json, p.featured_items_json FROM `' . $prefix . 'users` u INNER JOIN `' . $prefix . 'user_profiles` p ON p.user_id = u.id WHERE u.id = ' . $ids['mallory'])->fetch(PDO::FETCH_ASSOC);
        return [$row['website'], array_column(json_decode((string)$row['links_json'], true), 'url'), array_column(json_decode((string)$row['featured_items_json'], true), 'target')];
    };
    $city = 'https://de.wikipedia.org/wiki/K%C3%B6ln?q=%C3%A4#%C3%9C';
    $form = ep_rows(ep_rows(['website' => 'de.wikipedia.org/wiki/Köln?q=ä#Ü'] + ep_open($site, $mallory), 'profile_links', [['label' => 'City', 'url' => 'https://de.wikipedia.org/wiki/Köln?q=ä#Ü'], ['label' => 'As sent', 'url' => $city]]), 'featured_items', [['type' => 'external', 'target' => 'https://ja.wikipedia.org/wiki/東京', 'title' => 'Tokyo', 'description' => '']]);
    bts_check_same([ep_save($site, $mallory, $form), $stored()], ['', [$city, [$city, $city], ['https://ja.wikipedia.org/wiki/%E6%9D%B1%E4%BA%AC']]], 'The website, two links and featured work: the notice, and what is stored');
    $page = bts_request($site, '/profile/mallory', $guest)['body'];
    bts_check(substr_count($page, 'href="' . $city . '"') >= 2 && str_contains($page, 'href="https://ja.wikipedia.org/wiki/%E6%9D%B1%E4%BA%AC"'), 'The Profile links them');
    bts_check_same([ep_save($site, $mallory, ep_open($site, $mallory)), $stored()[0]], ['', $city], 'Saved again as it comes back, nothing changes');
    if (function_exists('idn_to_ascii')) {
        bts_check_same([ep_save($site, $mallory, ['website' => 'http://münchen.example:8080/straße'] + ep_open($site, $mallory)), $stored()[0]], ['', 'http://xn--mnchen-3ya.example:8080/stra%C3%9Fe'], 'A host with such letters');
    } else {
        bts_skip('A host with letters outside ASCII', 'PHP has no intl extension to write it with');
    }
    bts_check_same(ep_save($site, $mallory, ['website' => 'https://example.com/a b'] + ep_open($site, $mallory)), 'error: Enter a valid website url or leave it blank.', 'An address with a space is still refused');
    ep_save($site, $mallory, ep_rows(ep_rows(['website' => ''] + ep_open($site, $mallory), 'profile_links', []), 'featured_items', []));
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
    bts_check_same(ep_save($site, $alice, $again), 'warning: Profile saved. No photo was chosen for this text, so it was left out: “A new photo\'s text”.', 'Put right and saved: the notice');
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
    $newer = static fn(string $differs): string => 'error: Your Profile was changed after this page was opened, so nothing was saved. What you typed is still here. Press Save Profile again to put it over the newer Profile, which differs in: ' . $differs . '.';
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

    // Text typed for a photo another browser has replaced meanwhile.
    $computer = ep_open($site, $alice);
    ep_save($site, $phone, ep_open($site, $phone), ['profile_photo_files[0]' => ['r.png', 'image/png', ep_png(310, 200)]]);
    bts_check_same([ep_save($site, $alice, $computer), ep_save($site, $alice, array_replace($computer, ['profile_photos[0][caption]' => 'For the old photo'])), $stored()[3]], ['', 'warning: Profile saved. A photo was removed or replaced in another browser meanwhile, so this text for it was left out: “Tide”, “For the old photo”.', 'From the computer'], 'A photo replaced on the phone, and the older page saved without and with new text for it: the notices, and the stored caption');

    // A caption stored with another kind of line break, as an earlier version did, is still the same text.
    $photos = json_decode((string)bts_row($site, 'user_profiles', 'user_id = ?', [$ids['alice']], 'user_id')['profile_photos_json'], true);
    $photos[0]['caption'] = "Two\r\nlines";
    bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . 'user_profiles` SET profile_photos_json = ? WHERE user_id = ?')->execute([json_encode($photos), $ids['alice']]);
    $computer = ep_open($site, $alice);
    ep_save($site, $phone, ep_open($site, $phone), ['profile_photo_files[0]' => ['s.png', 'image/png', ep_png(320, 200)]]);
    bts_check_same(ep_save($site, $alice, $computer), '', 'A photo with a caption of two lines replaced on the phone, and the older page saved as it was: the notice');
});

bts_section('What a saved Profile left out', static function () use ($site, $ids, &$alice): void {
    $interests = array_map(static fn(int $n): string => 'Interest ' . $n, range(1, 15));
    $fields = ep_open($site, $alice);
    $row = max(array_map(static fn(string $name): int => preg_match('/^profile_photos\[(\d)\]/', $name, $match) === 1 ? (int)$match[1] : 0, array_keys($fields)));
    $notice = ep_save($site, $alice, array_replace($fields, ['interests' => implode("\r\n", $interests) . "\r\n" . str_repeat('y', 70), "profile_photos[$row][alt]" => 'A quay', "profile_photos[$row][caption]" => 'At <dawn>']));
    bts_check_same($notice, 'warning: Profile saved. A Profile has up to 12 interests, so these were left out: Interest 13, Interest 14, Interest 15, ' . str_repeat('y', 59) . '…. No photo was chosen for this text, so it was left out: “A quay”, “At <dawn>”.', '16 interests, and a caption without a photo: the notice');
    bts_check_same(json_decode((string)bts_row($site, 'user_profiles', 'user_id = ?', [$ids['alice']], 'user_id')['interests_json'], true), array_slice($interests, 0, 12), 'The interests stored');
    bts_check_same([ep_save($site, $alice, ep_open($site, $alice)), ep_notice(bts_request($site, '/account.php?section=profile', $alice)['body'])], ['', ''], 'Saved with nothing left out: the notice is "Profile saved." alone, and is said once');
});

bts_section('Featured work that isn\'t public any more', static function () use ($site, $pdo, $prefix, $ids, &$alice, &$guest): void {
    bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        bms_upsert_database_content(['slug' => 'field-notes', 'title' => 'Field notes', 'description' => '', 'body' => 'Notes.', 'date' => '2026-01-02', 'stream_created_at' => '2026-01-02 10:00:00'], 'published', 'field-notes.md', $arguments[0]);
        PHP, [$ids['owner']]);
    $post = static fn(string $set): int|false => $pdo->exec('UPDATE `' . $prefix . 'posts` SET ' . $set . " WHERE title = 'Field notes'");
    $featured = [['type' => 'stream', 'target' => 'field-notes', 'title' => 'My notes', 'description' => ''], ['type' => 'external', 'target' => 'https://work.example/', 'title' => 'Work', 'description' => '']];
    bts_check_same(ep_save($site, $alice, ep_rows(ep_open($site, $alice), 'featured_items', $featured)), '', 'A post and a link featured: the notice');
    $marked = static fn(string $html): array => array_map(static fn(DOMElement $note): string => trim($note->textContent), iterator_to_array(ep_xpath($html)->query('//form//*[@data-profile-featured-hidden]')));
    bts_check_same($marked(bts_request($site, '/account.php?section=profile', $alice)['body']), [], 'While the post is published, the marks in the form');
    $post("status = 'draft'");
    $page = bts_request($site, '/account.php?section=profile', $alice)['body'];
    bts_check_same($marked($page), ['Your Profile leaves this out: there is no published Stream post at this address now.'], 'Moved to Drafts: the marks in the form');
    $fields = array_replace(ep_fields($page) ?? [], ['about_markdown' => 'About, changed', 'featured_items[title][0]' => 'My older notes']);
    bts_check_same([ep_save($site, $alice, $fields), bts_row($site, 'user_profiles', 'user_id = ?', [$ids['alice']], 'user_id')['about_markdown']], ['', 'About, changed'], 'About changed, and the item\'s title: the notice, and About as stored');
    bts_check_same(array_column((array)json_decode((string)bts_row($site, 'user_profiles', 'user_id = ?', [$ids['alice']], 'user_id')['featured_items_json'], true), 'title'), ['My older notes', 'Work'], 'The Featured work stored');
    $profile = bts_request($site, '/profile/alice', $alice)['body'];
    bts_check(!str_contains($profile, 'My older notes') && str_contains($profile, 'https://work.example/'), 'The Profile leaves the draft out');
    bts_check_same(ep_save($site, $alice, array_replace($fields, ['featured_items[target][0]' => 'another-one'])), 'error: Choose a published Stream post for featured work.', 'Another post that isn\'t there, in its place: the notice');
    $post("status = 'published', slug = 'field-notes-2'");
    bts_check_same(ep_save($site, $alice, array_replace(ep_open($site, $alice), ['about_markdown' => 'Again'])), '', 'Published under another slug: the notice of a change to About');
    $post("slug = 'field-notes'");
    bts_check(str_contains(bts_request($site, '/profile/alice', $alice)['body'], 'My older notes'), 'Back at its address, the Profile shows it');
    $pdo->exec('DELETE FROM `' . $prefix . "posts` WHERE title = 'Field notes'");
});

bts_section('A sign-in that ended while Edit Profile was open', static function () use ($site, $pdo, $prefix, $ids): void {
    $folder = bts_site($site)['root'] . '/sessions';
    // The sign-in ends as a host's session cleanup ends it.
    $end = static function (array $jar) use ($folder): void {
        foreach ($jar as $value) {
            preg_match('/^[A-Za-z0-9,-]+$/', $value) === 1 && @unlink($folder . '/sess_' . $value);
        }
    };
    $login = static function (string $html): bool { return str_contains($html, 'name="action" value="login"'); };
    $signIn = static function (array &$jar, array $page, string $username) use ($site): array {
        $xpath = ep_xpath($page['body']);
        $form = $xpath->query('//form[.//input[@name="action"][@value="login"]]')->item(0);
        $value = static fn(string $name): string => (string)$xpath->query('.//input[@name="' . $name . '"]', $form)->item(0)?->getAttribute('value');
        return bts_request($site, '/account.php', $jar, ['csrf_token' => $value('csrf_token'), 'action' => 'login', 'return_to' => $value('return_to'), 'username' => $username, 'password' => BTS_OWNER_PASSWORD]);
    };
    $stored = static fn(): string => (string)(bts_row($site, 'user_profiles', 'user_id = ?', [$ids['alice']], 'user_id')['headline'] ?? '');
    bts_run($site, '$pdo->exec("DELETE FROM `{$prefix}throttle_hits`");');

    // Signed out.
    $jar = bts_login($site, 'alice');
    ep_save($site, $jar, array_replace(ep_open($site, $jar), ['headline' => 'Before']));
    $fields = ep_rows(array_replace(ep_open($site, $jar), ['headline' => 'Typed for an hour', 'about_markdown' => "One\r\nTwo"]), 'profile_links', [['label' => 'Added', 'url' => 'https://added.example/']]);
    $end($jar);
    $answer = ep_send($site, $jar, $fields, ['avatar' => ['p.png', 'image/png', ep_png(200, 200)]]);
    bts_check_same([$answer['status'], $login($answer['body']), ep_notice($answer['body'])], [403, true, 'warning: You are signed out, so your Profile was not saved. What you typed is kept: sign in again here, and Edit Profile shows it. A picture has to be chosen again.'], 'Save Profile, signed out: the answer, whether it has the sign-in form, and its notice');
    bts_check(!str_contains($answer['body'], 'Typed for an hour'), 'The sign-in page doesn\'t show what was typed');
    $wrong = $jar;
    $other = $signIn($wrong, $answer, 'mallory');
    $page = bts_request($site, '/account.php?section=profile', $wrong);
    bts_check($other['status'] === 302 && !str_contains($page['body'], 'Typed for an hour') && !str_contains($page['body'], 'kept'), 'Another account that signs in there doesn\'t see it');
    ep_save($site, $wrong, ep_open($site, $wrong));
    $again = bts_request($site, '/account.php', $wrong, ['csrf_token' => ep_open($site, $wrong)['csrf_token'], 'action' => 'login', 'return_to' => '/account.php?section=profile', 'username' => 'alice', 'password' => BTS_OWNER_PASSWORD]);
    bts_check_same([$again['status'], (ep_open($site, $wrong))['headline']], [302, 'Typed for an hour'], 'That account saves its own Profile, and the one that wrote it signs in: the answer, and the headline in Edit Profile');
    $answer = ep_send($site, $jar, $fields);
    $in = $signIn($jar, $answer, 'alice');
    bts_check_same([$in['status'], $in['location']], [302, '/account.php?section=profile'], 'Signed in again as the account that wrote it: the answer');
    $page = bts_request($site, '/account.php?section=profile', $jar);
    $kept = ep_fields($page['body']) ?? [];
    bts_check_same([$kept['headline'] ?? '', str_replace("\r\n", "\n", $kept['about_markdown'] ?? ''), $kept['profile_links[label][0]'] ?? '', ep_notice($page['body'])], ['Typed for an hour', "One\nTwo", 'Added', 'warning: What you typed before your sign-in ended is back, and not saved yet. Check it, then press Save Profile.'], 'Edit Profile then shows it');
    bts_check((ep_fields(bts_request($site, '/account.php?section=profile', $jar)['body']) ?? [])['headline'] === 'Typed for an hour' && (ep_fields(bts_request($site, '/account.php?section=profile&saved=1', $jar)['body']) ?? [])['headline'] === 'Before', 'It is there again when the page is opened again, and the saved Profile is a link away');
    bts_check_same([ep_save($site, $jar, $kept), $stored(), (ep_open($site, $jar))['headline']], ['', 'Typed for an hour', 'Typed for an hour'], 'Saved: the notice, what is stored, and Edit Profile after it');
    bts_check(!str_contains(bts_request($site, '/account.php?section=profile', $jar)['body'], 'is back'), 'Once it is saved, nothing is kept');

    // Signed in again by a remembered device.
    $jar = bts_login($site, 'alice', BTS_OWNER_PASSWORD, ['remember' => true]);
    $fields = array_replace(ep_open($site, $jar), ['headline' => 'Remembered']);
    $end(array_diff_key($jar, ['bms_remember' => 1]));
    $answer = ep_send($site, $jar, $fields);
    bts_check_same([$answer['status'], ep_notice($answer['body']), (ep_fields($answer['body']) ?? [])['headline'] ?? ''], [403, 'warning: Your sign-in had ended, so nothing was saved. You are signed in again, and what you typed is still here: press Save Profile again.', 'Remembered'], 'With a remembered device: the answer, its notice and the headline in the form');
    bts_check_same([ep_save($site, $jar, ep_fields($answer['body']) ?? []), $stored()], ['', 'Remembered'], 'Pressed again: the notice, and what is stored');

    // Another account's page, and pages that don't say whose they are.
    $mallory = bts_login($site, 'mallory');
    $answer = ep_send($site, $mallory, $fields);
    bts_check($answer['status'] === 403 && !str_contains($answer['body'], 'Remembered') && str_starts_with(ep_notice($answer['body']), 'error: Nothing was saved: this browser has been signed in again'), 'The page of another account, sent signed in: nothing of it is shown');
    foreach (['no account' => '', 'an account it made up' => $ids['alice'] . '.' . str_repeat('0', 64), 'another account\'s number' => $ids['mallory'] . strstr($fields['profile_account'], '.')] as $what => $account) {
        $guest = [];
        $answer = ep_send($site, $guest, ['profile_account' => $account] + $fields);
        bts_check($answer['status'] === 403 && str_starts_with(ep_notice($answer['body']), 'error: You are signed out, so your Profile was not saved. Your browser\'s Back button') && $guest === [], 'A page that names ' . $what . ', signed out: it says so, and no session keeps it');
    }
    $guest = [];
    $answer = ep_send($site, $guest, array_replace($fields, ['about_markdown' => str_repeat('a', 300000)]));
    bts_check($answer['status'] === 403 && $guest === [], 'Far more text than a Profile holds isn\'t kept');
    foreach ([['Origin: https://other.example'], ['Sec-Fetch-Site: cross-site']] as $headers) {
        $answer = ep_send($site, $mallory, $fields, [], $headers);
        bts_check($answer['status'] === 403 && trim($answer['body']) === 'Invalid request token.', 'A form from another site is refused (' . $headers[0] . ')');
    }
    bts_check_same($stored(), 'Remembered', 'What is stored after all of these');
    // Whatever the account's signature begins with.
    bts_check(bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/profiles.php';
        $read = [];
        foreach (range(1, 400) as $id) {
            $read[] = bms_profile_form_account(['account' => bms_profile_form_account_token($id)]) === $id;
        }
        bts_out(!in_array(false, $read, true));
        PHP) === true, 'A page\'s account is read from it for each of 400 accounts');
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

// Several PHP processes, so saves run at the same moment.
putenv('PHP_CLI_SERVER_WORKERS=4');
$site = bts_site_start(['source' => $source, 'php_ini' => ['opcache.enable=0'], 'accounts' => ['mallory' => 'commenter']]);
putenv('PHP_CLI_SERVER_WORKERS');
bts_section('Pictures saved at the same moment', static function () use ($site): void {
    $root = bts_site($site)['root'];
    $id = (int)bts_row($site, 'users', "username = 'mallory'")['id'];
    $files = static function () use ($root, $id): array {
        clearstatcache(true);
        $found = [];
        foreach (['avatars', 'profile-covers', 'profile-photos'] as $folder) {
            foreach (glob($root . '/media/{,_generated/}' . $folder . '/' . $id . '/*', GLOB_BRACE) ?: [] as $file) {
                $found[] = substr($file, strlen($root . '/'));
            }
        }
        return $found;
    };
    // An account's first pictures: another request makes the folder above the
    // account's at the very moment this one makes both.
    $picture = bts_temp_file('first', '.png');
    file_put_contents($picture, ep_png(300, 300, 40));
    foreach (['avatar' => 'avatars', 'cover' => 'profile-covers', 'photo' => 'profile-photos'] as $kind => $folder) {
        bts_expect(!is_dir($root . '/media/' . $folder), 'No account has a picture in ' . $folder . ' yet');
        $stored = bts_run($site, bts_folder_made_meanwhile_code() . <<<'PHP'
            require_once bms_root_path('app/profiles.php');
            $valid = ['tmp' => $arguments['file'], 'mime' => 'image/png', 'extension' => 'png', 'original_name' => 'p.png', 'size' => filesize($arguments['file'])];
            bts_folder_made_meanwhile(1);
            try {
                bts_out($arguments['kind'] === 'photo' ? bms_profile_photo_store_upload($valid, $arguments['id']) : bms_profile_image_store_upload($valid, $arguments['kind'], $arguments['id']));
            } catch (RuntimeException $e) {
                bts_out($e->getMessage());
            }
            PHP, ['file' => $picture, 'kind' => $kind, 'id' => $id]);
        bts_check(preg_match('#^media/' . $folder . '/' . $id . '/[a-z0-9-]+\.png$#D', (string)$stored) === 1 && is_file($root . '/' . $stored), 'The first ' . $kind . ' of an account, as another request makes ' . $folder . ', is stored (' . $stored . ')');
        bts_remove_tree($root . '/media/' . $folder);
        bts_remove_tree($root . '/media/_generated');
    }

    $jars = $forms = [];
    foreach (range(0, 3) as $browser) {
        $jars[$browser] = bts_login($site, 'mallory');
    }
    foreach (range(1, 3) as $round) {
        $sockets = [];
        // More pictures than a commenter has in an hour.
        bts_pdo()->exec('DELETE FROM `' . bts_site($site)['prefix'] . 'throttle_hits`');
        foreach ($jars as $browser => $jar) {
            $forms[$browser] = ep_open($site, $jars[$browser]);
        }
        foreach ($jars as $browser => $jar) {
            $sockets[] = bts_send($site, '/account.php?section=profile', $jar, $forms[$browser], ['avatar' => ['p.png', 'image/png', ep_png(300, 300, 40 * $browser)], 'cover_image' => ['c.png', 'image/png', ep_png(700, 300, 40 * $browser)]]);
        }
        $answers[] = array_column(array_map('bts_answer', $sockets), 'status');
    }
    bts_check_same($answers, array_fill(0, 3, array_fill(0, 4, 302)), 'Three times four saves at once, each with a picture and a cover: the answers');
    $picture = (string)bts_row($site, 'users', 'id = ?', [$id])['avatar_path'];
    $cover = (string)bts_row($site, 'user_profiles', 'user_id = ?', [$id], 'user_id')['cover_image_path'];
    $left = array_values(array_filter($files(), static fn(string $file): bool => !str_contains($file, pathinfo($picture, PATHINFO_FILENAME)) && !str_contains($file, pathinfo($cover, PATHINFO_FILENAME))));
    bts_check_same([is_file($root . '/' . $picture), is_file($root . '/' . $cover), $left], [true, true, []], 'The Profile\'s picture and cover are there, and other files left of the twelve saves');

    // Files an earlier version left, and a link that leads elsewhere.
    foreach (['avatars', '_generated/avatars', 'profile-photos'] as $folder) {
        is_dir($root . '/media/' . $folder . '/' . $id) || mkdir($root . '/media/' . $folder . '/' . $id, 0755, true);
        file_put_contents($root . '/media/' . $folder . '/' . $id . '/left-over.png', 'x');
    }
    is_dir($root . '/media/avatars/999') || mkdir($root . '/media/avatars/999', 0755, true);
    file_put_contents($root . '/media/avatars/999/another.png', 'x');
    symlink($root . '/media/avatars/999/another.png', $root . '/media/avatars/' . $id . '/link.png');
    $owner = bts_login($site);
    $fields = bts_form_fields(bts_request($site, '/admin/user-edit.php?id=' . $id, $owner)['body'], 'value="delete_user"');
    $answer = bts_request($site, '/admin/user-edit.php?id=' . $id, $owner, ['confirm_username' => 'mallory'] + $fields);
    bts_check_same([$answer['status'], bts_row($site, 'users', 'id = ?', [$id]), $files()], [302, [], []], 'The account deleted: the answer, its row, and the files in its picture folders');
    bts_check(is_file($root . '/media/avatars/999/another.png'), 'A file a link there led to stays');
});
bts_site_stop($site);

// A server with PHP's own limits: 2 MB for a file, 8 MB for a form.
$site = bts_site_start(['source' => $source, 'php_ini' => ['opcache.enable=0', 'upload_max_filesize=2M', 'post_max_size=8M'], 'accounts' => ['mallory' => 'commenter']]);
bts_section('Pictures larger than the server takes', static function () use ($site): void {
    $mallory = bts_login($site, 'mallory');
    // PNG images whose files are as large as asked, in a chunk no one reads.
    $image = static function (int $bytes): string {
        $png = ep_png(300, 200);
        $data = str_repeat('x', $bytes - strlen($png) - 12);
        return substr($png, 0, -12) . pack('N', strlen($data)) . 'prVt' . $data . pack('N', crc32('prVt' . $data)) . substr($png, -12);
    };
    $xpath = ep_xpath(bts_request($site, '/account.php?section=profile', $mallory)['body']);
    $limits = [];
    foreach (['cover_image', 'avatar', 'profile_photo_files[0]'] as $name) {
        $input = $xpath->query('//form//input[@name="' . $name . '"]')->item(0);
        $limits[$name] = $input instanceof DOMElement ? [$input->getAttribute('data-max-bytes'), $input->getAttribute('data-max-label')] : [];
    }
    bts_check_same($limits, ['cover_image' => ['2097152', '2 MB'], 'avatar' => ['2097152', '2 MB'], 'profile_photo_files[0]' => ['2097152', '2 MB']], 'The limits the fields give');
    $help = trim(preg_replace('/\s+/', ' ', (string)$xpath->query('//form')->item(0)?->textContent) ?? '');
    bts_check(substr_count($help, 'under 2 MB') === 3 && !str_contains($help, 'under 4 MB') && !str_contains($help, 'under 6 MB'), 'The text under each names 2 MB');
    foreach (['avatar' => 'Profile picture', 'cover_image' => 'Cover image', 'profile_photo_files[0]' => 'Profile photo'] as $name => $what) {
        $answer = ep_send($site, $mallory, array_replace(ep_open($site, $mallory), ['headline' => 'Typed']), [$name => ['big.png', 'image/png', $image(3 * 1048576)]]);
        bts_check_same([ep_notice($answer['body']), (ep_fields($answer['body']) ?? [])['headline'] ?? ''], ['error: ' . $what . ' is too large. Keep uploads under 2 MB.' . EP_CHOOSE_AGAIN, 'Typed'], $what . ' of 3 MB: the notice, and the headline');
    }
    $answer = ep_send($site, $mallory, ep_open($site, $mallory), ['avatar' => ['big.png', 'image/png', $image(3 * 1048576)], 'cover_image' => ['big.png', 'image/png', $image(6 * 1048576)]]);
    bts_check_same($answer['status'], 413, 'A form of 9 MB: the status');
    bts_check(preg_match('/^error: This form was too large for this server, so nothing was saved: it was 9(\.\d)? MB with its pictures, and the server takes 8 MB at once\. Choose smaller pictures, or save them one at a time\./', ep_notice($answer['body'])) === 1 && ep_fields($answer['body']) !== null, 'It says how large the form was and what the server takes, on Edit Profile (' . ep_notice($answer['body']) . ')');
    bts_check_same(ep_save($site, $mallory, ep_open($site, $mallory), ['avatar' => ['small.png', 'image/png', $image(1900000)]]), '', 'A picture of 1.9 MB: the notice');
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
