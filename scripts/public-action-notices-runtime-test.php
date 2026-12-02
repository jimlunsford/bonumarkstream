<?php
/**
 * Pin and Unpin from a public page show their message on that page: HTTP
 * regression test (Work 55B).
 *
 * The owner pins and unpins a Stream Post from its permalink and from a
 * search result. Each action returns to the page it was taken on, which
 * shows the message ("Pinned …", "Unpinned …"). The message is shown once:
 * it does not wait in the session for the next, unrelated Admin page.
 *
 * BMS_PUBLIC_NOTICES_TEST_SOURCE optionally selects the application tree to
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

$source = (string)getenv('BMS_PUBLIC_NOTICES_TEST_SOURCE') ?: dirname(__DIR__);

/** The text of each public notice on a page. */
function pan_notices(string $html): array
{
    if (preg_match('#<div class="stream-public-notices"[^>]*>(.*?)</div>#s', $html, $match) !== 1) {
        return [];
    }
    preg_match_all('#<p class="stream-public-notice[^"]*">(.*?)</p>#s', $match[1], $items);
    return array_map(static fn(string $text): string => html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8'), $items[1]);
}

/** The text of every Admin notice on a page. */
function pan_admin_notices(string $html): array
{
    preg_match_all('#<div class="flash notice [a-z]+"[^>]*>.*?<p>(.*?)</p>#s', $html, $items);
    return array_map(static fn(string $text): string => html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8'), $items[1]);
}

/**
 * Press the card's Pin or Unpin button on a page, as the browser does, and
 * follow the redirect. Returns the redirect location and the page it opens.
 */
function pan_press_pin(string $site, array &$owner, string $path): array
{
    $page = bts_request($site, $path, $owner);
    $fields = bts_form_fields($page['body'], 'stream-pin-form');
    $response = bts_request($site, '/admin/pin.php', $owner, $fields);
    if ($response['status'] !== 302) {
        throw new RuntimeException('Pin did not redirect (HTTP ' . $response['status'] . ').');
    }
    $location = $response['location'];
    $relative = str_starts_with($location, bts_site($site)['origin']) ? substr($location, strlen(bts_site($site)['origin'])) : $location;
    return ['location' => $relative, 'action' => (string)($fields['action'] ?? ''), 'page' => bts_request($site, $relative, $owner)];
}

$site = bts_site_start(['source' => $source]);
$owner = bts_login($site);

bts_section('A Stream Post to pin', static function () use ($site, &$owner): void {
    $composer = bts_request($site, '/admin/stream-composer.php', $owner);
    $key = preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $composer['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
    $response = bts_request($site, '/admin/quick-post.php', $owner, ['csrf_token' => bts_token($composer['body']), 'composer_request_key' => $key,
        'stream_body' => 'A notice test post about lighthouses.', 'stream_submit_action' => 'publish', 'stream_slug' => 'lighthouse-notice', 'stream_scheduled_at' => '']);
    bts_check(in_array($response['status'], [200, 302, 303], true), 'The composer publishes the post');
    bts_check((string)(bts_row($site, 'posts', 'slug = ?', ['lighthouse-notice'])['status'] ?? '') === 'published', 'The post is published');
    // Read the composer's own message, so it does not linger for a later page.
    bts_request($site, '/', $owner);
});

bts_section('Pin and Unpin on the permalink show their message there', static function () use ($site, &$owner): void {
    $pin = pan_press_pin($site, $owner, '/stream/lighthouse-notice/');
    bts_check($pin['action'] === 'pin', 'The permalink offers Pin to Stream');
    bts_check($pin['location'] === '/stream/lighthouse-notice/', 'Pin returns to the permalink');
    $notices = pan_notices($pin['page']['body']);
    bts_check(count($notices) === 1 && str_starts_with($notices[0], 'Pinned “'), 'The permalink shows the Pinned message');
    $admin = bts_request($site, '/admin/index.php', $owner);
    bts_check(!array_filter(pan_admin_notices($admin['body']), static fn(string $text): bool => str_contains($text, 'Pinned')), 'The next Admin page does not show the Pinned message again');

    $unpin = pan_press_pin($site, $owner, '/stream/lighthouse-notice/');
    bts_check($unpin['action'] === 'unpin', 'The permalink then offers Unpin from Stream');
    $notices = pan_notices($unpin['page']['body']);
    bts_check(count($notices) === 1 && str_starts_with($notices[0], 'Unpinned “'), 'The permalink shows the Unpinned message');
    $admin = bts_request($site, '/admin/index.php', $owner);
    bts_check(!array_filter(pan_admin_notices($admin['body']), static fn(string $text): bool => str_contains($text, 'Unpinned')), 'The next Admin page does not show the Unpinned message again');
});

bts_section('Pin on a search result shows its message on the results', static function () use ($site, &$owner): void {
    $pin = pan_press_pin($site, $owner, '/search.php?q=lighthouses');
    bts_check($pin['action'] === 'pin' && str_starts_with($pin['location'], '/search.php?q=lighthouses'), 'Pin returns to the search results');
    $notices = pan_notices($pin['page']['body']);
    bts_check(count($notices) === 1 && str_starts_with($notices[0], 'Pinned “'), 'The search results show the Pinned message');
    $admin = bts_request($site, '/admin/index.php', $owner);
    bts_check(!array_filter(pan_admin_notices($admin['body']), static fn(string $text): bool => str_contains($text, 'Pinned')), 'The next Admin page does not show the Pinned message again');
});

bts_section('Visitors never see the message', static function () use ($site): void {
    $visitor = [];
    $page = bts_request($site, '/stream/lighthouse-notice/', $visitor);
    bts_check($page['status'] === 200 && pan_notices($page['body']) === [] && !str_contains($page['body'], 'stream-public-notices'), 'A visitor sees the permalink without a notice area');
});

bts_finish('Public action notices test');
