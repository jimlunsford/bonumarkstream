<?php
/**
 * Images too large for the memory PHP has left: HTTP regression test
 * (Work 66C).
 *
 * An image is judged by its size, read before anything decodes it: one
 * whose width × height × 8 bytes is more than memory_limit less what the
 * request already holds is refused, with a message that says to resize it.
 * On a disposable install whose server has a memory limit of 64 MB:
 *
 * - The numbers: an image 8000 × 8000 needs 512,000,000 bytes and does not
 *   fit; one 1000 × 1000 fits; with no memory limit, either fits.
 * - A Remote API upload of a PNG 8000 × 8000 pixels, a few kilobytes long,
 *   is refused with HTTP 422 and that message, saving nothing; a PNG
 *   400 × 300 is stored.
 * - A Commenter's profile picture 8000 × 8000 is refused with the same
 *   message, and the picture stays as it was.
 * - A cover that size, stored before, is not decoded when its Profile is
 *   shown: the page answers, and no smaller copy is made of it.
 *
 * BMS_IMAGE_MEMORY_TEST_SOURCE optionally selects the application tree to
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

/** A one-bit grayscale PNG $width × $height, all black: a few kilobytes whatever its size. */
function iml_png(int $width, int $height): string
{
    $raw = str_repeat("\0" . str_repeat("\0", intdiv($width + 7, 8)), $height);
    $chunk = static fn(string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $width, $height, 1, 0, 0, 0, 0)) . $chunk('IDAT', (string)gzcompress($raw, 9)) . $chunk('IEND', '');
}

/** An ordinary PNG $width × $height that GD draws. */
function iml_small_png(int $width, int $height): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefilledrectangle($image, 0, 0, $width, $height, (int)imagecolorallocate($image, 40, 80, 120));
    ob_start();
    imagepng($image);
    return (string)ob_get_clean();
}

/** Every file under media/, as paths from it. @return list<string> */
function iml_media_files(string $root): array
{
    $files = [];
    if (is_dir($root . '/media')) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/media', FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $files[] = substr($file->getPathname(), strlen($root . '/media/'));
            }
        }
    }
    sort($files);
    return $files;
}

$source = rtrim((string)getenv('BMS_IMAGE_MEMORY_TEST_SOURCE') ?: dirname(__DIR__), '/');

$site = bts_site_start([
    'source' => $source,
    'config' => [
        'site_name' => 'Image Memory Fixture', 'site_tagline' => 'Image memory',
        'remote_posting_enabled' => '1', 'remote_media_upload_enabled' => '1',
        'remote_posting_rate_limit_per_minute' => '600',
    ],
    'accounts' => ['commenter' => 'commenter'],
    'php_ini' => ['memory_limit=64M'],
]);
$root = bts_site($site)['root'];
$prefix = bts_site($site)['prefix'];
bts_expect(bts_site_answers($site), 'Isolated loopback server starts');

$large = iml_png(8000, 8000);
$size = @getimagesizefromstring($large);
bts_expect(is_array($size) && $size[0] === 8000 && $size[1] === 8000 && strlen($large) < 64 * 1024, 'The fixture PNG is 8000 × 8000 pixels in ' . strlen($large) . ' bytes');
$message = 'more than this server has the memory to process. Resize it to at most';

bts_section('The numbers', static function () use ($site): void {
    $numbers = (array)bts_run($site, <<<'PHP'
        ini_set('memory_limit', '64M');
        $limited = [bms_media_image_decode_bytes(8000, 8000), bms_media_image_fits_memory(8000, 8000), bms_media_image_fits_memory(1000, 1000)];
        ini_set('memory_limit', '-1');
        bts_out(['limited' => $limited, 'unlimited' => bms_media_image_fits_memory(8000, 8000)]);
        PHP);
    // JSON writes the float 512000000.0 as 512000000.
    bts_check_same($numbers, ['limited' => [512000000, false, true], 'unlimited' => true], 'Under 64 MB, 8000 × 8000 needs 512,000,000 bytes and does not fit, 1000 × 1000 fits; with no limit, 8000 × 8000 fits');
});

