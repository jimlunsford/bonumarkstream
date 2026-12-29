<?php
/**
 * Remote API errors (Work 54): a client gets Bonumark's own reason or the
 * general message, never a database error.
 *
 * Media upload (POST /api/v1/media) and media import (POST
 * /api/v1/media/import) answer a refused file with 422 and Bonumark's
 * reason. When the media table refuses the row (a renamed column), each
 * must answer the API's general 500, with no SQL in the body, and the
 * error log must keep the detail. A read of the Stream (GET
 * /api/v1/stream/posts) whose table is missing answers the same.
 *
 * Remote Posting's audit log records each of those failures once, under
 * its token, with its HTTP status and code, the general 500 as
 * server_error: a media upload as remote_media_error, a media import as
 * remote_media_import_error and a read as stream_read_error (Work 66G). A
 * request refused for its token, its scope or the rate limit, or sent
 * while the API is off, adds only what it added before: scope_denied,
 * rate_limited, or nothing.
 *
 * A media upload without a file answers media_file_required, unless it
 * is JSON, whose image is in the body: a JSON upload without a file name
 * answers media_filename_required. A post longer than 5,000 characters
 * answers content_too_large with a message that fits it, whether or not
 * it embeds media (Work 64B).
 *
 * The import downloads nothing: one line of the temporary application's
 * api.php is replaced so that, while a marker file exists, the "download"
 * is a copy of a local PNG. The URL is a public IP address, which passes
 * the import's safety check without DNS.
 *
 * Runs against a disposable install (scripts/fixtures/disposable-site.php).
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and
 * removed. Application files, sessions and the loopback HTTP server are
 * temporary.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$site = bts_site_start([
    'config' => ['site_name' => 'API Errors Fixture', 'site_tagline' => 'API errors', 'remote_posting_enabled' => '1', 'remote_media_upload_enabled' => '1'],
]);
$prefix = bts_site($site)['prefix'];
$root = bts_site($site)['root'];

// An 8 by 8 PNG, large enough not to be refused as a placeholder.
$image = imagecreatetruecolor(8, 8);
imagefill($image, 0, 0, (int)imagecolorallocate($image, 40, 120, 200));
ob_start();
imagepng($image);
$png = (string)ob_get_clean();

// The one fault double, in the temporary application only.
$apiPath = $root . '/_bonumark_stream/app/api.php';
$apiSource = (string)file_get_contents($apiPath);
$download = "        \$download = bms_import_download_remote_image(\$url, null, null, \$deadline);\n";
if (substr_count($apiSource, $download) !== 1) {
    throw new RuntimeException('Cannot instrument the media import download.');
}
file_put_contents($apiPath, str_replace($download, "        \$download = is_file(dirname(__DIR__) . '/api-download-double.png') ? (static function (): array { \$copy = (string)tempnam(sys_get_temp_dir(), 'bms-api-double-'); copy(dirname(__DIR__) . '/api-download-double.png', \$copy); return ['path' => \$copy, 'mime' => 'image/png', 'size' => (int)filesize(\$copy), 'filename' => 'imported.png']; })() : bms_import_download_remote_image(\$url, null, null, \$deadline);\n", $apiSource));

require $root . '/_bonumark_stream/app/api.php';
$pdo = bms_db();
$ownerId = (int)bts_row($site, 'users', "username = 'owner'")['id'];
$created = bms_api_create_token('API errors probe', ['status:read', 'stream:read', 'media:upload', 'stream:draft'], null, $ownerId);
$token = (string)($created['plain_token'] ?? '');

bts_expect(bts_site_answers($site) && strlen($token) > 30, 'Isolated loopback server starts and a media token exists');
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

// A JSON POST with the bearer token and no cookies.
$post = static function (string $path, array $payload) use ($site, $token): array {
    $cookies = [];
    $response = bts_request($site, $path, $cookies, null, ['body' => json_encode($payload, JSON_UNESCAPED_SLASHES),
        'headers' => ['Content-Type: application/json', 'Authorization: Bearer ' . $token]]);
    return $response + ['json' => json_decode($response['body'], true)];
};
$upload = static fn(string $name, string $bytes): array => $post('/api/v1/media.php', ['filename' => $name, 'content_base64' => base64_encode($bytes), 'alt_text' => 'Probe image']);
$import = static fn(): array => $post('/api/v1/media/import.php', ['image_url' => 'https://1.1.1.1/probe.png', 'alt_text' => 'Probe image']);
// A GET with the bearer token and no cookies.
$get = static function (string $path) use ($site, $token): array {
    $cookies = [];
    $response = bts_request($site, $path, $cookies, null, ['method' => 'GET', 'headers' => ['Authorization: Bearer ' . $token]]);
    return $response + ['json' => json_decode($response['body'], true)];
};
$mediaRows = static fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}media`")->fetchColumn();
// The audit log: the id of its last row, and the rows $send adds, each as the Admin list shows it.
$lastAudit = static fn(): int => (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM `{$prefix}api_audit_log`")->fetchColumn();
$auditOf = static function (callable $send) use ($pdo, $prefix, $lastAudit): array {
    $after = $lastAudit();
    $response = $send();
    $statement = $pdo->prepare("SELECT event, success, status_code, message FROM `{$prefix}api_audit_log` WHERE id > ? ORDER BY id");
    $statement->execute([$after]);
    $rows = array_map(static fn(array $row): array => ['event' => (string)$row['event'], 'success' => (int)$row['success'], 'status_code' => (int)$row['status_code'], 'message' => (string)$row['message']], $statement->fetchAll(PDO::FETCH_ASSOC) ?: []);
    return [$response, $rows];
};
// A failed request is recorded once: $event, failed, with its HTTP status and code.
$audited = static function (array $rows, string $event, int $status, string $code, string $label): void {
    bts_check($rows === [['event' => $event, 'success' => 0, 'status_code' => $status, 'message' => $code]],
        $label . ' is recorded once, as ' . $event . ' with HTTP ' . $status . ' and code ' . $code . ' (' . bts_show($rows) . ')');
};
// The body of the API's general 500, with nothing of the database in it.
$general = static function (array $response, string $label) use ($prefix): void {
    $error = is_array($response['json']['error'] ?? null) ? $response['json']['error'] : [];
    bts_expect($response['status'] === 500 && ($error['code'] ?? '') === 'server_error' && ($error['message'] ?? '') === 'The API request could not be completed.', $label . ': the API answers its general 500');
    bts_expect(!preg_match('/SQLSTATE|Unknown column|refused_unavailable_column|' . preg_quote($prefix, '/') . '/i', $response['body']), $label . ': the body holds no SQL, column or table name');
};
$logged = static function (string $label) use ($root): void {
    $log = (string)file_get_contents($root . '/http.log');
    bts_expect(substr_count($log, 'Bonumark Stream admin error [api]') >= 2 && str_contains($log, 'SQLSTATE') && str_contains($log, "Unknown column 'caption'"), $label . ': the error log keeps the detail of both');
};

// Both routes work, and a refused file gets Bonumark's reason.
$response = $upload('probe.png', $png);
bts_expect($response['status'] === 201 && !empty($response['json']['ok']), 'Media upload stores a PNG');
file_put_contents($root . '/_bonumark_stream/api-download-double.png', $png);
$response = $import();
bts_expect($response['status'] === 201 && !empty($response['json']['ok']), 'Media import stores a PNG through the download double');
[$response, $refusedAudit] = $auditOf(static fn(): array => $upload('probe.png', 'This is not an image.'));
bts_expect($response['status'] === 422 && ($response['json']['error']['code'] ?? '') === 'media_upload_invalid' && ($response['json']['error']['message'] ?? '') === 'The uploaded file does not appear to be a valid image.', 'A refused upload answers 422 with Bonumark\'s reason');
$audited($refusedAudit, 'remote_media_error', 422, 'media_upload_invalid', 'As before, a refused upload');

// The media table refuses the row.
$rows = $mediaRows();
$pdo->exec("ALTER TABLE `{$prefix}media` RENAME COLUMN `caption` TO `refused_unavailable_column`");
try {
    [$uploadResponse, $uploadAudit] = $auditOf(static fn(): array => $upload('probe.png', $png));
    [$importResponse, $importAudit] = $auditOf($import);
} finally {
    $pdo->exec("ALTER TABLE `{$prefix}media` RENAME COLUMN `refused_unavailable_column` TO `caption`");
}
$general($uploadResponse, 'Media upload with a database error');
$general($importResponse, 'Media import with a database error');
$logged('A media request with a database error');
bts_expect($mediaRows() === $rows, 'Neither request stored a media row');
$audited($uploadAudit, 'remote_media_error', 500, 'server_error', 'A media upload with a database error');
$audited($importAudit, 'remote_media_import_error', 500, 'server_error', 'A media import with a database error');

// A read of the Stream: a post that does not exist is refused as before, and a read whose
// table is missing gets the general 500.
[$response, $missingAudit] = $auditOf(static fn(): array => $get('/api/v1/stream/posts?id=999999'));
bts_check($response['status'] === 404 && ($response['json']['error']['code'] ?? '') === 'stream_post_not_found', 'A read of a post that does not exist answers 404 stream_post_not_found (HTTP ' . $response['status'] . ')');
$audited($missingAudit, 'stream_read_error', 404, 'stream_post_not_found', 'As before, a read of a post that does not exist');
$pdo->exec("RENAME TABLE `{$prefix}posts` TO `{$prefix}posts_away`");
try {
    [$readResponse, $readAudit] = $auditOf(static fn(): array => $get('/api/v1/stream/posts'));
} finally {
    $pdo->exec("RENAME TABLE `{$prefix}posts_away` TO `{$prefix}posts`");
}
$general($readResponse, 'A read of the Stream with a database error');
$audited($readAudit, 'stream_read_error', 500, 'server_error', 'A read of the Stream with a database error');

// A request refused for its token, its scope or the rate limit, or sent while the API is off,
// adds what it added before on each endpoint: scope_denied, rate_limited, or nothing.
$endpoints = [
    'A read of the Stream' => ['GET', '/api/v1/stream/posts', 'stream:read'],
    'A media upload' => ['POST', '/api/v1/media.php', 'media:upload'],
    'A media import' => ['POST', '/api/v1/media/import.php', 'media:upload'],
];
// A request to $endpoint with $bearer, or with no Authorization header for ''. A POST sends an
// empty JSON body, which the endpoint refuses once the token has passed.
$send = static function (array $endpoint, string $bearer) use ($site): array {
    $cookies = [];
    $options = ['method' => $endpoint[0], 'headers' => $bearer !== '' ? ['Authorization: Bearer ' . $bearer] : []];
    if ($endpoint[0] === 'POST') {
        $options['body'] = '';
        $options['headers'][] = 'Content-Type: application/json';
    }
    return bts_request($site, $endpoint[1], $cookies, null, $options);
};
$statusOnly = (string)(bms_api_create_token('API errors status probe', ['status:read'], null, $ownerId)['plain_token'] ?? '');
$limited = (string)(bms_api_create_token('API errors limit probe', ['stream:read', 'media:upload'], null, $ownerId)['plain_token'] ?? '');
$setting = static function (string $key, string $value) use ($pdo, $prefix): void {
    $pdo->prepare("INSERT INTO `{$prefix}settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$key, $value]);
};
foreach ($endpoints as $label => $endpoint) {
    [$responses, $added] = $auditOf(static fn(): array => [$send($endpoint, ''), $send($endpoint, 'bms_' . str_repeat('2', 40))]);
    bts_check($responses[0]['status'] === 401 && $responses[1]['status'] === 401 && $added === [],
        $label . ' without a token, or with one that matches none, adds no audit row (HTTP ' . $responses[0]['status'] . ' and ' . $responses[1]['status'] . ', ' . bts_show($added) . ')');
    [$response, $added] = $auditOf(static fn(): array => $send($endpoint, $statusOnly));
    bts_check($response['status'] === 403 && $added === [['event' => 'scope_denied', 'success' => 0, 'status_code' => 403, 'message' => 'Missing scope: ' . $endpoint[2]]],
        $label . ' from a token without ' . $endpoint[2] . ' is recorded once, as scope_denied (HTTP ' . $response['status'] . ', ' . bts_show($added) . ')');
}
$setting('remote_posting_enabled', '0');
try {
    foreach ($endpoints as $label => $endpoint) {
        [$response, $added] = $auditOf(static fn(): array => $send($endpoint, $token));
        bts_check($response['status'] === 403 && $added === [], $label . ' while the API is off adds no audit row (HTTP ' . $response['status'] . ', ' . bts_show($added) . ')');
    }
} finally {
    $setting('remote_posting_enabled', '1');
}
$setting('remote_posting_rate_limit_per_minute', '5');
try {
    foreach ($endpoints as $label => $endpoint) {
        // Five requests take the token's places on the endpoint; the sixth is over the limit.
        for ($i = 0; $i < 5; $i++) {
            $send($endpoint, $limited);
        }
        [$response, $added] = $auditOf(static fn(): array => $send($endpoint, $limited));
        bts_check($response['status'] === 429 && $added === [['event' => 'rate_limited', 'success' => 0, 'status_code' => 429, 'message' => 'Token rate limit exceeded.']],
            $label . ' over the rate limit is recorded once, as rate_limited (HTTP ' . $response['status'] . ', ' . bts_show($added) . ')');
    }
} finally {
    $setting('remote_posting_rate_limit_per_minute', '60');
}

// A media upload without a file: multipart with no file part, with an empty file field (which
// PHP reports as no file), and a form. A JSON upload carries its image in the body instead.
$request = static function (array $options, string $path) use ($site, $token): array {
    $cookies = [];
    $options['headers'] = array_merge((array)($options['headers'] ?? []), ['Authorization: Bearer ' . $token]);
    $response = bts_request($site, $path, $cookies, $options['form'] ?? null, $options);
    return $response + ['json' => json_decode($response['body'], true)];
};
$refused = static function (array $response, int $status, string $code, string $message, string $label): void {
    $error = is_array($response['json']['error'] ?? null) ? $response['json']['error'] : [];
    bts_check($response['status'] === $status && ($error['code'] ?? '') === $code && ($error['message'] ?? '') === $message, $label . ': HTTP ' . $status . ' ' . $code . ', "' . $message . '" (' . $response['status'] . ' ' . (string)($error['code'] ?? '') . ', "' . (string)($error['message'] ?? '') . '")');
};
$boundary = 'bts-' . bin2hex(random_bytes(8));
$rows = $mediaRows();
$refused($request(['body' => "--{$boundary}\r\nContent-Disposition: form-data; name=\"alt_text\"\r\n\r\nProbe image\r\n--{$boundary}--\r\n", 'headers' => ['Content-Type: multipart/form-data; boundary=' . $boundary]], '/api/v1/media.php'), 422, 'media_file_required', 'Image upload file is required.', 'Multipart upload with no file');
$refused($request(['form' => ['alt_text' => 'Probe image'], 'files' => ['media_file' => ['', 'application/octet-stream', '']]], '/api/v1/media.php'), 422, 'media_file_required', 'Image upload file is required.', 'Multipart upload with its file field left empty');
$refused($request(['form' => ['alt_text' => 'Probe image']], '/api/v1/media.php'), 422, 'media_file_required', 'Image upload file is required.', 'Form with no file');
$refused($post('/api/v1/media.php', ['content_base64' => base64_encode($png), 'alt_text' => 'Probe image']), 422, 'media_filename_required', 'Media filename is required for JSON uploads.', 'JSON upload with no file name');
foreach (['media_file', 'file', 'media', 'image'] as $field) {
    $response = $request(['form' => ['alt_text' => 'Probe image'], 'files' => [$field => ['probe.png', 'image/png', $png]]], '/api/v1/media.php');
    bts_check($response['status'] === 201 && !empty($response['json']['ok']), 'A multipart upload in the field ' . $field . ' is stored (HTTP ' . $response['status'] . ')');
}
bts_check($mediaRows() === $rows + 4, 'Only the four uploads with a file were stored');

// A post longer than 5,000 characters, with and without embedded media.
$tooLong = 'Remote posts must be 5,000 characters or fewer, including any embedded media.';
$posts = static fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}posts`")->fetchColumn();
$before = $posts();
$response = $post('/api/v1/stream/posts.php', ['content' => str_repeat('a', 5000)]);
bts_check($response['status'] === 201 && !empty($response['json']['ok']), 'A post of 5,000 characters is created (HTTP ' . $response['status'] . ')');
$refused($post('/api/v1/stream/posts.php', ['content' => str_repeat('a', 5001)]), 413, 'content_too_large', $tooLong, 'A post of 5,001 characters without media');
$mediaId = (int)$pdo->query("SELECT MAX(id) FROM `{$prefix}media`")->fetchColumn();
$refused($post('/api/v1/stream/posts.php', ['content' => str_repeat('a', 4990), 'media_id' => $mediaId]), 413, 'content_too_large', $tooLong, 'A post whose embedded media takes it past 5,000 characters');
bts_check($posts() === $before + 1, 'Neither post over the limit was created');

bts_finish('Remote API errors runtime regression');
