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

$source = rtrim((string)(getenv('BMS_EDIT_PROFILE_TEST_SOURCE') ?: ''), '/') ?: null;
$site = bts_site_start(['source' => $source, 'php_ini' => ['opcache.enable=0'], 'accounts' => ['mallory' => 'commenter', 'alice' => 'commenter']]);
$prefix = bts_site($site)['prefix'];
$pdo = bts_pdo();
$owner = bts_login($site);
$mallory = bts_login($site, 'mallory');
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
bts_finish('Edit Profile test');