bts_section('A Remote API upload', static function () use ($site, $root, $prefix, $large, $message): void {
    $token = (string)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/api.php';
        $owner = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username = 'owner'")->fetchColumn();
        bts_out((string)(bms_api_create_token('Media', ['status:read', 'media:upload'], null, $owner)['plain_token'] ?? ''));
        PHP);
    bts_expect(strlen($token) > 30, 'A media token exists');
    $upload = static function (string $name, string $bytes) use ($site, $token): array {
        $jar = [];
        $response = bts_request($site, '/api/v1/media.php', $jar, null, [
            'method' => 'POST', 'body' => (string)json_encode(['filename' => $name, 'content_base64' => base64_encode($bytes), 'alt_text' => 'A test image']),
            'headers' => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'], 'timeout' => 120,
        ]);
        $json = json_decode($response['body'], true);
        return ['status' => $response['status'], 'json' => is_array($json) ? $json : [], 'body' => $response['body']];
    };
    $rows = static fn(): int => (int)bts_run($site, 'bts_out((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}media`")->fetchColumn());');

    $before = [$rows(), iml_media_files($root)];
    $refused = $upload('huge.png', $large);
    $error = is_array($refused['json']['error'] ?? null) ? $refused['json']['error'] : [];
    bts_check($refused['status'] === 422 && str_contains((string)($error['message'] ?? ''), 'This image is 8000 × 8000 pixels, ' . $message), 'The API refuses a PNG 8000 × 8000 with HTTP 422 and a message to resize it (' . bts_show(substr($refused['body'], 0, 300)) . ')');
    bts_check_same([$rows(), iml_media_files($root)], $before, 'The refused upload leaves no media item and no file');

    $stored = $upload('small.png', iml_small_png(400, 300));
    $media = is_array($stored['json']['media'] ?? null) ? $stored['json']['media'] : [];
    bts_check(in_array($stored['status'], [200, 201], true) && (int)($media['width'] ?? 0) === 400, 'The API stores a PNG 400 × 300 under the same limit (' . bts_show(substr($stored['body'], 0, 200)) . ')');
});

bts_section('A profile picture', static function () use ($site, $root, $large, $message): void {
    $commenter = bts_login($site, 'commenter', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
    $userId = (int)(bts_row($site, 'users', 'username = ?', ['commenter'])['id'] ?? 0);
    $page = bts_request($site, '/account.php?section=profile', $commenter);
    $fields = [];
    foreach (bts_form_fields($page['body'], 'profile-edit-form') as $name => $value) {
        if (!str_ends_with((string)$name, '[]')) {
            $fields[(string)$name] = (string)$value;
        }
    }
    $before = iml_media_files($root);
    $response = bts_request($site, '/account.php?section=profile', $commenter, $fields, ['files' => ['avatar' => ['huge.png', 'image/png', $large], 'cover_image' => ['', 'application/octet-stream', '']], 'timeout' => 120]);
    $after = bts_row($site, 'users', 'id = ?', [$userId]);
    bts_check($response['status'] === 200 && str_contains(html_entity_decode($response['body'], ENT_QUOTES, 'UTF-8'), 'This image is 8000 × 8000 pixels, ' . $message), 'Edit Profile refuses a picture 8000 × 8000 with a message to resize it (HTTP ' . $response['status'] . ')');
    bts_check((string)($after['avatar_path'] ?? '?') === '' && iml_media_files($root) === $before, 'The refused picture stores nothing, and the account has no picture');
});

bts_section('A cover stored before', static function () use ($site, $root, $large): void {
    $ownerId = (int)(bts_row($site, 'users', 'username = ?', ['owner'])['id'] ?? 0);
    $cover = 'media/profile-covers/' . $ownerId . '/cover-20240101000000-0f0e0d0c.png';
    @mkdir(dirname($root . '/' . $cover), 0755, true);
    file_put_contents($root . '/' . $cover, $large);
    bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/profiles.php';
        bms_profile_identity_save((int)$arguments['owner'], ['cover_image_path' => $arguments['cover']], ['cover_image_path']);
        PHP, ['owner' => $ownerId, 'cover' => $cover]);
    bts_expect((string)(bts_row($site, 'user_profiles', 'user_id = ?', [$ownerId], 'user_id ASC')['cover_image_path'] ?? '') === $cover, 'The owner has a cover 8000 × 8000 stored before');
    $guest = [];
    $response = bts_request($site, '/profile/owner', $guest, null, ['timeout' => 120]);
    $copies = glob($root . '/media/_generated/profile-covers/' . $ownerId . '/cover-20240101000000-0f0e0d0c-*') ?: [];
    bts_check($response['status'] === 200 && str_contains($response['body'], '</html>'), 'The owner\'s Profile answers (HTTP ' . $response['status'] . ')');
    bts_check($copies === [], 'No copy of the cover is made: it is not decoded (' . bts_show(array_map('basename', $copies)) . ')');
});

bts_finish('Image memory limit test');
