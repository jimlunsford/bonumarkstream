<?php
/**
 * Remote API request handling (Work 66C), against a disposable site:
 *
 * - The token comes first: a request without a valid token is refused with
 *   401 whatever its body holds, and a token without the scope an endpoint
 *   always needs with 403, before the body is read. The scopes a post's
 *   body asks for are checked once it has been.
 * - The audit log records only requests with a token that matches an active
 *   token, none while the API is off, and removes rows after 90 days. A
 *   post request that ends in the general 500 is recorded as one refused
 *   with the API's own answer is: remote_draft_error, remote_publish_error
 *   or remote_schedule_error, with the code server_error (Work 66F).
 * - The rate limit counts each endpoint once, however its address is
 *   spelled.
 * - An idempotency key still processing past its expiry is free again.
 * - A post is checked whole before its embedded media is stored, so a
 *   refused post stores none, and embeds at most four items inline, as in
 *   a gallery.
 * - Brackets in alt text are written as parentheses in the Markdown the API
 *   writes, so the image shows; the media item keeps its alt text.
 * - Without media:read, a token's media reference fields name only media it
 *   uploaded itself: any other item is refused as one that does not exist.
 *   An image in its content still names any library file by its /media/
 *   address or stored file name, as docs/API.md says (Work 66H).
 * - With direct publishing off, a post with no status is saved as a draft,
 *   and a request to publish or schedule one is refused with
 *   remote_publish_disabled, as Admin's help says (Work 66D).
 * - A post's location is read back as the post shows it: the display mode
 *   and its labels, and nothing else of the place, not its category
 *   (Work 66H).
 * - A status check is recorded once its answer is built: one whose answer
 *   ends in the general 500 is recorded as status_check_error, not as a
 *   success. A repeated post request that gets its stored answer is
 *   recorded as idempotency_replay, as a success or a failure as that
 *   answer was (Work 68).
 * - content_hash is an HMAC-SHA-256 of the hash stored for the post, keyed
 *   from the security salt, and changes when the post changes. On a site
 *   without a usable salt the key is empty, as docs/API.md says (Work 66H).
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
    // A section rewrites config.php for one request: the server reads it
    // again at once, with no compiled copy kept.
    'php_ini' => ['opcache.enable=0'],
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
$full = $newToken('Full probe', ['status:read', 'stream:read', 'stream:draft', 'stream:publish', 'media:upload', 'media:read']);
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

// First, while no request has counted against the client address on any endpoint.
bts_section('The rate limit counts each endpoint once, however its address is spelled', static function () use ($request, $setting, $newToken): void {
    $limited = $newToken('Limit probe', ['status:read', 'stream:read']);
    // The spellings of the status endpoint this server answers: without a token, the
    // endpoint answers each without counting it.
    $spellings = [];
    foreach (['/api/v1/status', '/api/v1/status/', '/api/v1/status.php', '/api/v1/%73tatus', '/api/v1/Status', '/index.php?__bonumark_route=api_status', '/?__bonumark_route=api_status'] as $spelling) {
        $probe = $request($spelling, '', '', 'GET', '');
        if ($probe['status'] === 200 && ($probe['json']['api'] ?? '') === 'bonumark-stream') {
            $spellings[] = $spelling;
        }
    }
    bts_expect(count($spellings) >= 3, 'The status endpoint answers several spellings of its address (' . implode(', ', $spellings) . ')');

    $setting('remote_posting_rate_limit_per_minute', '5');
    $accepted = 0;
    $refused = 0;
    foreach ($spellings as $spelling) {
        for ($i = 0; $i < 3; $i++) {
            $answer = $request($spelling, '', $limited, 'GET', '');
            $accepted += $answer['status'] === 200 ? 1 : 0;
            $refused += $answer['status'] === 429 ? 1 : 0;
        }
    }
    bts_check($accepted === 5 && $refused === 3 * count($spellings) - 5, 'With a limit of 5 a minute, ' . (3 * count($spellings)) . ' status checks through ' . count($spellings) . ' spellings take 5 (' . $accepted . ' taken, ' . $refused . ' refused)');
    $read = $request('/api/v1/stream/posts', '', $limited, 'GET', '');
    bts_check($read['status'] === 200, 'Another endpoint keeps its own limit (HTTP ' . $read['status'] . ')');
    $setting('remote_posting_rate_limit_per_minute', '600');
});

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

bts_section('The audit log records only requests with a matching token, for 90 days', static function () use ($pdo, $prefix, $request, $json, $setting, $full): void {
    $rows = static fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}api_audit_log`")->fetchColumn();
    $unknown = 'bms_' . str_repeat('1', 40);

    $before = $rows();
    for ($i = 0; $i < 3; $i++) {
        $json('/api/v1/stream/posts', ['content' => 'No token'], '');
        $json('/api/v1/stream/posts', ['content' => 'Unknown token'], $unknown);
        $request('/api/v1/status', '', $unknown, 'GET', '');
        $request('/api/v1/media', '', '');
    }
    $added = $rows() - $before;
    bts_check($added === 0, 'Requests without a token, or with one that matches no token, add no audit row (' . $added . ' added)');

    $setting('remote_posting_enabled', '0');
    $before = $rows();
    for ($i = 0; $i < 3; $i++) {
        $request('/api/v1/status', '', $unknown, 'GET', '');
        $request('/api/v1/status', '', $full, 'GET', '');
        $json('/api/v1/stream/posts', ['content' => 'API off'], $full);
    }
    $added = $rows() - $before;
    bts_check($added === 0, 'Requests while the API is off add no audit row (' . $added . ' added)');
    $setting('remote_posting_enabled', '1');

    $before = $rows();
    $checked = $request('/api/v1/status', '', $full, 'GET', '');
    $latest = $pdo->query("SELECT t.token_name, l.event FROM `{$prefix}api_audit_log` l JOIN `{$prefix}api_tokens` t ON t.id = l.token_id ORDER BY l.id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
    bts_check($checked['status'] === 200 && $rows() === $before + 1 && ($latest['token_name'] ?? '') === 'Full probe' && ($latest['event'] ?? '') === 'status_check',
        'A request with a valid token is recorded under its token (' . json_encode($latest) . ')');

    // Rows older than 90 days are removed when a row is recorded; younger ones stay.
    $tokenId = (int)$pdo->query("SELECT id FROM `{$prefix}api_tokens` WHERE token_name = 'Full probe'")->fetchColumn();
    $insert = $pdo->prepare("INSERT INTO `{$prefix}api_audit_log` (token_id, event, method, route, status_code, success, message, created_at) VALUES (?, ?, 'GET', '/api/v1/status', 200, 1, 'Age fixture', DATE_SUB(NOW(), INTERVAL ? DAY))");
    foreach ([['aged_91', 91], ['aged_120', 120], ['aged_89', 89]] as [$event, $days]) {
        $insert->execute([$tokenId, $event, $days]);
    }
    // Nothing but a new entry removes them: requests that record nothing,
    // as while the API is off, leave them, and Recent API activity, which
    // reads bms_api_recent_audit_log(), still lists them (Work 66H).
    $json('/api/v1/stream/posts', ['content' => 'No token'], '');
    $setting('remote_posting_enabled', '0');
    $request('/api/v1/status', '', $full, 'GET', '');
    $setting('remote_posting_enabled', '1');
    $listed = array_values(array_filter(array_map(static fn(array $entry): string => (string)($entry['event'] ?? ''), bms_api_recent_audit_log(100)), static fn(string $event): bool => str_starts_with($event, 'aged')));
    sort($listed);
    bts_check($listed === ['aged_120', 'aged_89', 'aged_91'], 'Until an entry is recorded, rows older than 90 days stay, and Recent API activity\'s list holds them (' . implode(', ', $listed) . ')');
    $request('/api/v1/status', '', $full, 'GET', '');
    $aged = $pdo->query("SELECT event FROM `{$prefix}api_audit_log` WHERE event LIKE 'aged%' ORDER BY event")->fetchAll(PDO::FETCH_COLUMN) ?: [];
    bts_check($aged === ['aged_89'], 'Recording a request removes the rows older than 90 days and keeps the younger (left: ' . implode(', ', $aged) . ')');
});

bts_section('A post request that ends in the general 500 is in the audit log', static function () use ($pdo, $prefix, $json, $full): void {
    $row = static function (string $requestId) use ($pdo, $prefix): array {
        $statement = $pdo->prepare("SELECT event, success, status_code, message FROM `{$prefix}api_audit_log` WHERE request_id = ? ORDER BY id DESC");
        $statement->execute([$requestId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC) ?: [];
    };
    $show = static fn(array $rows): string => json_encode($rows, JSON_UNESCAPED_SLASHES) ?: '';

    // An answer of the API's own is recorded as before.
    $refusedId = 'audit-refused-' . bin2hex(random_bytes(4));
    $refused = $json('/api/v1/stream/posts', ['content' => '', 'client_request_id' => $refusedId], $full);
    $rows = $row($refusedId);
    bts_check($refused['status'] === 422 && count($rows) === 1 && $rows[0]['event'] === 'remote_draft_error' && (int)$rows[0]['success'] === 0 && (int)$rows[0]['status_code'] === 422 && $rows[0]['message'] === 'content_required',
        'A draft refused with 422 content_required is recorded as remote_draft_error, as before (' . $show($rows) . ')');

    // Without its post_terms table the site saves each post, then fails to link it to its category.
    foreach ([
        'remote_draft_error' => ['label' => 'A draft', 'fields' => []],
        'remote_publish_error' => ['label' => 'A post to publish', 'fields' => ['status' => 'published', 'confirm_publish' => true]],
        'remote_schedule_error' => ['label' => 'A post to schedule', 'fields' => ['status' => 'scheduled', 'scheduled_at' => '2099-01-01T09:00']],
    ] as $event => $case) {
        $requestId = 'audit-500-' . bin2hex(random_bytes(4));
        $pdo->exec("RENAME TABLE `{$prefix}post_terms` TO `{$prefix}post_terms_away`");
        try {
            $failed = $json('/api/v1/stream/posts', ['content' => $case['label'] . ' that ends in the general 500.', 'client_request_id' => $requestId] + $case['fields'], $full);
        } finally {
            $pdo->exec("RENAME TABLE `{$prefix}post_terms_away` TO `{$prefix}post_terms`");
        }
        $rows = $row($requestId);
        bts_check($failed['status'] === 500 && ($failed['json']['error']['code'] ?? '') === 'server_error'
            && count($rows) === 1 && $rows[0]['event'] === $event && (int)$rows[0]['success'] === 0 && (int)$rows[0]['status_code'] === 500 && $rows[0]['message'] === 'server_error',
            $case['label'] . ' that ends in 500 server_error is recorded as ' . $event . ' with code server_error (HTTP ' . $failed['status'] . ', ' . $show($rows) . ')');
        $last = [$requestId, ['content' => $case['label'] . ' that ends in the general 500.', 'client_request_id' => $requestId] + $case['fields']];
    }

    // Its client_request_id is its idempotency key, so the same request sent
    // again gets the stored 500: recorded as idempotency_replay, with the
    // stored status, and as the failure that answer was.
    [$requestId, $payload] = $last;
    $again = $json('/api/v1/stream/posts', $payload, $full);
    $rows = $row($requestId);
    bts_check($again['status'] === 500 && count($rows) === 2 && $rows[0]['event'] === 'idempotency_replay' && (int)$rows[0]['success'] === 0 && (int)$rows[0]['status_code'] === 500,
        'The same request sent again gets the stored 500, recorded as idempotency_replay with status 500 and shown as a failure (HTTP ' . $again['status'] . ', ' . $show($rows) . ')');

    // A replayed success is recorded as a success.
    $savedId = 'audit-saved-' . bin2hex(random_bytes(4));
    $saved = $json('/api/v1/stream/posts', ['content' => 'A draft sent twice.', 'client_request_id' => $savedId], $full);
    $savedAgain = $json('/api/v1/stream/posts', ['content' => 'A draft sent twice.', 'client_request_id' => $savedId], $full);
    $rows = $row($savedId);
    bts_check($saved['status'] === 201 && $savedAgain['status'] === 201 && count($rows) === 2 && $rows[0]['event'] === 'idempotency_replay' && (int)$rows[0]['success'] === 1 && (int)$rows[0]['status_code'] === 201,
        'A draft request sent again gets the stored 201, recorded as idempotency_replay with status 201 and shown as a success (HTTP ' . $savedAgain['status'] . ', ' . $show($rows) . ')');
});

bts_section('A status check is recorded once its answer is built', static function () use ($root, $pdo, $prefix, $request, $statusOnly): void {
    $tokenId = (int)$pdo->query("SELECT id FROM `{$prefix}api_tokens` WHERE token_name = 'Status probe'")->fetchColumn();
    $rows = static function (int $after) use ($pdo, $prefix, $tokenId): array {
        $statement = $pdo->prepare("SELECT event, success, status_code, message FROM `{$prefix}api_audit_log` WHERE token_id = ? AND id > ? ORDER BY id");
        $statement->execute([$tokenId, $after]);
        return $statement->fetchAll(PDO::FETCH_ASSOC) ?: [];
    };
    $lastId = static fn(): int => (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM `{$prefix}api_audit_log`")->fetchColumn();
    $show = static fn(array $list): string => json_encode($list, JSON_UNESCAPED_SLASHES) ?: '';

    $before = $lastId();
    $checked = $request('/api/v1/status', '', $statusOnly, 'GET', '');
    $list = $rows($before);
    bts_check($checked['status'] === 200 && count($list) === 1 && $list[0]['event'] === 'status_check' && (int)$list[0]['success'] === 1 && (int)$list[0]['status_code'] === 200,
        'A status check that is answered is recorded once, as status_check with status 200 (HTTP ' . $checked['status'] . ', ' . $show($list) . ')');

    // The answer reads settings and the version. Here one of its settings
    // cannot be read as text, so building the answer ends in the general
    // 500 once the token has been checked.
    $configPath = $root . '/_bonumark_stream/config.php';
    $config = (string)file_get_contents($configPath);
    $stored = $pdo->query("SELECT setting_value FROM `{$prefix}settings` WHERE setting_key = 'remote_posting_default_status'")->fetchColumn();
    $pdo->exec("DELETE FROM `{$prefix}settings` WHERE setting_key = 'remote_posting_default_status'");
    file_put_contents($configPath, preg_replace('/^return\s/m', "\$bmsConfig = ", $config, 1) . "\n\$bmsConfig['remote_posting_default_status'] = new stdClass();\nreturn \$bmsConfig;\n");
    try {
        $before = $lastId();
        $failed = $request('/api/v1/status', '', $statusOnly, 'GET', '');
        $list = $rows($before);
    } finally {
        file_put_contents($configPath, $config);
        if ($stored !== false) {
            $pdo->prepare("INSERT INTO `{$prefix}settings` (setting_key, setting_value, updated_at) VALUES ('remote_posting_default_status', ?, UTC_TIMESTAMP())")->execute([(string)$stored]);
        }
    }
    bts_check($failed['status'] === 500 && ($failed['json']['error']['code'] ?? '') === 'server_error'
        && count($list) === 1 && $list[0]['event'] === 'status_check_error' && (int)$list[0]['success'] === 0 && (int)$list[0]['status_code'] === 500 && $list[0]['message'] === 'server_error',
        'A status check whose answer ends in 500 server_error is recorded once, as status_check_error with code server_error, and not as a success (HTTP ' . $failed['status'] . ', ' . $show($list) . ')');
    $after = $request('/api/v1/status', '', $statusOnly, 'GET', '');
    bts_check($after['status'] === 200, 'Once the setting reads again, the status check is answered (HTTP ' . $after['status'] . ')');
});

bts_section('An idempotency key still processing past its expiry is free again', static function () use ($site, $pdo, $prefix, $request, $full): void {
    $tokenId = (int)$pdo->query("SELECT id FROM `{$prefix}api_tokens` WHERE token_name = 'Full probe'")->fetchColumn();
    $route = bts_site($site)['path'] . '/api/v1/stream/posts';
    /** A record of $key as a request with $payload left it: processing, expiring $minutes from now. */
    $processing = static function (string $key, array $payload, int $minutes) use ($pdo, $prefix, $tokenId, $route): void {
        $pdo->prepare("INSERT INTO `{$prefix}api_idempotency_keys` (token_id, idempotency_key, request_hash, response_status, response_json, created_at, last_used_at, expires_at) VALUES (?, ?, ?, 0, '', DATE_SUB(NOW(), INTERVAL 1 DAY), DATE_SUB(NOW(), INTERVAL 1 DAY), DATE_ADD(NOW(), INTERVAL ? MINUTE))")
            ->execute([$tokenId, $key, bms_api_request_hash($payload, 'POST', $route), $minutes]);
    };
    $send = static function (string $key, array $payload) use ($request, $full): array {
        return $request('/api/v1/stream/posts', (string)json_encode($payload + ['idempotency_key' => $key], JSON_UNESCAPED_SLASHES), $full);
    };
    $records = static function (string $key) use ($pdo, $prefix, $tokenId): array {
        $stmt = $pdo->prepare("SELECT response_status, response_json <> '' AS answered, expires_at > NOW() AS current FROM `{$prefix}api_idempotency_keys` WHERE token_id = ? AND idempotency_key = ?");
        $stmt->execute([$tokenId, $key]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    };

    $payload = ['content' => 'Stale key probe'];
    $processing('stale-key', $payload + ['idempotency_key' => 'stale-key'], -1);
    $first = $send('stale-key', $payload);
    bts_check($first['status'] === 201 && !empty($first['json']['post']['post_id']), 'A request whose key is still processing past its expiry creates its post (HTTP ' . $first['status'] . ' ' . (string)($first['json']['error']['code'] ?? '') . ')');
    $rows = $records('stale-key');
    bts_check(count($rows) === 1 && (int)$rows[0]['response_status'] === 201 && (int)$rows[0]['answered'] === 1 && (int)$rows[0]['current'] === 1, 'The key has one record, the new request\'s, with its answer (' . json_encode($rows) . ')');
    $again = $send('stale-key', $payload);
    bts_check($again['status'] === 201 && ($again['json']['post']['post_id'] ?? 0) === ($first['json']['post']['post_id'] ?? -1), 'Sending it again gets the stored answer');

    $processing('other-content-key', ['content' => 'Other content', 'idempotency_key' => 'other-content-key'], -1);
    $other = $send('other-content-key', ['content' => 'Stale key, new content']);
    bts_check($other['status'] === 201, 'An expired record for other content frees its key too (HTTP ' . $other['status'] . ')');

    $processing('current-key', $payload + ['idempotency_key' => 'current-key'], 30);
    $held = $send('current-key', $payload);
    bts_check($held['status'] === 409 && ($held['json']['error']['code'] ?? '') === 'idempotency_key_processing', 'A key still processing before its expiry is refused as before (HTTP ' . $held['status'] . ')');
});

