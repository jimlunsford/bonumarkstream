<?php
/**
 * The headers of every JSON answer, and when an API token has expired,
 * against a disposable install (scripts/fixtures/disposable-site.php).
 *
 * Before Work 65G each JSON endpoint sent its own copy of the JSON headers,
 * and three places decided on their own whether an API token had expired.
 * Work 65G gave each one implementation. This test records what every caller
 * answered at Work 65F's merge (bf5ea7a) and checks it still answers exactly
 * that: the status, Content-Type, Cache-Control, Pragma and Expires of each
 * JSON answer, the API's answer to an expired, a current and an open-ended
 * token, the token states Remote Posting shows, and the active tokens
 * Security counts.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$site = bts_site_start([
    'config' => ['site_name' => 'JSON Answers Fixture', 'site_tagline' => 'JSON answers', 'remote_posting_enabled' => '1'],
]);
$root = bts_site($site)['root'];
bts_expect(bts_site_answers($site), 'Isolated loopback server starts');
$owner = bts_login($site);
$guest = [];
$token = bts_token(bts_request($site, '/admin/index.php', $owner)['body']);
bts_expect($token !== '', 'The Admin gives a form token');

/** What a JSON answer's caller sees of it. */
$answer = static function (array $response): array {
    $headers = ['status' => $response['status']];
    foreach (['Content-Type', 'Cache-Control', 'Pragma', 'Expires', 'X-Bonumark-Stream-Endpoint'] as $name) {
        $value = bts_header($response, $name);
        if ($value !== '') {
            // An Expires date changes with the clock; whether it is sent does not.
            $headers[$name] = $name === 'Expires' ? 'sent' : $value;
        }
    }
    return $headers;
};
$json = ['headers' => ['Accept: application/json']];

$expected = [
    'API status' => ['status' => 200, 'Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'],
    'Web cron while it is off' => ['status' => 404, 'Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store, private'],
    'Analytics collector while it is off' => ['status' => 204, 'Content-Type' => 'application/json; charset=UTF-8', 'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0', 'Pragma' => 'no-cache'],
    'Likes' => ['status' => 200, 'Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0', 'Pragma' => 'no-cache', 'X-Bonumark-Stream-Endpoint' => 'likes'],
    'Composer refusing an empty post' => ['status' => 422, 'Content-Type' => 'application/json; charset=UTF-8', 'Cache-Control' => 'no-store', 'Pragma' => 'no-cache', 'Expires' => 'sent'],
    'Export step that is no longer available' => ['status' => 200, 'Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0', 'Pragma' => 'no-cache', 'Expires' => 'sent'],
    'Autosave' => ['status' => 200, 'Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store, no-cache, must-revalidate', 'Pragma' => 'no-cache', 'Expires' => 'sent'],
    'Link preview without POST' => ['status' => 405, 'Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0', 'Pragma' => 'no-cache', 'Expires' => 'sent'],
    'Media picker' => ['status' => 200, 'Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store, no-cache, must-revalidate', 'Pragma' => 'no-cache', 'Expires' => 'sent'],
    'Nearby places without POST' => ['status' => 405, 'Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store', 'Pragma' => 'no-cache', 'Expires' => 'sent'],
    'Saving a place without one' => ['status' => 422, 'Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store', 'Pragma' => 'no-cache', 'Expires' => 'sent'],
    'Scheduled-task runner without POST' => ['status' => 405, 'Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store, private', 'Pragma' => 'no-cache', 'Expires' => 'sent'],
    'Quick edit of an unknown post' => ['status' => 404, 'Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0', 'Pragma' => 'no-cache', 'Expires' => 'sent'],
    'Move to trash of an unknown post' => ['status' => 404, 'Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0', 'Pragma' => 'no-cache', 'Expires' => 'sent'],
];
$actual = [
    'API status' => bts_request($site, '/api/v1/status', $guest),
    'Web cron while it is off' => bts_request($site, '/api/v1/cron', $guest),
    'Analytics collector while it is off' => bts_request($site, '/analytics.php', $guest, ['path' => '/']),
    'Likes' => bts_request($site, '/stream-like.php?slugs=', $guest),
    'Composer refusing an empty post' => bts_request($site, '/admin/quick-post.php', $owner, ['csrf_token' => $token, 'body_markdown' => '', 'stream_submit_action' => 'draft'], $json),
    'Export step that is no longer available' => bts_request($site, '/admin/export.php', $owner, ['csrf_token' => $token, 'export_action' => 'continue', 'export_token' => 'gone'], $json),
    'Autosave' => bts_request($site, '/admin/autosave.php?key=json-answers', $owner),
    'Link preview without POST' => bts_request($site, '/admin/link-preview.php', $owner),
    'Media picker' => bts_request($site, '/admin/media-picker.php', $owner),
    'Nearby places without POST' => bts_request($site, '/admin/places-nearby.php', $owner),
    'Saving a place without one' => bts_request($site, '/admin/places-save.php', $owner, ['csrf_token' => $token]),
    'Scheduled-task runner without POST' => bts_request($site, '/admin/scheduled-runner.php', $owner),
    'Quick edit of an unknown post' => bts_request($site, '/admin/stream-quick-edit.php', $owner, ['csrf_token' => $token, 'post_id' => '999999']),
    'Move to trash of an unknown post' => bts_request($site, '/admin/stream-trash.php', $owner, ['csrf_token' => $token, 'post_id' => '999999'], $json),
];
foreach ($expected as $label => $headers) {
    bts_check_same($answer($actual[$label]), $headers, $label . "'s headers");
}

bts_section('When an API token has expired', static function () use ($site, &$owner, &$guest, $root): void {
    $pdo = bts_pdo();
    $prefix = bts_site($site)['prefix'];
    require_once $root . '/_bonumark_stream/app/api.php';
    $tokens = [];
    foreach (['expired' => '2000-01-01 00:00:00', 'current' => '2099-01-01 00:00:00', 'open-ended' => null] as $name => $expiresAt) {
        $created = bms_api_create_token('JSON answers ' . $name, ['status:read'], $expiresAt, 1);
        $tokens[$name] = (string)$created['plain_token'];
    }
    foreach (['expired' => 401, 'current' => 200, 'open-ended' => 200] as $name => $status) {
        $response = bts_request($site, '/api/v1/status', $guest, null, ['headers' => ['Authorization: Bearer ' . $tokens[$name]]]);
        bts_check_same($response['status'], $status, 'The API answer to the ' . $name . ' token');
    }
    $remote = bts_request($site, '/admin/remote-posting.php', $owner);
    preg_match_all('#<strong>JSON answers ([a-z-]+)</strong>.*?<span class="static-pill [a-z]+">([A-Z]+)</span>#s', $remote['body'], $states, PREG_SET_ORDER);
    $shown = [];
    foreach ($states as $state) {
        $shown[$state[1]] = $state[2];
    }
    ksort($shown);
    bts_check_same($shown, ['current' => 'ACTIVE', 'expired' => 'EXPIRED', 'open-ended' => 'ACTIVE'], 'The token states Remote Posting shows');
    $security = bts_request($site, '/admin/security.php', $owner);
    bts_check_same(preg_match('#with <strong>(\d+)</strong> active token#', $security['body'], $count) === 1 ? (int)$count[1] : null, 2, 'The active tokens Security counts');
    $pdo->exec("DELETE FROM `{$prefix}api_tokens` WHERE token_name LIKE 'JSON answers %'");
});

bts_finish('JSON answers');
