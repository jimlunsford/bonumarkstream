<?php
/**
 * Remote API request handling (Work 66C), against a disposable site:
 *
 * - The token comes first: a request without a valid token is refused with
 *   401 whatever its body holds, and a token without the scope an endpoint
 *   always needs with 403, before the body is read. The scopes a post's
 *   body asks for are checked once it has been.
 *
 * Runs against a disposable install (scripts/fixtures/disposable-site.php).
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and
 * removed. Application files and the loopback HTTP server are temporary.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$site = bts_site_start([
    'config' => ['site_name' => 'API Requests Fixture', 'site_tagline' => 'API requests', 'remote_posting_enabled' => '1', 'remote_media_upload_enabled' => '1', 'remote_posting_direct_publish_enabled' => '1'],
]);
$prefix = bts_site($site)['prefix'];
$root = bts_site($site)['root'];

require $root . '/_bonumark_stream/app/api.php';
$pdo = bms_db();
$ownerId = (int)bts_row($site, 'users', "username = 'owner'")['id'];
$newToken = static function (string $name, array $scopes) use ($ownerId): string {
    $created = bms_api_create_token($name, $scopes, null, $ownerId);
    return (string)($created['plain_token'] ?? '');
};
$full = $newToken('Full probe', ['status:read', 'stream:read', 'stream:draft', 'stream:publish', 'media:upload']);
$draftOnly = $newToken('Draft probe', ['stream:draft']);
$statusOnly = $newToken('Status probe', ['status:read']);
$setting = static function (string $key, string $value) use ($pdo, $prefix): void {
    $pdo->prepare("INSERT INTO `{$prefix}settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$key, $value]);
};
// No limit of the API's is reached unless a section sets one.
$setting('remote_posting_rate_limit_per_minute', '600');

bts_expect(bts_site_answers($site) && strlen($full) > 30 && strlen($draftOnly) > 30 && strlen($statusOnly) > 30, 'Isolated loopback server starts and the tokens exist');
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

/**
 * A request to $path with $body; $bearer '' sends no Authorization header.
 * Returns the response with its decoded JSON.
 */
$request = static function (string $path, string $body, string $bearer, string $method = 'POST', string $contentType = 'application/json') use ($site): array {
    $cookies = [];
    $headers = $contentType !== '' ? ['Content-Type: ' . $contentType] : [];
    if ($bearer !== '') {
        $headers[] = 'Authorization: Bearer ' . $bearer;
    }
    $response = bts_request($site, $path, $cookies, null, ['method' => $method, 'body' => $body, 'headers' => $headers]);
    return $response + ['json' => json_decode((string)$response['body'], true)];
};
$json = static fn(string $path, array $payload, string $bearer): array => $request($path, (string)json_encode($payload, JSON_UNESCAPED_SLASHES), $bearer);
$code = static fn(array $response): string => (string)($response['json']['error']['code'] ?? '');
$answer = static fn(array $response): string => 'HTTP ' . $response['status'] . ($code($response) !== '' ? ' ' . $code($response) : '');
/** Check that $response is HTTP $status with $expectedCode. */
$expect = static function (string $label, array $response, int $status, string $expectedCode) use ($code, $answer): bool {
    return bts_check($response['status'] === $status && $code($response) === $expectedCode, $label . ' (' . $answer($response) . ', expected HTTP ' . $status . ' ' . $expectedCode . ')');
};

bts_section('The token is checked before the body is read', static function () use ($request, $json, $expect, $setting, $full, $draftOnly, $statusOnly): void {
    $unknown = 'bms_' . str_repeat('0', 40);
    // A body that is not JSON: each endpoint that reads one.
    foreach (['/api/v1/stream/posts', '/api/v1/media', '/api/v1/media/import'] as $path) {
        $expect('A request to ' . $path . ' without a token, whose body is not JSON, is refused for its token', $request($path, '{"content":', ''), 401, 'missing_bearer_token');
        $expect('A request to ' . $path . ' with an unknown token, whose body is not JSON, is refused for its token', $request($path, '{"content":', $unknown), 401, 'invalid_bearer_token');
        $expect('A request to ' . $path . ' with an empty body and no token is refused for its token', $request($path, '', ''), 401, 'missing_bearer_token');
    }

    // A body over the size limit: with a limit of 1 MB, posts take 1.6 MB and 512 KB
    // more, at least 2 MB; media take 1.6 MB, at least 2 MB; imports 32 KB.
    $setting('media_upload_limit_mb', '1');
    $big = '{"content":"' . str_repeat('a', 2700000) . '"}';
    $expect('A post body over the size limit with an unknown token is refused for its token', $request('/api/v1/stream/posts', $big, $unknown), 401, 'invalid_bearer_token');
    $expect('A media body over the size limit without a token is refused for its token', $request('/api/v1/media', $big, ''), 401, 'missing_bearer_token');
    $expect('An import body over the size limit with an unknown token is refused for its token', $request('/api/v1/media/import', '{"image_url":"' . str_repeat('a', 40000) . '"}', $unknown), 401, 'invalid_bearer_token');
    $setting('media_upload_limit_mb', '10');

    // A token without the scope the endpoint always needs is refused before its body is read.
    $expect('A media upload from a token without media:upload, whose body is not JSON, is refused for its scope', $request('/api/v1/media', '{"filename":', $statusOnly), 403, 'missing_scope');
    $expect('A media import from a token without media:upload, whose body is empty, is refused for its scope', $request('/api/v1/media/import', '', $draftOnly), 403, 'missing_scope');
    $expect('A post from a token without stream:draft, whose body is not JSON, is refused for its scope', $request('/api/v1/stream/posts', '{"content":', $statusOnly), 403, 'missing_scope');

    // With a valid token, the body is read and checked as before.
    $expect('A post from a valid token whose body is not JSON is refused for its body', $request('/api/v1/stream/posts', '{"content":', $full), 400, 'invalid_json');
    $expect('A media upload from a valid token with an empty JSON body is refused for its body', $request('/api/v1/media', '', $full), 400, 'missing_json_body');
    $expect('A media import from a valid token whose body is not JSON is refused for its body', $request('/api/v1/media/import', '[1', $full), 400, 'invalid_json');

    // The scopes a post's body asks for are checked once it has been read.
    $expect('A published post from a draft-only token is refused for its scope', $json('/api/v1/stream/posts', ['content' => 'Published probe', 'status' => 'published', 'confirm_publish' => true], $draftOnly), 403, 'missing_scope');
    $expect('A post that uploads media from a token without media:upload is refused for its scope', $json('/api/v1/stream/posts', ['content' => 'Upload probe', 'media_upload' => ['filename' => 'probe.png', 'content_base64' => 'AAAA']], $draftOnly), 403, 'missing_scope');
    $made = $json('/api/v1/stream/posts', ['content' => 'Draft probe'], $draftOnly);
    bts_check($made['status'] === 201 && !empty($made['json']['post']['post_id']), 'A draft from a draft-only token is created');
});

bts_finish('API request handling test');
