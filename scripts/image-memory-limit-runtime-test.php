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
 * And what else image processing takes (Work 85B):
 *
 * - A JPEG in 64 scans is stored, and one in 65 is refused, by Edit Profile,
 *   Media Library and the Remote API, with a message to save it again. What
 *   follows a photo's end, as in one that moves, isn't counted.
 * - The frames of a GIF and a WebP are counted. Imagick, where PHP has it,
 *   reads only the first, so a small GIF of 1,500 frames takes little
 *   memory, and its limits are as they were afterwards. A moving WebP with
 *   too many pixels isn't opened.
 * - An upload's sizes are made from one decode.
 * - A commenter stores 20 pictures on their Profile in an hour, and the
 *   owner any number.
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

/** A progressive JPEG $width × $height in $scans scans: its last one again and again, after the bytes $before. */
function iml_jpeg(int $width, int $height, int $scans, string $before = ''): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefilledellipse($image, intdiv($width, 2), intdiv($height, 2), intdiv($width, 2), intdiv($height, 2), (int)imagecolorallocate($image, 40, 80, 120));
    imageinterlace($image, true);
    ob_start();
    imagejpeg($image, null, 80);
    $jpeg = (string)ob_get_clean();
    $last = strrpos($jpeg, "\xFF\xDA");
    return substr($jpeg, 0, -2) . $before . str_repeat(substr($jpeg, $last, -2), $scans - substr_count($jpeg, "\xFF\xDA")) . "\xFF\xD9";
}

/** A GIF $side × $side of $frames frames, all alike. */
function iml_gif(int $side, int $frames): string
{
    $image = imagecreate($side, $side);
    imagecolorallocate($image, 40, 80, 120);
    ob_start();
    imagegif($image);
    $gif = (string)ob_get_clean();
    $at = 13 + ((ord($gif[10]) & 0x80) !== 0 ? 3 << ((ord($gif[10]) & 7) + 1) : 0);
    return substr($gif, 0, $at) . str_repeat(substr($gif, $at, -1), $frames) . ';';
}

/** A moving WebP $side × $side of $frames frames, all alike. */
function iml_webp(int $side, int $frames): string
{
    $image = imagecreatetruecolor($side, $side);
    ob_start();
    imagewebp($image, null, 50);
    $still = substr((string)ob_get_clean(), 12);
    $three = static fn(int $value): string => substr(pack('V', $value), 0, 3);
    $chunk = static fn(string $name, string $data): string => $name . pack('V', strlen($data)) . $data . (strlen($data) % 2 === 1 ? "\0" : '');
    $frame = $chunk('ANMF', $three(0) . $three(0) . $three($side - 1) . $three($side - 1) . $three(100) . "\0" . $still);
    $body = 'WEBP' . $chunk('VP8X', "\x02\0\0\0" . $three($side - 1) . $three($side - 1)) . $chunk('ANIM', "\0\0\0\0\0\0") . str_repeat($frame, $frames);
    return 'RIFF' . pack('V', strlen($body)) . $body;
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
        bts_out(['limited' => $limited, 'unlimited' => [bms_media_image_fits_memory(6000, 6000), bms_media_image_fits_memory(12000, 12000), bms_media_image_too_large_message(12000, 12000)]]);
        PHP);
    // JSON writes the float 512000000.0 as 512000000. 512 MB is 67.1 megapixels, less what the request holds.
    $left = preg_match('/at most (6[5-7]\.\d) megapixels/', (string)($numbers['unlimited'][2] ?? ''), $match) === 1 ? $match[1] : 'none';
    bts_check_same($numbers, ['limited' => [512000000, false, true], 'unlimited' => [true, false, 'This image is 12000 × 12000 pixels, more than this server has the memory to process. Resize it to at most ' . (string)$left . ' megapixels and upload it again.']], 'Under 64 MB, 8000 × 8000 needs 512,000,000 bytes and does not fit, 1000 × 1000 fits; with no limit, images have 512 MB: 6000 × 6000 fits, 12000 × 12000 does not');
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