bts_section('A post is checked whole before its embedded media is stored', static function () use ($site, $pdo, $prefix, $json, $expect, $setting, $full): void {
    $image = imagecreatetruecolor(8, 8);
    imagefill($image, 0, 0, (int)imagecolorallocate($image, 40, 120, 200));
    ob_start();
    imagepng($image);
    $png = (string)ob_get_clean();
    $upload = static fn(string $name = 'probe.png', string $bytes = ''): array => ['filename' => $name, 'content_base64' => base64_encode($bytes !== '' ? $bytes : $png), 'alt_text' => 'Probe image'];
    $mediaRoot = bts_site($site)['root'] . '/media';
    /** The media library's records and the files in media/ outside _generated/. */
    $state = static function () use ($pdo, $prefix, $mediaRoot): array {
        $files = 0;
        if (is_dir($mediaRoot)) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($mediaRoot, FilesystemIterator::SKIP_DOTS)) as $file) {
                $relative = substr((string)$file, strlen($mediaRoot) + 1);
                $files += $file->isFile() && !str_starts_with($relative, '_generated/') && !str_starts_with(basename($relative), '.') ? 1 : 0;
            }
        }
        return ['records' => (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}media`")->fetchColumn(), 'files' => $files];
    };
    /** Check that $payload is refused with $status $code and leaves the library as it was. */
    $refused = static function (string $label, array $payload, int $status, string $code) use ($json, $expect, $state, $full): void {
        $before = $state();
        $expect($label, $json('/api/v1/stream/posts', $payload, $full), $status, $code);
        $after = $state();
        bts_check($after === $before, $label . ': nothing is stored (' . json_encode($before) . ' before, ' . json_encode($after) . ' after)');
    };

    // Library items to reference: four images and a PDF.
    $insert = $pdo->prepare("INSERT INTO `{$prefix}media` (filename, original_filename, public_path, mime_type, file_size, width, height, alt_text, caption, uploaded_by, privacy_status, privacy_checked_at, created_at, updated_at) VALUES (?, ?, ?, ?, 10, 8, 8, 'Library item', '', NULL, 'cleaned', NOW(), NOW(), NOW())");
    $library = [];
    foreach (['one.png', 'two.png', 'three.png', 'four.png', 'five.png', 'notes.pdf'] as $name) {
        $insert->execute(['library-' . $name, $name, 'media/2026/01/library-' . $name, str_ends_with($name, '.pdf') ? 'application/pdf' : 'image/png']);
        $library[$name] = (int)$pdo->lastInsertId();
    }

    $refused('A post with an upload and content over 5,000 characters', ['content' => str_repeat('a', 4990), 'media_uploads' => [$upload()]], 413, 'content_too_large');
    $refused('A scheduled post with an upload and no valid time', ['content' => 'Scheduled probe', 'status' => 'scheduled', 'scheduled_at' => 'not a time', 'media_uploads' => [$upload()]], 422, 'invalid_scheduled_at');
    $refused('A post whose second upload is not an image', ['content' => 'Two uploads', 'media_uploads' => [$upload(), $upload('notes.png', str_repeat('This is not an image. ', 20))]], 422, 'media_upload_invalid');
    $refused('A gallery with an upload and a PDF', ['content' => 'Gallery probe', 'media_display' => 'gallery', 'media_ids' => [$library['notes.pdf']], 'media_uploads' => [$upload()]], 422, 'media_gallery_images_only');
    $refused('An upload with alt text over 255 characters, after a valid one', ['content' => 'Alt probe', 'media_uploads' => [$upload(), ['alt_text' => str_repeat('a', 256)] + $upload()]], 422, 'alt_text_invalid');

    // Inline, as in a gallery, a post embeds at most four items.
    $refused('A post with five items inline', ['content' => 'Five inline', 'media_ids' => [$library['one.png'], $library['two.png'], $library['three.png'], $library['four.png'], $library['five.png']]], 422, 'media_limit');
    $refused('A post with four library items and an upload inline', ['content' => 'Five inline', 'media_ids' => [$library['one.png'], $library['two.png'], $library['three.png'], $library['four.png']], 'media_uploads' => [$upload()]], 422, 'media_limit');
    $refused('A gallery of five', ['content' => 'Five in a gallery', 'media_display' => 'gallery', 'media_ids' => [$library['one.png'], $library['two.png'], $library['three.png'], $library['four.png'], $library['five.png']]], 422, 'media_gallery_limit');

    // An upload refused only as it is stored: in Strict privacy mode, a GIF, which this site
    // cannot clean. The upload stored before it is removed.
    $gif = imagecreatetruecolor(8, 8);
    imagefill($gif, 0, 0, (int)imagecolorallocate($gif, 200, 120, 40));
    ob_start();
    imagegif($gif);
    $gifBytes = (string)ob_get_clean();
    $setting('media_privacy_mode', 'strict');
    $refused('A post whose second upload cannot be stored, after a first that was', ['content' => 'Strict probe', 'media_uploads' => [$upload(), $upload('probe.gif', $gifBytes)]], 422, 'media_upload_invalid');
    $setting('media_privacy_mode', 'best_effort');

    $before = $state();
    $four = $json('/api/v1/stream/posts', ['content' => 'Four inline', 'media_ids' => [$library['one.png'], $library['two.png'], $library['three.png']], 'media_uploads' => [$upload()]], $full);
    $after = $state();
    bts_check($four['status'] === 201 && count((array)($four['json']['post']['embedded_media'] ?? [])) === 4 && $after['records'] === $before['records'] + 1 && $after['files'] === $before['files'] + 1,
        'A post with four items inline, one of them an upload, is saved with the upload stored (HTTP ' . $four['status'] . ', ' . json_encode($before) . ' before, ' . json_encode($after) . ' after)');
    $postId = (int)($four['json']['post']['post_id'] ?? 0);
    $stored = (string)$pdo->query("SELECT content_body FROM `{$prefix}posts` WHERE id = " . $postId)->fetchColumn();
    $uploadedUrl = (string)($four['json']['post']['embedded_media'][3]['url'] ?? '');
    bts_check($uploadedUrl !== '' && str_contains($stored, '](' . $uploadedUrl . ')') && substr_count($stored, '![') === 4, 'The saved post shows the four items, the upload at its stored address');
});

bts_section('Brackets in alt text do not stop the image from showing', static function () use ($pdo, $prefix, $json, $full): void {
    $image = imagecreatetruecolor(8, 8);
    imagefill($image, 0, 0, (int)imagecolorallocate($image, 90, 160, 60));
    ob_start();
    imagepng($image);
    $png = (string)ob_get_clean();
    $libraryId = (int)$pdo->query("SELECT id FROM `{$prefix}media` WHERE mime_type = 'image/png' ORDER BY id LIMIT 1")->fetchColumn();
    $made = $json('/api/v1/stream/posts', [
        'content' => 'Brackets probe',
        'media_uploads' => [['filename' => 'chart.png', 'content_base64' => base64_encode($png), 'alt_text' => 'Chart [2024] edition']],
        'media_items' => [['media_id' => $libraryId, 'alt_text' => 'Map [north] ]side[']],
    ], $full);
    $post = (array)($made['json']['post'] ?? []);
    $embedded = (array)($post['embedded_media'] ?? []);
    $upload = [];
    $library = [];
    foreach ($embedded as $item) {
        if (($item['source'] ?? '') === 'uploaded') {
            $upload = (array)$item;
        } else {
            $library = (array)$item;
        }
    }
    bts_expect($made['status'] === 201 && $upload !== [] && $library !== [], 'The post with an upload and a library item is created (HTTP ' . $made['status'] . ')');
    bts_check(($upload['markdown'] ?? '') === '![Chart (2024) edition](' . ($upload['url'] ?? '') . ')' && ($library['markdown'] ?? '') === '![Map (north) )side(](' . ($library['url'] ?? '') . ')',
        'The Markdown the API writes has the brackets as parentheses (' . ($upload['markdown'] ?? '') . ' and ' . ($library['markdown'] ?? '') . ')');
    $body = (string)$pdo->query("SELECT content_body FROM `{$prefix}posts` WHERE id = " . (int)($post['post_id'] ?? 0))->fetchColumn();
    $html = bms_markdown_to_html($body, false);
    $alts = [];
    if (preg_match_all('/<img\b[^>]*\balt="([^"]*)"/', $html, $matches) > 0) {
        $alts = array_map(static fn(string $alt): string => html_entity_decode($alt, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $matches[1]);
    }
    sort($alts);
    bts_check($alts === ['Chart (2024) edition', 'Map (north) )side('] && !str_contains($html, '!['), 'The saved post shows both images, with that alt text (' . json_encode($alts) . ')');
    $stored = (string)$pdo->query("SELECT alt_text FROM `{$prefix}media` WHERE id = " . (int)($upload['media_id'] ?? 0))->fetchColumn();
    bts_check($stored === 'Chart [2024] edition' && ($upload['alt_text'] ?? '') === 'Chart [2024] edition', 'The uploaded media item keeps its alt text as sent (' . $stored . ')');
});

bts_section('A token without media:read names in its reference fields only media it uploaded itself', static function () use ($site, $root, $pdo, $prefix, $json, $expect, $newToken): void {
    $image = imagecreatetruecolor(8, 8);
    imagefill($image, 0, 0, (int)imagecolorallocate($image, 160, 60, 90));
    ob_start();
    imagepng($image);
    $png = (string)ob_get_clean();
    $writer = $newToken('Writer probe', ['stream:draft', 'media:upload']);
    $otherWriter = $newToken('Other writer probe', ['stream:draft', 'media:upload']);
    $reader = $newToken('Reader probe', ['stream:draft', 'media:read']);
    $writerId = (int)$pdo->query("SELECT id FROM `{$prefix}api_tokens` WHERE token_name = 'Writer probe'")->fetchColumn();
    // An item uploaded in Admin, whose original name only Admin shows.
    $pdo->exec("INSERT INTO `{$prefix}media` (filename, original_filename, public_path, mime_type, file_size, width, height, alt_text, caption, uploaded_by, privacy_status, privacy_checked_at, created_at, updated_at) VALUES ('owner-item.png', 'owner-original-name.png', 'media/2026/02/owner-item.png', 'image/png', 10, 8, 8, 'Owner item', '', NULL, 'cleaned', NOW(), NOW(), NOW())");
    $ownerItem = (int)$pdo->lastInsertId();
    $ownerUrl = bms_site_url('media/2026/02/owner-item.png');
    $posts = static fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}posts`")->fetchColumn();

    $uploaded = $json('/api/v1/media', ['filename' => 'writer.png', 'content_base64' => base64_encode($png), 'alt_text' => 'Writer image'], $writer);
    $mine = (int)($uploaded['json']['media']['media_id'] ?? 0);
    $mineUrl = (string)($uploaded['json']['media']['url'] ?? '');
    bts_expect($uploaded['status'] === 201 && $mine > 0 && $mineUrl !== '', 'The writer uploads an image (HTTP ' . $uploaded['status'] . ')');
    $recorded = (int)$pdo->query("SELECT api_token_id FROM `{$prefix}media` WHERE id = " . $mine)->fetchColumn();
    bts_check($recorded === $writerId, 'The upload records the token that stored it (' . $recorded . ')');

    // The token embeds its own upload, by id and by address.
    $byId = $json('/api/v1/stream/posts', ['content' => 'Own upload by id', 'media_ids' => [$mine]], $writer);
    bts_check($byId['status'] === 201 && (int)($byId['json']['post']['embedded_media'][0]['media_id'] ?? 0) === $mine, 'A token without media:read embeds its own upload by id (HTTP ' . $byId['status'] . ')');
    $byUrl = $json('/api/v1/stream/posts', ['content' => 'Own upload by address', 'media_url' => $mineUrl], $writer);
    bts_check($byUrl['status'] === 201 && (int)($byUrl['json']['post']['embedded_media'][0]['media_id'] ?? 0) === $mine, 'A token without media:read embeds its own upload by address (HTTP ' . $byUrl['status'] . ')');

    // Any other item is refused as one that does not exist, and the answer does not name it.
    $before = $posts();
    foreach ([
        'An item uploaded in Admin, by id' => [['content' => 'Owner item by id', 'media_ids' => [$ownerItem]], $writer],
        'An item uploaded in Admin, by address' => [['content' => 'Owner item by address', 'media_url' => $ownerUrl], $writer],
        'An item uploaded in Admin, in a gallery' => [['content' => 'Owner item in a gallery', 'media_display' => 'gallery', 'media_items' => [['media_id' => $ownerItem]]], $writer],
        'Another token\'s upload, by id' => [['content' => 'Another token\'s upload', 'media_ids' => [$mine]], $otherWriter],
        'Another token\'s upload, by address' => [['content' => 'Another token\'s upload by address', 'media_url' => $mineUrl], $otherWriter],
    ] as $label => [$payload, $bearer]) {
        $answer = $json('/api/v1/stream/posts', $payload, $bearer);
        $expect($label . ' is refused for a token without media:read', $answer, 422, 'media_reference_not_found');
        bts_check(!str_contains((string)$answer['body'], 'owner-original-name') && !str_contains((string)$answer['body'], 'Owner item') && !str_contains((string)$answer['body'], 'writer.png'), $label . ': the answer names no media item');
    }
    $error = static fn(array $response): string => json_encode([$response['status'], $response['json']['error']['code'] ?? '', $response['json']['error']['message'] ?? '']);
    $missing = $error($json('/api/v1/stream/posts', ['content' => 'Missing item', 'media_ids' => [999999]], $writer));
    $hidden = $error($json('/api/v1/stream/posts', ['content' => 'Owner item by id', 'media_ids' => [$ownerItem]], $writer));
    bts_check($hidden === $missing, 'The refusal is the same as for an item that does not exist (' . $hidden . ', ' . $missing . ')');
    bts_check($posts() === $before, 'No refused post is saved');

    // A post's own upload counts as the token's.
    $embedded = $json('/api/v1/stream/posts', ['content' => 'Post upload', 'media_uploads' => [['filename' => 'inline.png', 'content_base64' => base64_encode($png), 'alt_text' => 'Inline image']]], $writer);
    $inline = (int)($embedded['json']['post']['embedded_media'][0]['media_id'] ?? 0);
    $again = $json('/api/v1/stream/posts', ['content' => 'Post upload again', 'media_ids' => [$inline]], $writer);
    bts_check($embedded['status'] === 201 && $inline > 0 && $again['status'] === 201, 'A token embeds media a post of its own uploaded (HTTP ' . $embedded['status'] . ', then ' . $again['status'] . ')');

    // With media:read, a token embeds any item.
    $read = $json('/api/v1/stream/posts', ['content' => 'Reader post', 'media_ids' => [$ownerItem, $mine]], $reader);
    bts_check($read['status'] === 201 && count((array)($read['json']['post']['embedded_media'] ?? [])) === 2, 'A token with media:read embeds an Admin upload and another token\'s (HTTP ' . $read['status'] . ')');
    $scopes = bms_api_token_scope_definitions();
    bts_check(isset($scopes['media:read']) && !empty($scopes['media:read']['available']), 'media:read is a scope Admin offers');

    // The rule is for the reference fields only: an image in the content names
    // any library file by its /media/ address or stored file name (Work 66H).
    // A stored name finds a file that is in media/.
    @mkdir($root . '/media/2026/02', 0755, true);
    file_put_contents($root . '/media/2026/02/owner-item.png', $png);
    $inContent = $json('/api/v1/stream/posts', ['content' => "Owner item in content\n\n![Owner](/media/2026/02/owner-item.png)\n\n![Again](owner-item.png)"], $writer);
    $body = (string)$pdo->query("SELECT content_body FROM `{$prefix}posts` WHERE id = " . (int)($inContent['json']['post']['post_id'] ?? 0))->fetchColumn();
    // Rendered in a request of the site's own, as its pages render it.
    preg_match_all('/<img\b[^>]*\bsrc="([^"]*)"/', (string)bts_run($site, 'require_once __DIR__ . "/_bonumark_stream/app/renderer.php"; bts_out(bms_markdown_to_html($arguments["body"], false));', ['body' => $body]), $shown);
    $ownerPath = (string)parse_url($ownerUrl, PHP_URL_PATH);
    bts_check($inContent['status'] === 201 && $shown[1] === [$ownerPath, $ownerPath],
        'Without media:read, a token\'s content names an item uploaded in Admin by its /media/ address and by its stored file name (HTTP ' . $inContent['status'] . ', ' . bts_show($shown[1]) . ')');
    $description = (string)($scopes['media:read']['description'] ?? '');
    bts_check(str_contains($description, 'by its ID or address') && str_contains($description, 'an image in a post\'s text can still name any library file'),
        'Admin\'s media:read text says the scope is for IDs and addresses, and that a post\'s text can name any library file (' . $description . ')');
});

