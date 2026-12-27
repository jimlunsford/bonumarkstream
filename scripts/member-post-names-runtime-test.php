<?php
/**
 * How a member's own pages name the owner's posts: HTTP regression test
 * (Work 81B).
 *
 * - My comments, on the account page, names the post of each comment and
 *   links to it only while that post is published. For one that was moved to
 *   Drafts or Trash, scheduled or deleted since, it says "Stream Post", and
 *   nothing of the post is in the page: not its title, old or new, its text
 *   or its address. The comment stays.
 * - Featured work on a Profile, and the list of posts the Profile form
 *   offers, name a post by the title its own page has, never its Internal
 *   title. A Page keeps its title, and an item the title the member typed.
 *
 * BMS_MEMBER_NAMES_TEST_SOURCE optionally selects the application tree to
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

$source = (string)getenv('BMS_MEMBER_NAMES_TEST_SOURCE') ?: dirname(__DIR__);

/** Send the composer's form; returns the new post's id. */
function mn_compose(string $site, array &$owner, array $fields): int
{
    $composer = bts_request($site, '/admin/stream-composer.php', $owner);
    $key = preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $composer['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
    $last = (int)(bts_row($site, 'posts', '1 = 1', [], 'id DESC')['id'] ?? 0);
    bts_request($site, '/admin/quick-post.php', $owner, $fields + ['csrf_token' => bts_token($composer['body']), 'composer_request_key' => $key, 'stream_submit_action' => 'publish', 'location_control_present' => '1']);
    $id = (int)(bts_row($site, 'posts', '1 = 1', [], 'id DESC')['id'] ?? 0);
    if ($id <= $last) {
        throw new RuntimeException('The composer saved no post.');
    }
    return $id;
}

/** Save the post in the full editor with $changes. */
function mn_save(string $site, array &$owner, int $id, array $changes): void
{
    bts_request($site, '/admin/edit.php?id=' . $id, $owner, array_merge(bts_form_fields(bts_request($site, '/admin/edit.php?id=' . $id, $owner)['body'], 'name="stream_title"'), $changes));
}

/** Run an Admin action, such as unpublish.php. */
function mn_act(string $site, array &$owner, string $script, array $fields): void
{
    bts_request($site, '/admin/' . $script, $owner, ['csrf_token' => bts_token(bts_request($site, '/admin/content.php', $owner)['body'])] + $fields);
}

/** The commenter's My comments: each entry's text, and its link or ''. */
function mn_mine(string $site, array &$reader): array
{
    $html = bts_request($site, '/account/', $reader)['body'];
    $section = preg_match('#<h2>My comments</h2>(.*?)</section>#s', $html, $match) === 1 ? $match[1] : '';
    preg_match_all('#<article class="account-activity-item">(.*?)</article>#s', $section, $entries);
    return array_map(static fn(string $entry): array => [trim((string)preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($entry), ENT_QUOTES, 'UTF-8'))), preg_match('/href="([^"]*)"/', $entry, $link) === 1 ? html_entity_decode($link[1]) : ''], $entries[1]);
}

$site = bts_site_start(['source' => $source, 'accounts' => ['reader' => 'commenter'], 'config' => ['comments_enabled' => '1', 'comments_default_status' => 'approved']]);
$owner = bts_login($site);
$reader = bts_login($site, 'reader');

