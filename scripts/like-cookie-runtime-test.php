<?php
/**
 * The like cookie is set only by liking: HTTP regression test (Work 55B).
 *
 * Viewing the home page, the stream, a post, or search results, and asking
 * which posts are liked, sets no bms_stream_like_key cookie. Liking a post
 * sets it, once, and the browser that liked the post is then shown it as
 * liked; another browser is not.
 *
 * BMS_LIKE_COOKIE_TEST_SOURCE optionally selects the application tree to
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

$source = (string)getenv('BMS_LIKE_COOKIE_TEST_SOURCE') ?: dirname(__DIR__);
$site = bts_site_start(['source' => $source]);
$slug = 'like-cookie-post';

// The owner publishes one Stream Post through the composer.
$owner = bts_login($site);
$composer = bts_request($site, '/admin/stream-composer.php', $owner);
$requestKey = preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $composer['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
bts_request($site, '/admin/quick-post.php', $owner, ['csrf_token' => bts_token($composer['body']), 'composer_request_key' => $requestKey, 'stream_body' => 'A post to like.', 'stream_submit_action' => 'publish', 'stream_slug' => $slug, 'stream_scheduled_at' => '']);

/** The like cookie a response sets, or '' when it sets none. */
function lc_like_cookie(array $response): string
{
    foreach ($response['headers'] as $line) {
        if (preg_match('/^Set-Cookie:\s*bms_stream_like_key=([^;]*)(.*)$/i', $line, $match) === 1) {
            return $match[1] . $match[2];
        }
    }
    return '';
}

/** Whether the post's like button on $html shows it as liked: true, false, or null without a button. */
function lc_button_liked(string $html, string $slug): ?bool
{
    if (preg_match('/<button[^>]*data-like-slug="' . preg_quote($slug, '/') . '"[^>]*>/', $html, $match) !== 1) {
        return null;
    }
    return str_contains($match[0], 'aria-pressed="true"');
}

bts_section('Viewing pages sets no like cookie', static function () use ($site, $slug): void {
    $pages = ['home page' => '/', 'stream' => '/stream/', 'post' => '/stream/' . $slug . '/', 'search page' => '/search?q=like'];
    foreach ($pages as $label => $path) {
        $visitor = [];
        $response = bts_request($site, $path, $visitor);
        bts_check($response['status'] === 200, 'The ' . $label . ' opens');
        bts_check(lc_like_cookie($response) === '', 'Viewing the ' . $label . ' sets no like cookie');
    }
    $visitor = [];
    $post = bts_request($site, '/stream/' . $slug . '/', $visitor);
    bts_check(lc_button_liked($post['body'], $slug) === false, 'The post shows a like button that is not pressed');
    $fresh = [];
    $status = bts_request($site, '/stream-like.php?slugs=' . $slug, $fresh);
    $data = json_decode($status['body'], true);
    bts_check($status['status'] === 200 && ($data['data'][$slug]['liked'] ?? null) === false, 'Asking which posts are liked answers that none are');
    bts_check(lc_like_cookie($status) === '', 'Asking which posts are liked sets no like cookie');
});

bts_section('Liking a post sets the like cookie', static function () use ($site, $slug): void {
    $visitor = [];
    $like = bts_request($site, '/stream-like.php', $visitor, ['slug' => $slug]);
    $data = json_decode($like['body'], true);
    bts_check($like['status'] === 200 && ($data['data']['liked'] ?? null) === true && (int)($data['data']['count'] ?? 0) === 1, 'Liking the post counts the like');
    $cookie = lc_like_cookie($like);
    bts_check(preg_match('/^[a-f0-9]{64};/', $cookie) === 1 && stripos($cookie, 'HttpOnly') !== false && stripos($cookie, 'SameSite=Lax') !== false, 'Liking sets the like cookie, HttpOnly and SameSite=Lax');
    bts_check(isset($visitor['bms_stream_like_key']), 'The browser keeps the like cookie');

    $post = bts_request($site, '/stream/' . $slug . '/', $visitor);
    bts_check(lc_button_liked($post['body'], $slug) === true, 'The browser that liked the post sees it as liked');
    bts_check(lc_like_cookie($post) === '', 'Viewing the post afterwards does not set the cookie again');
    $status = json_decode(bts_request($site, '/stream-like.php?slugs=' . $slug, $visitor)['body'], true);
    bts_check(($status['data'][$slug]['liked'] ?? null) === true, 'Asking which posts are liked answers that this one is');

    $other = [];
    $elsewhere = bts_request($site, '/stream/' . $slug . '/', $other);
    bts_check(lc_button_liked($elsewhere['body'], $slug) === false && lc_like_cookie($elsewhere) === '', 'Another browser sees the post as not liked, and gets no like cookie');
});

bts_finish('Like cookie test');