bts_section('With direct publishing off, a request to publish or schedule is refused', static function () use ($pdo, $prefix, $json, $expect, $setting, $full): void {
    $posts = static fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}posts`")->fetchColumn();
    $setting('remote_posting_direct_publish_enabled', '0');
    try {
        $before = $posts();
        $expect('A post asking to be published is refused', $json('/api/v1/stream/posts', ['content' => 'Publish while off', 'status' => 'published', 'confirm_publish' => true], $full), 403, 'remote_publish_disabled');
        $expect('A post asking to be scheduled is refused', $json('/api/v1/stream/posts', ['content' => 'Schedule while off', 'status' => 'scheduled', 'scheduled_at' => '2099-01-01T09:00'], $full), 403, 'remote_publish_disabled');
        $expect('A post with only a publish time is refused', $json('/api/v1/stream/posts', ['content' => 'Publish time while off', 'scheduled_at' => '2099-01-01T09:00'], $full), 403, 'remote_publish_disabled');
        bts_check($posts() === $before, 'No refused post is saved');
        $draft = $json('/api/v1/stream/posts', ['content' => 'No status while off'], $full);
        bts_check($draft['status'] === 201 && ($draft['json']['post']['status'] ?? '') === 'draft' && $posts() === $before + 1,
            'A post with no status is saved as a draft (HTTP ' . $draft['status'] . ', ' . bts_show($draft['json']['post']['status'] ?? null) . ')');
    } finally {
        $setting('remote_posting_direct_publish_enabled', '1');
    }
});

bts_section('A post\'s location gives only what the post shows', static function () use ($pdo, $prefix, $request, $newToken, $site, $ownerId): void {
    // Work 66H: a place shown as its city is read back as the post shows it,
    // with its city and region, and nothing else of the place: not its
    // category, name, area or saved ID. The post's stored hash is made as a
    // save makes it, from its body and its front matter.
    $frontMatter = ['location_place_id' => '4', 'location_name' => 'The Elm Street House', 'location_category' => 'residence', 'location_area' => 'Maple Heights',
        'location_locality' => 'Tempe', 'location_region' => 'Arizona', 'location_country' => 'United States', 'location_display_mode' => 'city'];
    $body = "\nWritten where the post says.\n";
    $frontMatterJson = static fn(array $fields): string => (string)json_encode($fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $pdo->prepare("INSERT INTO `{$prefix}posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, 'Where It Was Written', 'where-it-was-written', 'published', 'stream', '', ?, ?, 'Stream', 'stream', 'content/published/where-it-was-written.md', NULL, '2026-01-05', NULL, ?, '2026-01-05 09:00:00', '2026-01-05 09:00:00', '2026-01-05 09:00:00')")
        ->execute([$ownerId, $body, $frontMatterJson($frontMatter), hash('sha256', $body . "\n" . $frontMatterJson($frontMatter))]);
    $postId = (int)$pdo->lastInsertId();
    $reader = $newToken('Location reader', ['stream:read']);
    $shown = ['mode' => 'city', 'primary' => 'Tempe', 'secondary' => 'Arizona'];
    $hidden = static fn(string $text): array => array_values(array_filter(['residence', 'Residence', 'Elm Street', 'Maple Heights'], static fn(string $part): bool => str_contains($text, $part)));

    $one = $request('/api/v1/stream/posts?id=' . $postId, '', $reader, 'GET', '');
    $location = $one['json']['post']['metadata']['location'] ?? null;
    bts_check($one['status'] === 200 && $location === $shown, 'One post: its location is the mode and the labels the post shows, and nothing else (' . json_encode($location) . ')');
    bts_check($hidden((string)$one['body']) === [], 'One post: no part of the place the post does not show is in the answer (' . implode(', ', $hidden((string)$one['body'])) . ')');

    $list = $request('/api/v1/stream/posts?status=published&per_page=100', '', $reader, 'GET', '');
    $listed = array_values(array_filter((array)($list['json']['posts'] ?? []), static fn(array $post): bool => (int)($post['id'] ?? 0) === $postId));
    bts_check($list['status'] === 200 && ($listed[0]['metadata']['location'] ?? null) === $shown && $hidden((string)$list['body']) === [], 'The list of posts: the post\'s location is the same, and nothing else of the place is in the answer (' . json_encode($listed[0]['metadata']['location'] ?? null) . ')');

    $cookies = [];
    $page = bts_request($site, '/stream/where-it-was-written/', $cookies);
    bts_check($page['status'] === 200 && str_contains($page['body'], 'Tempe') && str_contains($page['body'], 'Arizona') && $hidden($page['body']) === [], 'The post\'s page shows the same city and region, and nothing else of the place');

    // Work 66H: keyed with this site's salt, content_hash cannot be checked
    // against a guess at what the post does not show. Rebuilding the front matter from what the answer
    // shows and a list of guesses for the place's name finds the stored
    // hash; neither answer's content_hash matches any guess.
    $guesses = ['The Oak Street House', 'The Elm Street House', 'The Pine Street House', 'Maple Heights Library'];
    $matches = static function (string $hash) use ($guesses, $frontMatter, $frontMatterJson, $one): array {
        // The stored document has a line break before and after the text.
        $markdown = "\n" . (string)($one['json']['post']['content']['markdown'] ?? '') . "\n";
        return array_values(array_filter($guesses, static fn(string $guess): bool => hash_equals(hash('sha256', $markdown . "\n" . $frontMatterJson(array_replace($frontMatter, ['location_name' => $guess]))), $hash)));
    };
    $stored = (string)$pdo->query("SELECT content_hash FROM `{$prefix}posts` WHERE id = " . $postId)->fetchColumn();
    bts_check($matches($stored) === ['The Elm Street House'], 'The stored hash of the post matches the guess of its place\'s real name (' . implode(', ', $matches($stored)) . ')');
    $oneHash = (string)($one['json']['post']['content_hash'] ?? '');
    $listHash = (string)($listed[0]['content_hash'] ?? '');
    bts_check($oneHash !== '' && $oneHash === $listHash && $oneHash !== $stored && $matches($oneHash) === [],
        'The content_hash of one post and of the list is not the stored hash, and no guess at the place\'s name matches it (' . implode(', ', $matches($oneHash)) . ')');
});