bts_section('A JPEG in many scans', static function () use ($site, $prefix): void {
    $pdo = bts_pdo();
    $again = 'This photo is saved in more than 64 passes, which take a server too long to read. Open it in a photo app, save it again as a normal JPEG, and upload that.';
    $token = (string)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/api.php';
        bts_out((string)(bms_api_create_token('Scans', ['status:read', 'media:upload'], null, (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username = 'owner'")->fetchColumn())['plain_token'] ?? ''));
        PHP);
    $owner = bts_login($site);
    $send = [
        'Edit Profile' => static function (string $jpeg) use ($site): string {
            $jar = bts_login($site, 'commenter');
            $fields = array_filter(bts_form_fields(preg_replace('#<template.*?</template>#s', '', bts_request($site, '/account.php?section=profile', $jar)['body']) ?? '', 'profile-edit-form'), static fn(string $name): bool => !str_ends_with($name, '[]'), ARRAY_FILTER_USE_KEY);
            $answer = bts_request($site, '/account.php?section=profile', $jar, $fields, ['files' => ['avatar' => ['p.jpg', 'image/jpeg', $jpeg]]]);
            return $answer['status'] === 302 ? 'stored' : html_entity_decode($answer['body'], ENT_QUOTES);
        },
        'Media Library' => static function (string $jpeg) use ($site, &$owner): string {
            $fields = bts_form_fields(bts_request($site, '/admin/media-upload.php', $owner)['body'], 'name="media_file"');
            $answer = bts_request($site, '/admin/media-upload.php', $owner, $fields, ['files' => ['media_file' => ['p.jpg', 'image/jpeg', $jpeg]]]);
            return $answer['status'] === 302 ? 'stored' : html_entity_decode($answer['body'], ENT_QUOTES);
        },
        'the Remote API' => static function (string $jpeg) use ($site, $token): string {
            $jar = [];
            $answer = bts_request($site, '/api/v1/media.php', $jar, null, ['method' => 'POST', 'body' => (string)json_encode(['filename' => 'p.jpg', 'content_base64' => base64_encode($jpeg)]), 'headers' => ['Authorization: Bearer ' . $token, 'Content-Type: application/json']]);
            return in_array($answer['status'], [200, 201], true) ? 'stored' : (string)(json_decode($answer['body'], true)['error']['message'] ?? $answer['body']);
        },
    ];
    // A photo that moves has a film after its end, with bytes of any kind.
    $photo = iml_jpeg(320, 240, 10) . str_repeat("film\xFF\xDA\0\x08", 500);
    // A marker that has no length: what follows it is read like the rest.
    $after = iml_jpeg(320, 240, 65, "\xFF\x01");
    bts_check(@imagecreatefromstring($after) instanceof GdImage && str_contains($send['Edit Profile']($after), $again), 'Sixty-five scans, most of them after a marker that has no length, are refused too');
    foreach ($send as $where => $upload) {
        bts_check_same([$upload(iml_jpeg(320, 240, 64)), str_contains($upload(iml_jpeg(320, 240, 65)), $again), $upload($photo)], ['stored', true, 'stored'], $where . ': 64 scans, whether 65 are refused with the message, and a photo that moves');
    }
});

bts_section('Frames', static function () use ($site): void {
    $files = [];
    foreach (['still.gif' => iml_gif(60, 1), 'moving.gif' => iml_gif(60, 7), 'moving.webp' => iml_webp(60, 5), 'large.webp' => iml_webp(1000, 17), 'still.png' => iml_small_png(60, 60), 'many.gif' => iml_gif(500, 1500)] as $name => $bytes) {
        $files[$name] = bts_temp_file('frames', '-' . $name);
        file_put_contents($files[$name], $bytes);
    }
    $seen = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/media.php';
        $seen = [];
        foreach ($arguments as $name => $file) {
            $frames = bms_media_image_frames($file);
            $seen[$name] = [$frames['count'], (int)$frames['pixels']];
        }
        bts_out($seen);
        PHP, $files);
    bts_check_same($seen, ['still.gif' => [1, 3600], 'moving.gif' => [7, 3600], 'moving.webp' => [5, 18000], 'large.webp' => [17, 17000000], 'still.png' => [1, 0], 'many.gif' => [1500, 250000]], 'The frames of each, and the pixels decoded for the first');
    if (!class_exists('Imagick')) {
        bts_skip('Imagick opens the first frame alone', 'this PHP has no Imagick');
        return;
    }
    $opened = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/media.php';
        $limits = static fn(): array => array_map(static fn(int $type): string => (string)Imagick::getResourceLimit($type), [Imagick::RESOURCETYPE_MEMORY, Imagick::RESOURCETYPE_MAP, Imagick::RESOURCETYPE_DISK, Imagick::RESOURCETYPE_TIME]);
        $peak = static fn(): int => preg_match('/VmHWM:\s+(\d+)/', (string)@file_get_contents('/proc/self/status'), $match) === 1 ? intdiv((int)$match[1], 1024) : 0;
        $before = $limits();
        $was = $peak();
        $inside = [];
        $size = bms_media_with_imagick($arguments['many.gif'], static function (Imagick $image) use ($limits, &$inside): array {
            $inside = $limits();
            $image->resizeImage(192, 192, Imagick::FILTER_LANCZOS, 1, true);
            return [$image->getNumberImages(), $image->getImageWidth()];
        });
        $took = $peak() - $was;
        $failed = '';
        try {
            bms_media_with_imagick($arguments['moving.gif'], static fn(Imagick $image): mixed => throw new RuntimeException('stopped'));
        } catch (RuntimeException $e) {
            $failed = $e->getMessage();
        }
        bts_out(['size' => $size, 'took' => $took, 'lower' => $inside !== $before && max(array_map('floatval', array_slice($inside, 0, 3))) < 100000000.0 && $inside[3] === $before[3], 'after' => $limits() === $before, 'failed' => $failed,
            'moving' => bms_media_with_imagick($arguments['moving.webp'], static fn(Imagick $image): int => $image->getNumberImages()), 'large' => bms_media_with_imagick($arguments['large.webp'], static fn(Imagick $image): int => $image->getNumberImages())]);
        PHP, $files);
    fwrite(STDOUT, '  The GIF of 1,500 frames took ' . $opened['took'] . " MB\n");
    bts_check_same([$opened['size'], $opened['took'] < 100], [[1, 192], true], 'A GIF of 1,500 frames: the frames opened and the width it is resized to, and whether that took under 100 MB');
    bts_check_same([$opened['lower'], $opened['after'], $opened['failed']], [true, true, 'stopped'], 'Imagick\'s limits are lower while it works, but for its time, and as they were after it, also when the work fails');
    // Where the server gives Imagick less memory than a picture takes, or has
    // it keep all but small pictures in files, it goes on there. And when the
    // request ends meanwhile, as it does past its time, the limits are as they
    // were: read at the very end. Nothing after the call runs then, a finally
    // block neither. Some builds of PHP end the whole process when memory runs
    // out, so that isn't how it ends here.
    $photo = bts_temp_file('frames', '-photo.jpg');
    $image = imagecreatetruecolor(3000, 2000);
    imagejpeg($image, $photo, 80);
    $run = bts_capture([PHP_BINARY, '-d', 'memory_limit=256M', '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=', '-r', <<<'PHP'
        require $argv[1] . '/_bonumark_stream/app/media.php';
        // With a small area, every larger picture is kept in files, however much memory there is.
        $area = Imagick::getResourceLimit(Imagick::RESOURCETYPE_AREA);
        Imagick::setResourceLimit(Imagick::RESOURCETYPE_AREA, 16384);
        $small = bms_media_with_imagick($argv[3], static fn(Imagick $image): int => $image->getImageWidth());
        Imagick::setResourceLimit(Imagick::RESOURCETYPE_AREA, $area < PHP_INT_MAX ? (int)$area : PHP_INT_MAX);
        Imagick::setResourceLimit(Imagick::RESOURCETYPE_MEMORY, 16 * 1048576);
        $limits = static fn(): array => array_map(static fn(int $type): string => (string)Imagick::getResourceLimit($type), [Imagick::RESOURCETYPE_MEMORY, Imagick::RESOURCETYPE_MAP, Imagick::RESOURCETYPE_DISK]);
        $before = $limits();
        $turned = bms_media_with_imagick($argv[2], static function (Imagick $image): array {
            $image->rotateImage('black', 90);
            return [$image->getImageWidth(), $image->getImageHeight()];
        });
        bms_media_with_imagick($argv[2], static function () use ($limits, $before, $turned, $small): void {
            $inside = $limits() !== $before;
            register_shutdown_function(static function () use ($limits, $before, $turned, $small, $inside): void {
                echo json_encode([$turned, $small, $inside, $limits() === $before]);
            });
            exit;
        });
        PHP, bts_site($site)['root'], $photo, $files['many.gif']]);
    if (!is_array(json_decode($run['stdout'], true))) {
        fwrite(STDOUT, '  It ended with status ' . bts_show($run['status']) . ' and said: ' . trim(substr($run['stdout'] . "\n" . $run['stderr'], 0, 2000)) . "\n");
    }
    bts_check_same(json_decode($run['stdout'], true), [[2000, 3000], 500, true, true], 'With 16 MB of memory for Imagick, a photo of 6 megapixels is turned: its size, the width of a GIF that has to be kept in files, whether the limits differ while Imagick works, and whether they are put back when the request ends then');
    bts_check_same([$opened['moving'], $opened['large'] ?? null], [1, null], 'A moving WebP is opened at its first frame, and one of 17 megapixels in its frames isn\'t');
});

bts_section('One decode for an upload', static function () use ($site): void {
    $file = bts_temp_file('once', '.png');
    file_put_contents($file, iml_small_png(900, 600));
    $once = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/media.php';
        $file = $arguments[0];
        $clean = __DIR__ . '/media/once.png';
        $same = bms_media_decoding_once($clean, static function () use ($file, $clean): array {
            $cleaned = bms_media_privacy_clean_with_gd($file, $clean, 'image/png');
            $first = bms_media_gd_image($clean, 'imagecreatefrompng');
            // Another file is decoded each time, and doesn't take its place.
            $other = bms_media_gd_image($file, 'imagecreatefrompng') !== bms_media_gd_image($file, 'imagecreatefrompng');
            return [$cleaned, $first !== null && $first === bms_media_gd_image($clean, 'imagecreatefrompng'), $other];
        });
        $after = bms_media_gd_image($clean, 'imagecreatefrompng') !== bms_media_gd_image($clean, 'imagecreatefrompng');
        unlink($clean);
        bts_out([...$same, $after]);
        PHP, [$file]);
    bts_check_same($once, [true, true, true, true], 'The upload is cleaned, its sizes get the image it was cleaned to, another file is decoded by itself, and nothing is kept afterwards');
});

