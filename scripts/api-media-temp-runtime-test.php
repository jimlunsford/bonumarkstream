<?php
/**
 * Remote API media upload (POST /api/v1/media): no file of an upload is
 * left in the temporary folder, however the request ends (Work 64B).
 *
 * A JSON upload's image is written to a file of its own in the system's
 * temporary folder (bms-api-media-*); a multipart upload's file is PHP's
 * (php and six characters). After each request below the test checks that
 * folder, which the harness gives the run and the site's server alone:
 *
 * - a stored upload, JSON and multipart;
 * - every refusal, before the file is written (token, scope, method, body,
 *   name, content, size, rate limit) and after (uploads turned off, a
 *   placeholder, alt text, a file that is not an image, a database error);
 * - a temporary file that cannot be written whole (a server whose file
 *   size limit is smaller than the image);
 * - a client that sends the upload and goes away without reading the
 *   answer, for a stored and a refused upload;
 * - a request that PHP's time limit stops part way, while it works on a
 *   large image (SKIP when the upload finishes within the limit);
 * - the uploads a post embeds (POST /api/v1/stream/posts), stored and
 *   refused.
 *
 * Runs against a disposable install (scripts/fixtures/disposable-site.php).
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and
 * removed. Application files, sessions and the loopback servers are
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
    'config' => ['site_name' => 'API Media Fixture', 'site_tagline' => 'API media', 'remote_posting_enabled' => '1', 'remote_media_upload_enabled' => '1'],
]);
$prefix = bts_site($site)['prefix'];
$root = bts_site($site)['root'];
$temp = sys_get_temp_dir();

require $root . '/_bonumark_stream/app/api.php';
$pdo = bms_db();
$ownerId = (int)bts_row($site, 'users', "username = 'owner'")['id'];
$token = (string)(bms_api_create_token('Media temp probe', ['status:read', 'media:upload', 'stream:draft'], null, $ownerId)['plain_token'] ?? '');
$readOnly = (string)(bms_api_create_token('Media temp read-only', ['status:read'], null, $ownerId)['plain_token'] ?? '');

bts_expect(bts_site_answers($site) && strlen($token) > 30 && strlen($readOnly) > 30, 'Isolated loopback server starts and the tokens exist');
bts_expect(is_dir($temp) && is_writable($temp), 'The run has a temporary folder of its own');
// No limit of the API's is reached by accident; one section lowers it.
$pdo->prepare("INSERT INTO `{$prefix}settings` (setting_key, setting_value, updated_at) VALUES ('remote_posting_rate_limit_per_minute', '600', UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute();
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

/** A PNG of $width by $height pixels; $noise fills it with random colours, which do not compress. */
$png = static function (int $width, int $height, bool $noise = false): string {
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, (int)imagecolorallocate($image, 40, 120, 200));
    if ($noise) {
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                imagesetpixel($image, $x, $y, random_int(0, 0xFFFFFF));
            }
        }
    } else {
        for ($x = 0; $x < $width; $x += 7) {
            imageline($image, $x, 0, $width - 1 - $x, $height - 1, (int)imagecolorallocate($image, $x % 256, 200, 90));
        }
    }
    ob_start();
    imagepng($image);
    return (string)ob_get_clean();
};
$image = $png(8, 8);
$placeholder = $png(1, 1);

