<?php
/**
 * The like cookie is set only by liking: HTTP regression test (Work 55B).
 *
 * Viewing the home page, the stream, a post, or search results, and asking
 * which posts are liked, sets no bms_stream_like_key cookie. Liking a post
 * sets it, once, and the browser that liked the post is then shown it as
 * liked; another browser is not. The cookie is Secure when the web server
 * says the request is HTTPS, or a listed proxy says so in X-Forwarded-Proto,
 * and not over plain HTTP or with that header from another address.
 *
 * Asking which posts are liked names at most 100 posts a request, each
 * counted once; more is refused (Work 66C).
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
        bts_check(bts_set_cookie($response, 'bms_stream_like_key') === '', 'Viewing the ' . $label . ' sets no like cookie');
    }
    $visitor = [];
    $post = bts_request($site, '/stream/' . $slug . '/', $visitor);
    bts_check(lc_button_liked($post['body'], $slug) === false, 'The post shows a like button that is not pressed');
    $fresh = [];
    $status = bts_request($site, '/stream-like.php?slugs=' . $slug, $fresh);
    $data = json_decode($status['body'], true);
    bts_check($status['status'] === 200 && ($data['data'][$slug]['liked'] ?? null) === false, 'Asking which posts are liked answers that none are');
    bts_check(bts_set_cookie($status, 'bms_stream_like_key') === '', 'Asking which posts are liked sets no like cookie');
});

bts_section('Liking a post sets the like cookie', static function () use ($site, $slug): void {
    $visitor = [];
    $like = bts_request($site, '/stream-like.php', $visitor, ['slug' => $slug]);
    $data = json_decode($like['body'], true);
    bts_check($like['status'] === 200 && ($data['data']['liked'] ?? null) === true && (int)($data['data']['count'] ?? 0) === 1, 'Liking the post counts the like');
    $cookie = bts_set_cookie($like, 'bms_stream_like_key');
    bts_check(preg_match('/^[a-f0-9]{64};/', $cookie) === 1 && stripos($cookie, 'HttpOnly') !== false && stripos($cookie, 'SameSite=Lax') !== false, 'Liking sets the like cookie, HttpOnly and SameSite=Lax');
    bts_check(isset($visitor['bms_stream_like_key']), 'The browser keeps the like cookie');

    $post = bts_request($site, '/stream/' . $slug . '/', $visitor);
    bts_check(lc_button_liked($post['body'], $slug) === true, 'The browser that liked the post sees it as liked');
    bts_check(bts_set_cookie($post, 'bms_stream_like_key') === '', 'Viewing the post afterwards does not set the cookie again');
    $status = json_decode(bts_request($site, '/stream-like.php?slugs=' . $slug, $visitor)['body'], true);
    bts_check(($status['data'][$slug]['liked'] ?? null) === true, 'Asking which posts are liked answers that this one is');

    $other = [];
    $elsewhere = bts_request($site, '/stream/' . $slug . '/', $other);
    bts_check(lc_button_liked($elsewhere['body'], $slug) === false && bts_set_cookie($elsewhere, 'bms_stream_like_key') === '', 'Another browser sees the post as not liked, and gets no like cookie');
});

bts_section('Asking which posts are liked names at most 100 posts', static function () use ($site, $slug): void {
    $others = array_map(static fn(int $i): string => 'status-cap-' . $i, range(1, 100));
    $ask = static function (array $slugs) use ($site): array {
        $visitor = [];
        $response = bts_request($site, '/stream-like.php?slugs=' . rawurlencode(implode(',', $slugs)), $visitor);
        return [$response['status'], json_decode($response['body'], true)];
    };

    [$status, $answer] = $ask(array_merge([$slug], array_slice($others, 0, 99)));
    bts_check($status === 200 && count($answer['data'] ?? []) === 100 && (int)($answer['data'][$slug]['count'] ?? -1) === 1, 'Asking about 100 posts answers all 100 (HTTP ' . $status . ')');

    [$status, $answer] = $ask(array_merge([$slug], $others));
    bts_check($status === 400 && ($answer['ok'] ?? null) === false && !isset($answer['data']), 'Asking about 101 posts is refused (HTTP ' . $status . ')');
    bts_check(($answer['message'] ?? '') === 'Ask about at most 100 stream posts at a time.', 'The refusal says how many posts one request can name');

    [$status, $answer] = $ask(array_merge(array_fill(0, 150, $slug), array_slice($others, 0, 99)));
    bts_check($status === 200 && count($answer['data'] ?? []) === 100, 'A post named more than once counts once (HTTP ' . $status . ')');
});

bts_section('The like cookie is Secure only over HTTPS', static function () use ($source): void {
    // A request hook stands in for a web server that took the connection
    // over TLS: it sets PHP's HTTPS variable when the test asks.
    $hook = bts_temp_file('like-cookie-https-hook', '.php');
    file_put_contents($hook, "<?php\nif ((\$_SERVER['HTTP_X_TEST_SERVER_HTTPS'] ?? '') === 'on') {\n    \$_SERVER['HTTPS'] = 'on';\n}\n");
    $slug = 'like-cookie-https-post';
    $sites = [];
    foreach (['unlisted' => [], 'listed' => ['127.0.0.1']] as $key => $proxies) {
        $sites[$key] = bts_site_start(['source' => $source, 'request_hook' => $hook, 'config' => $proxies === [] ? [] : ['trusted_proxies' => $proxies]]);
        bts_run($sites[$key], <<<'PHP'
            $pdo->prepare('INSERT INTO `' . $prefix . "posts` (title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, date_published, content_hash, created_at, updated_at, published_at) VALUES ('Secure', ?, 'published', 'stream', '', 'A post to like.', '{}', 'Stream', 'stream', ?, '2026-03-01', 'x', '2026-03-01 09:00:00', '2026-03-01 09:00:00', '2026-03-01 09:00:00')")
                ->execute([$arguments['slug'], 'content/published/' . $arguments['slug'] . '.md']);
            PHP, ['slug' => $slug]);
    }
    $cases = [
        // [site, request headers, Secure expected, what it shows]
        ['unlisted', [], false, 'Over plain HTTP, the like cookie is not Secure'],
        ['unlisted', ['X-Test-Server-Https: on'], true, 'When the web server says HTTPS, the like cookie is Secure'],
        ['listed', ['X-Forwarded-Proto: https'], true, 'With X-Forwarded-Proto: https from a listed proxy, the like cookie is Secure'],
        ['unlisted', ['X-Forwarded-Proto: https'], false, 'With X-Forwarded-Proto: https from an address that is not listed, the like cookie is not Secure'],
    ];
    foreach ($cases as [$key, $headers, $secure, $label]) {
        $visitor = [];
        $like = bts_request($sites[$key], '/stream-like.php', $visitor, ['slug' => $slug], ['headers' => $headers]);
        $cookie = bts_set_cookie($like, 'bms_stream_like_key');
        $isSecure = preg_match('/;\s*secure(?:;|$)/i', $cookie) === 1;
        bts_check($like['status'] === 200 && $cookie !== '' && $isSecure === $secure, $label . ' (HTTP ' . $like['status'] . ($cookie === '' ? ', no like cookie' : ', ' . trim((string)preg_replace('/^[a-f0-9]{64}/', '', $cookie), '; ')) . ')');
    }
});

bts_finish('Like cookie test');