bts_section('Request IDs, post times and content hashes are as docs/API.md and the OpenAPI file say', static function () use ($site, $root, $pdo, $prefix, $json, $request, $setting, $full): void {
    // A body request_id is the idempotency key when no other key is sent:
    // the same request gets the stored answer, other content gets 409.
    $key = 'request-id-' . bin2hex(random_bytes(4));
    $first = $json('/api/v1/stream/posts', ['content' => 'Keyed by request_id', 'request_id' => $key], $full);
    $again = $json('/api/v1/stream/posts', ['content' => 'Keyed by request_id', 'request_id' => $key], $full);
    $other = $json('/api/v1/stream/posts', ['content' => 'Other content with the same request_id', 'request_id' => $key], $full);
    bts_check($first['status'] === 201 && $again['status'] === 201 && (int)($again['json']['post']['post_id'] ?? 0) === (int)($first['json']['post']['post_id'] ?? -1)
        && $other['status'] === 409 && ($other['json']['error']['code'] ?? '') === 'idempotency_key_conflict',
        'A body request_id is the idempotency key: the same request gets the stored answer, other content gets 409 idempotency_key_conflict (HTTP ' . $first['status'] . ', ' . $again['status'] . ', ' . $other['status'] . ')');

    // A client_request_id is stored with the audit log entry; Recent API activity does not show it.
    $requestId = 'shown-nowhere-' . bin2hex(random_bytes(4));
    $json('/api/v1/stream/posts', ['content' => 'With a client request ID', 'client_request_id' => $requestId], $full);
    $stored = (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}api_audit_log` WHERE request_id = " . $pdo->quote($requestId))->fetchColumn();
    $owner = bts_login($site);
    $page = bts_request($site, '/admin/remote-posting.php', $owner);
    bts_check($stored === 1 && $page['status'] === 200 && str_contains($page['body'], 'Recent API activity') && !str_contains($page['body'], $requestId)
        && str_contains($page['body'], '<span>Time</span><span>Event</span><span>Token</span><span>Status</span><span>Route</span><span>Message</span>'),
        'A client_request_id is stored with its audit log entry, and Recent API activity, whose columns are Time, Event, Token, Status, Route and Message, does not show it');

    // content_hash is HMAC-SHA-256 of the hash stored for the post, made from
    // its body and its front matter, keyed with HKDF-SHA256 of the security
    // salt (info bonumark-stream-api-content-hash-v1). It changes when the
    // post changes.
    $config = require $root . '/_bonumark_stream/config.php';
    $hashKey = hash_hkdf('sha256', trim((string)($config['security_salt'] ?? '')), 32, 'bonumark-stream-api-content-hash-v1');
    $published = $json('/api/v1/stream/posts', ['content' => 'A post to read back', 'status' => 'published', 'confirm_publish' => true], $full);
    $postId = (int)($published['json']['post']['post_id'] ?? 0);
    $readHash = static function () use ($request, $full, $postId, $pdo, $prefix): array {
        $read = $request('/api/v1/stream/posts?id=' . $postId, '', $full, 'GET', '');
        $item = (array)($read['json']['post'] ?? $read['json']['posts'][0] ?? []);
        $row = $pdo->query("SELECT * FROM `{$prefix}posts` WHERE id = " . $postId)->fetch(PDO::FETCH_ASSOC) ?: [];
        return [(string)($item['content_hash'] ?? ''), $row, $item];
    };
    [$hash, $row, $item] = $readHash();
    $stored = (string)($row['content_hash'] ?? '');
    bts_check($hash !== '' && $stored === hash('sha256', (string)($row['content_body'] ?? '') . "\n" . (string)($row['content_front_matter'] ?? '')) && $hash === hash_hmac('sha256', $stored, $hashKey) && $hash !== $stored && $hash !== hash('sha256', (string)($item['content']['markdown'] ?? '')),
        'content_hash is HMAC-SHA-256 of the hash stored for the post, keyed from the security salt, and not the stored hash (' . $hash . ')');
    $page = bms_database_row_to_content_page($row);
    bms_update_post_body($page, "A post to read back, changed.\n");
    [$changed, $changedRow] = $readHash();
    bts_check($changed !== $hash && (string)($changedRow['content_hash'] ?? '') !== $stored && $changed === hash_hmac('sha256', (string)($changedRow['content_hash'] ?? ''), $hashKey),
        'content_hash changes when the post changes, and is the HMAC of its new stored hash (' . $changed . ')');

    // On a site in another timezone, a post published before the site's
    // upgrade to v0.5.23 keeps its time on the site's clock: public pages
    // read it so, and so does the read API, which gives the same moment in
    // UTC. A post published after the upgrade stored its time in UTC.
    $setting('timezone', 'America/New_York');
    $setting('stream_published_at_utc_cutover', '2021-01-01 00:00:00');
    try {
        foreach ([
            'before the cutover' => ['2020-06-01 09:00:00', '2020-06-01T13:00:00+00:00', '2020-06-01T09:00:00-04:00'],
            'after the cutover' => ['2022-06-01 13:00:00', '2022-06-01T13:00:00+00:00', '2022-06-01T09:00:00-04:00'],
        ] as $when => [$stored, $api, $shown]) {
            $pdo->exec("UPDATE `{$prefix}posts` SET published_at = '" . $stored . "' WHERE id = " . $postId);
            $read = $request('/api/v1/stream/posts?id=' . $postId, '', $full, 'GET', '');
            $item = (array)($read['json']['post'] ?? $read['json']['posts'][0] ?? []);
            $jar = [];
            $public = bts_request($site, (string)parse_url((string)($item['permalink'] ?? ''), PHP_URL_PATH), $jar);
            preg_match_all('/<time datetime="([^"]*)"/', $public['body'], $times);
            bts_check(($item['published_at'] ?? '') === $api && in_array($shown, $times[1], true),
                'A post published ' . $when . ' gives the moment its page shows, in UTC (stored ' . $stored . ', API ' . bts_show($item['published_at'] ?? null) . ', page ' . bts_show($times[1]) . ', HTTP ' . $public['status'] . ' ' . bts_show($item['permalink'] ?? null) . ')');
        }
    } finally {
        $pdo->exec("DELETE FROM `{$prefix}settings` WHERE setting_key IN ('timezone', 'stream_published_at_utc_cutover')");
    }
});

bts_section('Without a usable security salt, the read API leaves content_hash out', static function (): void {
    // A security_salt that is empty, the config.sample.php placeholder, or
    // shorter than 32 characters makes no key (secrets.php), and an HMAC
    // with an empty key says as much about the post as its stored hash, so
    // the read API leaves content_hash out of each post, in a single read and
    // in the list, as docs/API.md says. A salt of 32 characters is usable.
    // config.php is read again for each request: the built-in server's
    // opcache is off.
    $unsalted = bts_site_start([
        'config' => ['site_name' => 'API Requests Without A Salt', 'site_tagline' => 'No salt', 'security_salt' => '', 'remote_posting_enabled' => '1', 'remote_posting_rate_limit_per_minute' => '600'],
        'php_ini' => ['opcache.enable=0'],
    ]);
    try {
        $root = bts_site($unsalted)['root'];
        $configPath = $root . '/_bonumark_stream/config.php';
        $postId = (int)bts_run($unsalted, <<<'PHP'
            require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
            $owner = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username = 'owner'")->fetchColumn();
            $fields = ['title' => 'Without a salt', 'slug' => 'without-a-salt', 'status' => 'published', 'content_type' => 'stream', 'date' => '2026-12-15', 'stream_created_at' => '2026-12-15 08:00:00'];
            $page = bms_parse_markdown_string(bms_build_markdown_document($fields, 'A post on a site without a salt.'));
            bts_out(bms_upsert_database_content($page, 'published', 'without-a-salt.md', $owner));
            PHP);
        $stored = (string)(bts_row($unsalted, 'posts', 'id = ?', [$postId])['content_hash'] ?? '');
        foreach ([
            'an empty salt' => ['', false],
            'the config.sample.php placeholder' => ['replace-during-install', false],
            'a salt of 31 characters' => [str_repeat('a1', 15) . 'b', false],
            'a salt of 32 characters' => [str_repeat('c2', 16), true],
        ] as $case => [$salt, $usable]) {
            $config = require $configPath;
            $config['security_salt'] = $salt;
            file_put_contents($configPath, "<?php\nreturn " . var_export($config, true) . ";\n");
            // A token's stored hash is keyed from the salt: one for each.
            $made = (array)bts_run($unsalted, <<<'PHP'
                require_once __DIR__ . '/_bonumark_stream/app/api.php';
                $owner = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username = 'owner'")->fetchColumn();
                bts_out([
                    'token' => (string)(bms_api_create_token('Reader', ['stream:read'], null, $owner)['plain_token'] ?? ''),
                    'keyed' => bms_secret_key('api-content-hash') !== '',
                ]);
                PHP);
            $headers = ['headers' => ['Authorization: Bearer ' . (string)($made['token'] ?? ''), 'Accept: application/json']];
            $cookies = [];
            $single = bts_request($unsalted, '/api/v1/stream/posts?id=' . $postId, $cookies, null, $headers);
            $list = bts_request($unsalted, '/api/v1/stream/posts', $cookies, null, $headers);
            $singlePost = (array)(json_decode((string)$single['body'], true)['post'] ?? []);
            $listPosts = (array)(json_decode((string)$list['body'], true)['posts'] ?? []);
            $listPost = [];
            foreach ($listPosts as $item) {
                if ((int)($item['id'] ?? 0) === $postId) {
                    $listPost = (array)$item;
                }
            }
            $expected = $usable ? hash_hmac('sha256', $stored, hash_hkdf('sha256', $salt, 32, 'bonumark-stream-api-content-hash-v1')) : null;
            $shown = [$singlePost['content_hash'] ?? null, $listPost['content_hash'] ?? null];
            bts_check($single['status'] === 200 && $list['status'] === 200 && $stored !== ''
                && ($singlePost['id'] ?? null) === $postId && ($listPost['id'] ?? null) === $postId
                && ($made['keyed'] ?? null) === $usable
                && array_key_exists('content_hash', $singlePost) === $usable && array_key_exists('content_hash', $listPost) === $usable
                && $shown === [$expected, $expected]
                && array_key_exists('is_pinned', $singlePost) && array_key_exists('content', $singlePost),
                $usable
                    ? 'With ' . $case . ', content_hash is the HMAC of the stored hash keyed from the salt, in a single read and in the list (HTTP ' . $single['status'] . ' and ' . $list['status'] . ', ' . bts_show($shown) . ')'
                    : 'Without a usable security salt, ' . $case . ', the read API leaves content_hash out, in a single read and in the list (HTTP ' . $single['status'] . ' and ' . $list['status'] . ', ' . bts_show($shown) . ')');
        }
    } finally {
        bts_site_stop($unsalted);
    }
});

bts_finish('API request handling test');