bts_section('My comments names only published posts', static function () use ($site, &$owner, &$reader): void {
    $ways = [
        'Move to Drafts' => static function (int $id) use ($site, &$owner): void {
            mn_act($site, $owner, 'unpublish.php', ['post_id' => (string)$id]);
        },
        'the full editor, back to a draft' => static function (int $id) use ($site, &$owner): void {
            mn_act($site, $owner, 'unpublish.php', ['post_id' => (string)$id]);
            mn_save($site, $owner, $id, ['stream_title' => 'Kowalskifirm papers']);
        },
        'a schedule' => static function (int $id) use ($site, &$owner): void {
            mn_act($site, $owner, 'unpublish.php', ['post_id' => (string)$id]);
            mn_save($site, $owner, $id, ['stream_submit_action' => 'schedule', 'stream_scheduled_at' => gmdate('Y-m-d\TH:i', time() + 86400)]);
        },
        'Trash' => static function (int $id) use ($site, &$owner): void {
            mn_act($site, $owner, 'unpublish.php', ['post_id' => (string)$id]);
            mn_save($site, $owner, $id, ['body_markdown' => 'I was fired by Kowalskifirm today.']);
            mn_act($site, $owner, 'delete.php', ['post_id' => (string)$id, 'type' => 'draft']);
        },
        'Trash, straight from the Stream' => static function (int $id) use ($site, &$owner): void {
            mn_act($site, $owner, 'delete.php', ['post_id' => (string)$id, 'type' => 'published']);
        },
        'Delete for good' => static function (int $id) use ($site, &$owner): void {
            mn_act($site, $owner, 'delete.php', ['post_id' => (string)$id, 'type' => 'published']);
            mn_act($site, $owner, 'delete-permanent.php', ['trash_id' => (string)(bts_row($site, 'trash', 'post_id = ?', [$id])['id'] ?? 0), 'confirm_delete' => '1']);
        },
    ];
    $number = 0;
    foreach ($ways as $way => $take) {
        $word = 'Zebulon' . chr(97 + $number++);
        $id = mn_compose($site, $owner, ['stream_body' => 'Lunch with ' . $word . ' at noon.', 'stream_title' => 'Mine alone ' . $word]);
        $slug = (string)bts_row($site, 'posts', 'id = ?', [$id])['slug'];
        bts_pdo()->exec('DELETE FROM `' . bts_site($site)['prefix'] . 'throttle_hits`');
        $page = bts_request($site, '/comments.php?slug=' . $slug, $reader)['body'];
        bts_request($site, '/comments.php', $reader, ['csrf_token' => bts_token($page), 'slug' => $slug, 'body' => 'A comment, number ' . $number . '.'] + bts_form_fields($page, 'name="body"'));
        $entry = mn_mine($site, $reader)[0] ?? ['', ''];
        bts_expect(str_contains($entry[0], 'number ' . $number . '.'), 'A comment is in My comments');
        bts_check_same($entry, ['Lunch with ' . $word . ' at noon A comment, number ' . $number . '. Approved', '/stream/' . $slug . '/#comments'], 'While its post is out, the entry and its link');
        $take($id);
        mn_act($site, $owner, 'content.php', []);
        if ((string)(bts_row($site, 'posts', 'id = ?', [$id])['status'] ?? '') === 'draft' && $way === 'Move to Drafts') {
            mn_save($site, $owner, $id, ['body_markdown' => 'I was fired by Kowalskifirm today.']);
        }
        bts_check((string)(bts_row($site, 'posts', 'id = ?', [$id])['status'] ?? 'gone') !== 'published', 'The owner takes the post back: ' . $way);
        bts_check_same(mn_mine($site, $reader)[0] ?? null, ['Stream Post A comment, number ' . $number . '. Approved', ''], 'The entry then, without a link,');
        $html = bts_request($site, '/account/', $reader)['body'];
        $found = array_values(array_filter([$word, 'Kowalskifirm', $slug, 'fired', 'papers'], static fn(string $text): bool => stripos($html, $text) !== false));
        bts_check($found === [], 'Nothing of the post is in the page (' . (implode(', ', $found) ?: 'nothing') . ')');
    }
    // Back out, it is named again.
    $id = (int)bts_row($site, 'posts', "status = 'draft' AND slug LIKE '%zebulona%'")['id'];
    mn_act($site, $owner, 'publish.php', ['post_id' => (string)$id, 'type' => 'draft']);
    $entry = mn_mine($site, $reader)[count($ways) - 1] ?? ['', ''];
    bts_check(str_starts_with($entry[0], 'I was fired by Kowalskifirm today A comment, number 1.') && $entry[1] !== '', 'Published again, the post is named and linked as it reads now (' . implode(', ', $entry) . ')');
});