bts_section('Twenty pictures in an hour', static function () use ($site, $prefix): void {
    bts_pdo()->exec("DELETE FROM `{$prefix}throttle_hits`");
    $save = static function (array &$jar, int $photos) use ($site): string {
        $html = preg_replace('#<template.*?</template>#s', '', bts_request($site, '/account.php?section=profile', $jar)['body']) ?? '';
        $fields = array_filter(bts_form_fields($html, 'profile-edit-form'), static fn(string $name): bool => !str_ends_with($name, '[]') && !str_starts_with($name, 'profile_photos'), ARRAY_FILTER_USE_KEY);
        $files = ['avatar' => ['p.png', 'image/png', iml_small_png(40, 40)], 'cover_image' => ['c.png', 'image/png', iml_small_png(60, 40)]];
        $answer = bts_request($site, '/account.php?section=profile', $jar, $fields, ['files' => array_slice($files, 0, $photos)]);
        return $answer['status'] === 302 ? 'saved' : (preg_match('/account-notice-error">([^<]*)/', $answer['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES) : 'HTTP ' . $answer['status']);
    };
    $commenter = bts_login($site, 'commenter');
    $answers = [];
    foreach ([2, 2, 2, 2, 2, 2, 2, 2, 2, 1, 2, 1, 1, 0] as $count) {
        $answers[] = $save($commenter, $count);
    }
    $refused = 'A Profile takes up to 20 pictures in an hour. Try again in about 60 minutes, or save the rest without a picture now. Nothing was saved, and a picture has to be chosen again.';
    bts_check_same(array_slice($answers, 0, 10), array_fill(0, 10, 'saved'), 'Nineteen pictures of a commenter: the answers');
    bts_check_same(array_slice($answers, 10), [$refused, 'saved', $refused, 'saved'], 'Then two at once, one, one more, and a save without any');
    $owner = bts_login($site);
    bts_check_same(array_unique(array_map(static fn(int $n): string => $save($owner, 2), range(1, 12))), ['saved'], 'Twenty-four pictures of the owner: the answers');
    bts_pdo()->exec("UPDATE `{$prefix}throttle_hits` SET hit_at = hit_at - INTERVAL 1 HOUR");
    bts_check_same($save($commenter, 2), 'saved', 'An hour later: the answer to the commenter');
});

bts_finish('Image memory limit test');