// The files of uploads in the temporary folder: the API's and PHP's.
$leftovers = static function () use ($temp): array {
    clearstatcache();
    $found = [];
    foreach ((array)scandir($temp) as $name) {
        if (preg_match('/^(bms-api-media-.+|php[A-Za-z0-9]{6})$/D', (string)$name) === 1) {
            $found[] = (string)$name;
        }
    }
    return $found;
};
// The folder is checked until the request has ended, at most five seconds. A file found is
// removed after the check fails, so that the next check sees only its own request's files.
$clean = static function (string $label) use ($leftovers, $temp): void {
    $deadline = microtime(true) + 5.0;
    while (($found = $leftovers()) !== [] && microtime(true) < $deadline) {
        usleep(50000);
    }
    bts_check($found === [], $label . ': no file of the upload is left in the temporary folder' . ($found !== [] ? ' (' . implode(', ', $found) . ')' : ''));
    foreach ($found as $name) {
        @unlink($temp . '/' . $name);
    }
};
$mediaRows = static fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}media`")->fetchColumn();
$auditRows = static fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}api_audit_log`")->fetchColumn();
$setting = static function (string $key, string $value) use ($pdo, $prefix): void {
    $pdo->prepare("INSERT INTO `{$prefix}settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$key, $value]);
};

/** A request to the media endpoint; $address sends it to another server of the same site. */
$send = static function (array $options, string $bearer = '', string $path = '/api/v1/media.php', string $address = '') use ($site, $token): array {
    $cookies = [];
    $bearer = $bearer === '' ? $token : $bearer;
    $options['headers'] = array_merge((array)($options['headers'] ?? []), $bearer === '-' ? [] : ['Authorization: Bearer ' . $bearer]);
    $url = ($address === '' ? bts_site($site)['base'] : 'http://' . $address . bts_site($site)['path']) . $path;
    $response = bts_http($url, $cookies, $options['form'] ?? null, $options);
    return $response + ['json' => json_decode($response['body'], true)];
};
$json = static fn(array $payload, string $bearer = '', string $path = '/api/v1/media.php', string $address = ''): array => $send(['body' => json_encode($payload, JSON_UNESCAPED_SLASHES), 'headers' => ['Content-Type: application/json']], $bearer, $path, $address);
$upload = static fn(string $name, string $bytes, array $extra = [], string $address = ''): array => $json($extra + ['filename' => $name, 'content_base64' => base64_encode($bytes), 'alt_text' => 'Probe image'], '', '/api/v1/media.php', $address);
$code = static fn(array $response): string => (string)($response['json']['error']['code'] ?? '');

/** Check one answer, then the temporary folder. */
$answer = static function (string $label, array $response, int $status, string $expectedCode = '') use ($code, $clean): void {
    $got = $response['status'] . ($code($response) !== '' ? ' ' . $code($response) : '');
    bts_check($response['status'] === $status && ($expectedCode === '' || $code($response) === $expectedCode), $label . ': HTTP ' . $status . ($expectedCode !== '' ? ' ' . $expectedCode : '') . ' (' . $got . ')');
    $clean($label);
};

/** Another server for the same site, with extra PHP settings and an optional shell prefix; returns its address. */
$servers = [];
$server = static function (array $ini, string $shell = '') use ($site, &$servers): string {
    $command = bts_site($site)['command'];
    $at = array_search('-S', $command, true);
    $address = bts_free_address();
    $command[(int)$at + 1] = $address;
    foreach ($ini as $setting) {
        array_splice($command, 1, 0, ['-d', $setting]);
    }
    if ($shell !== '') {
        $command = array_merge(['sh', '-c', $shell . ' exec "$@"', 'sh'], $command);
    }
    $servers[$address] = bts_start($command, bts_temp_file('server', '.log'), bts_site($site)['root'], null, $address);
    if (!bts_wait_for_address($address)) {
        throw new RuntimeException('A second loopback server for the site did not start.');
    }
    return $address;
};
$stopServer = static function (string $address) use (&$servers): void {
    bts_stop($servers[$address] ?? null);
    bts_end_processes(bts_server_processes($address));
    unset($servers[$address]);
};

/** Send a request and go away without reading the answer; wait until the site has recorded it. */
$abandon = static function (string $label, string $body, string $contentType) use ($site, $token, $auditRows): bool {
    $before = $auditRows();
    $address = bts_site($site)['address'];
    $socket = stream_socket_client('tcp://' . $address, $errorNumber, $errorMessage, 5.0);
    if ($socket === false) {
        bts_check(false, $label . ': the request could be sent (' . $errorMessage . ')');
        return false;
    }
    fwrite($socket, 'POST ' . bts_site($site)['path'] . "/api/v1/media.php HTTP/1.1\r\nHost: {$address}\r\nAuthorization: Bearer {$token}\r\nContent-Type: {$contentType}\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
    fclose($socket);
    $deadline = microtime(true) + 15.0;
    while ($auditRows() === $before && microtime(true) < $deadline) {
        usleep(50000);
    }
    return bts_check($auditRows() > $before, $label . ': the site handled the request after the client went away');
};

bts_section('A stored upload leaves no file', static function () use ($upload, $send, $image, $answer, $mediaRows): void {
    bts_expect($mediaRows() === 0, 'The media library starts empty');
    $answer('JSON upload', $upload('probe.png', $image), 201);
    bts_check($mediaRows() === 1, 'The JSON upload is in the media library');
    $answer('Multipart upload', $send(['form' => ['alt_text' => 'Probe image'], 'files' => ['file' => ['probe.png', 'image/png', $image]]]), 201);
    bts_check($mediaRows() === 2, 'The multipart upload is in the media library');
});

bts_section('Refused before the upload is written', static function () use ($send, $json, $upload, $image, $answer, $clean, $readOnly, $setting): void {
    $answer('No token', $json(['filename' => 'probe.png', 'content_base64' => base64_encode($image)], '-'), 401, 'missing_bearer_token');
    $answer('Unknown token', $json(['filename' => 'probe.png', 'content_base64' => base64_encode($image)], 'bms_' . str_repeat('0', 40)), 401, 'invalid_bearer_token');
    $answer('Token without media:upload', $json(['filename' => 'probe.png', 'content_base64' => base64_encode($image)], $readOnly), 403, 'missing_scope');
    $answer('GET', $send(['method' => 'GET']), 405, 'method_not_allowed');
    $answer('Empty JSON body', $send(['body' => '', 'headers' => ['Content-Type: application/json']]), 400, 'missing_json_body');
    $answer('Body that is not JSON', $send(['body' => '{"filename":', 'headers' => ['Content-Type: application/json']]), 400, 'invalid_json');
    $answer('Body over the size limit', $send(['body' => '{"filename":"big.png","content_base64":"' . str_repeat('A', (int)ceil(bms_current_media_upload_limit_bytes() * 1.6) + 1024) . '"}', 'headers' => ['Content-Type: application/json']]), 413, 'payload_too_large');
    $answer('No file name', $json(['content_base64' => base64_encode($image)]), 422, 'media_filename_required');
    $answer('No content', $json(['filename' => 'probe.png']), 422, 'media_content_required');
    $answer('Content that is not base64', $json(['filename' => 'probe.png', 'content_base64' => '!!!not base64!!!']), 400, 'invalid_media_base64');
    $setting('media_upload_limit_mb', '1');
    $answer('Image over the upload limit', $upload('big.png', str_repeat("\x89", 1024 * 1024 + 1)), 413, 'media_too_large');
    $setting('media_upload_limit_mb', '10');
    // The lowest limit the API takes: the token's requests so far reach it within a few more.
    $setting('remote_posting_rate_limit_per_minute', '5');
    $limited = [];
    for ($attempt = 0; $attempt < 8 && ($limited === [] || $limited['status'] !== 429); $attempt++) {
        $limited = $upload('probe.png', $image);
        if ($limited['status'] !== 429) {
            $clean('Upload under the rate limit');
        }
    }
    $answer('Over the rate limit', $limited, 429, 'rate_limited');
    $setting('remote_posting_rate_limit_per_minute', '600');
});

bts_section('Refused after the upload is written', static function () use ($upload, $send, $image, $placeholder, $answer, $setting, $pdo, $prefix, $mediaRows): void {
    $before = $mediaRows();
    $setting('remote_media_upload_enabled', '0');
    $answer('Uploads turned off', $upload('probe.png', $image), 403, 'remote_media_upload_disabled');
    $answer('Uploads turned off, multipart', $send(['files' => ['file' => ['probe.png', 'image/png', $image]]]), 403, 'remote_media_upload_disabled');
    $setting('remote_media_upload_enabled', '1');
    $answer('Placeholder image', $upload('placeholder.png', $placeholder), 422, 'placeholder_media_rejected');
    $answer('Alt text over 255 characters', $upload('probe.png', $image, ['alt_text' => str_repeat('a', 256)]), 422, 'alt_text_invalid');
    $answer('A file that is not an image', $upload('probe.png', 'This is not an image.'), 422, 'media_upload_invalid');
    $answer('A file that is not an image, multipart', $send(['files' => ['file' => ['probe.png', 'image/png', 'This is not an image.']]]), 422, 'media_upload_invalid');
    // The media table refuses the row: a column the insert names is renamed for the request.
    $pdo->exec("ALTER TABLE `{$prefix}media` CHANGE `caption` `caption_hidden` TEXT NULL");
    try {
        $answer('Database error', $upload('probe.png', $image), 500, 'server_error');
        $answer('Database error, multipart', $send(['files' => ['file' => ['probe.png', 'image/png', $image]]]), 500, 'server_error');
    } finally {
        $pdo->exec("ALTER TABLE `{$prefix}media` CHANGE `caption_hidden` `caption` TEXT NULL");
    }
    bts_check($mediaRows() === $before, 'No refused upload is in the media library');
});

bts_section('A temporary file that cannot be written whole', static function () use ($server, $stopServer, $upload, $png, $answer): void {
    // The second server may write files of 4 KiB at most, so the image's copy is cut short. The
    // request body stays under the 16 KiB PHP keeps in memory, which it would otherwise write to a file.
    $address = $server([], "trap '' XFSZ; ulimit -f 8;");
    try {
        $large = $png(48, 48, true);
        bts_expect(strlen($large) > 4096 && strlen(base64_encode($large)) < 15000, 'The image is larger than the server may write, and its request is under 16 KiB (' . strlen($large) . ' bytes)');
        $answer('Temporary file cut short', $upload('large.png', $large, [], $address), 500, 'media_temp_failed');
    } finally {
        $stopServer($address);
    }
});

bts_section('A client that goes away before the answer', static function () use ($abandon, $image, $clean, $mediaRows): void {
    $before = $mediaRows();
    if ($abandon('Stored upload, client gone', (string)json_encode(['filename' => 'probe.png', 'content_base64' => base64_encode($image)]), 'application/json')) {
        $clean('Stored upload, client gone');
        bts_check($mediaRows() === $before + 1, 'The upload the client left is in the media library');
    }
    if ($abandon('Refused upload, client gone', (string)json_encode(['filename' => 'probe.png', 'content_base64' => base64_encode('This is not an image.')]), 'application/json')) {
        $clean('Refused upload, client gone');
    }
    $boundary = 'bts-' . bin2hex(random_bytes(8));
    $multipart = "--{$boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"probe.png\"\r\nContent-Type: image/png\r\n\r\n{$image}\r\n--{$boundary}--\r\n";
    if ($abandon('Multipart upload, client gone', $multipart, 'multipart/form-data; boundary=' . $boundary)) {
        $clean('Multipart upload, client gone');
    }
});

bts_section('A request that PHP stops part way', static function () use ($server, $stopServer, $upload, $png, $code, $clean, $leftovers): void {
    // A large image takes the server more than its one second of CPU time.
    $address = $server(['max_execution_time=1']);
    try {
        $large = $png(4000, 4000);
        $response = $upload('large.png', $large, [], $address);
        if ($response['status'] === 201) {
            bts_skip('Stopped request', 'the server stored the 4000 by 4000 image within its one-second time limit, so the request was not stopped');
        } else {
            bts_check($response['status'] === 500 && $code($response) === 'server_error', 'The time limit stopped the request, which answers the general error (HTTP ' . $response['status'] . ', ' . $code($response) . ')');
            $clean('Request stopped by the time limit');
        }
    } finally {
        $stopServer($address);
    }
});

bts_section('Uploads a post embeds', static function () use ($json, $image, $answer, $pdo, $prefix): void {
    $posts = static fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}posts`")->fetchColumn();
    $before = $posts();
    $answer('Post with an embedded upload', $json(['content' => 'A post with an image.', 'media_upload' => ['filename' => 'probe.png', 'content_base64' => base64_encode($image), 'alt_text' => 'Probe image']], '', '/api/v1/stream/posts.php'), 201);
    bts_check($posts() === $before + 1, 'The post with the embedded upload was created');
    $answer('Post with an embedded file that is not an image', $json(['content' => 'A post with a file.', 'media_upload' => ['filename' => 'probe.png', 'content_base64' => base64_encode('This is not an image.')]], '', '/api/v1/stream/posts.php'), 422, 'media_upload_invalid');
    bts_check($posts() === $before + 1, 'The post with the refused upload was not created');
});

bts_finish('API media temporary files test');
