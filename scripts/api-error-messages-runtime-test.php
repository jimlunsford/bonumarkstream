<?php
/**
 * Remote API errors (Work 54): a client gets Bonumark's own reason or the
 * general message, never a database error.
 *
 * Media upload (POST /api/v1/media) and media import (POST
 * /api/v1/media/import) answer a refused file with 422 and Bonumark's
 * reason. When the media table refuses the row (a renamed column), each
 * must answer the API's general 500, with no SQL in the body, and the
 * error log must keep the detail.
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
$download = "        \$download = bms_import_download_remote_image(\$url);\n";
if (substr_count($apiSource, $download) !== 1) {
    throw new RuntimeException('Cannot instrument the media import download.');
}
file_put_contents($apiPath, str_replace($download, "        \$download = is_file(dirname(__DIR__) . '/api-download-double.png') ? (static function (): array { \$copy = (string)tempnam(sys_get_temp_dir(), 'bms-api-double-'); copy(dirname(__DIR__) . '/api-download-double.png', \$copy); return ['path' => \$copy, 'mime' => 'image/png', 'size' => (int)filesize(\$copy), 'filename' => 'imported.png']; })() : bms_import_download_remote_image(\$url);\n", $apiSource));

require $root . '/_bonumark_stream/app/api.php';
$pdo = bms_db();
$ownerId = (int)bts_row($site, 'users', "username = 'owner'")['id'];
$created = bms_api_create_token('API errors probe', ['status:read', 'media:upload'], null, $ownerId);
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
$mediaRows = static fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}media`")->fetchColumn();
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
$response = $upload('probe.png', 'This is not an image.');
bts_expect($response['status'] === 422 && ($response['json']['error']['code'] ?? '') === 'media_upload_invalid' && ($response['json']['error']['message'] ?? '') === 'The uploaded file does not appear to be a valid image.', 'A refused upload answers 422 with Bonumark\'s reason');

// The media table refuses the row.
$rows = $mediaRows();
$pdo->exec("ALTER TABLE `{$prefix}media` RENAME COLUMN `caption` TO `refused_unavailable_column`");
try {
    $uploadResponse = $upload('probe.png', $png);
    $importResponse = $import();
} finally {
    $pdo->exec("ALTER TABLE `{$prefix}media` RENAME COLUMN `refused_unavailable_column` TO `caption`");
}
$general($uploadResponse, 'Media upload with a database error');
$general($importResponse, 'Media import with a database error');
$logged('A media request with a database error');
bts_expect($mediaRows() === $rows, 'Neither request stored a media row');

bts_finish('Remote API errors runtime regression');