bts_section('Featured work never shows an Internal title', static function () use ($site, &$owner, &$reader): void {
    $posts = [
        'its text gives' => ['spring-notes', 'Notes on spring', mn_compose($site, $owner, ['stream_body' => 'Notes on spring.', 'stream_title' => 'For Kowalskifirm only', 'stream_slug' => 'spring-notes'])],
        'the owner typed for search' => ['summer-notes', 'Summer, "typed" & kept', mn_compose($site, $owner, ['stream_body' => 'Notes on summer.', 'stream_title' => 'Also Kowalskifirm', 'stream_seo_title' => 'Summer, "typed" & kept', 'stream_slug' => 'summer-notes'])],
        'an earlier version left blank' => ['autumn-notes', 'Notes on autumn', mn_compose($site, $owner, ['stream_body' => 'Notes on autumn.', 'stream_title' => 'Kowalskifirm again', 'stream_slug' => 'autumn-notes'])],
    ];
    $front = (array)json_decode((string)bts_row($site, 'posts', 'id = ?', [$posts['an earlier version left blank'][2]])['content_front_matter'], true);
    bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . 'posts` SET content_front_matter = ? WHERE id = ?')->execute([json_encode(['seo_title' => ''] + $front), $posts['an earlier version left blank'][2]]);
    $form = bts_form_fields(bts_request($site, '/admin/page-new.php', $owner)['body'], 'name="page_title"');
    bts_request($site, '/admin/page-new.php', $owner, array_merge($form, ['page_title' => 'About the harbor', 'body_markdown' => 'It has a lighthouse.', 'stream_submit_action' => 'publish']));

    $edit = bts_request($site, '/account/?section=profile', $reader)['body'];
    preg_match_all('/<option value="([^"]*)" label="([^"]*)"/', $edit, $listed);
    $listed = array_combine(array_map('html_entity_decode', $listed[1]), array_map(static fn(string $label): string => html_entity_decode($label, ENT_QUOTES, 'UTF-8'), $listed[2]));
    foreach ($posts as $where => [$slug, $title]) {
        bts_check_same($listed[$slug] ?? null, $title, 'The Profile form names a post by the title ' . $where . ':');
    }
    bts_check_same($listed['about-the-harbor'] ?? null, 'About the harbor', 'And a Page by its title:');
    bts_check(!str_contains($edit, 'For Kowalskifirm') && !str_contains($edit, 'Also Kowalskifirm') && !str_contains($edit, 'Kowalskifirm again'), 'No Internal title is in the form');

    $fields = bts_form_fields($edit, 'name="featured_items[type][]"');
    $fields = array_filter($fields, static fn(string $name): bool => !str_starts_with($name, 'featured_items'), ARRAY_FILTER_USE_KEY);
    $featured = ['type' => ['stream', 'stream', 'stream', 'page'], 'target' => ['spring-notes', 'summer-notes', 'autumn-notes', 'about-the-harbor'], 'title' => ['', '', '', ''], 'description' => ['', '', '', '']];
    $visitor = [];
    $shown = static function () use ($site, &$visitor): string {
        return html_entity_decode(bts_request($site, '/profile/reader/', $visitor)['body'], ENT_QUOTES, 'UTF-8');
    };
    bts_request($site, '/account.php?section=profile', $reader, $fields + ['featured_items' => $featured]);
    $stored = json_decode((string)(bts_row($site, 'user_profiles', 'user_id = (SELECT id FROM `' . bts_site($site)['prefix'] . "users` WHERE username = 'reader')", [], 'user_id ASC')['featured_items_json'] ?? ''), true);
    bts_check_same(array_column((array)$stored, 'title'), ['', '', '', ''], 'The form stores no title from its list:');
    $profile = $shown();
    foreach ($posts as $where => [$slug, $title]) {
        bts_check(str_contains($profile, $title) && str_contains($profile, '/stream/' . $slug . '/'), 'The public Profile names a featured post by the title ' . $where);
    }
    bts_check(str_contains($profile, 'About the harbor') && stripos($profile, 'kowalskifirm') === false, 'It names a Page by its title, and holds no Internal title');
    $featured['title'][0] = 'My favorite';
    // From the page as it is now: one opened before the first save is stopped once.
    $fields['profile_mark'] = bts_token(bts_request($site, '/account.php?section=profile', $reader)['body'], '', 'profile_mark');
    bts_request($site, '/account.php?section=profile', $reader, $fields + ['featured_items' => $featured]);
    bts_check(str_contains($shown(), 'My favorite') && !str_contains($shown(), 'Notes on spring'), 'A title the member typed is shown as typed');
});

bts_finish('Member post names HTTP regression test');
