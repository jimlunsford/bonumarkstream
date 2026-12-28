<?php

/**
 * What the server allows: automatic upgrades, its web server's rules, the
 * size of an upload, the images its memory can process, and theme ZIP
 * installs, with the byte sizes they are given in. functions.php loads
 * this file.
 */

require_once __DIR__ . '/functions.php';

/**
 * Report whether the PHP process can safely perform automatic software replacement.
 *
 * Automatic upgrades need more than writable runtime storage: existing managed
 * files must be writable and their containing directories must allow replacement,
 * cleanup, and rollback. Locked-down software trees are valid installations; they
 * simply require an owner-run or hosting-layer deployment workflow.
 *
 * @param list<string>|null $relativePaths Candidate current/target package paths.
 * @return array{status:string,available:bool,checked:int,blocked:list<array{relative_path:string,reason:string}>}
 */
function bms_automatic_upgrade_capability(?array $relativePaths = null): array
{
    $relativePaths = $relativePaths ?? bms_installed_release_manifest_paths();
    if ($relativePaths === []) {
        return [
            'status' => 'unknown',
            'available' => false,
            'checked' => 0,
            'blocked' => [],
        ];
    }

    $paths = [];
    foreach ($relativePaths as $relative) {
        $relative = str_replace('\\', '/', ltrim(trim((string)$relative), '/'));
        // The upgrade's file copy never writes inside media/. The post-upgrade
        // step installs media/.htaccess, or reports a media folder it cannot
        // write, so that folder never makes software upgrades unavailable.
        if ($relative !== '' && $relative !== 'media/.htaccess' && bms_package_managed_software_path($relative)) {
            $paths[$relative] = true;
        }
    }
    $paths = array_keys($paths);
    sort($paths);

    $blocked = [];
    $blockedIndex = [];
    $addBlocked = static function (string $relative, string $reason) use (&$blocked, &$blockedIndex): void {
        if (isset($blockedIndex[$relative])) {
            $index = $blockedIndex[$relative];
            if (!str_contains((string)$blocked[$index]['reason'], $reason)) {
                $blocked[$index]['reason'] .= ' ' . $reason;
            }
            return;
        }
        $blockedIndex[$relative] = count($blocked);
        $blocked[] = ['relative_path' => $relative, 'reason' => $reason];
    };

    $publicRoot = rtrim(bms_public_path(), '/\\');
    foreach ($paths as $relative) {
        $destination = $publicRoot . '/' . $relative;
        $parent = dirname($destination);

        clearstatcache(true, $destination);
        clearstatcache(true, $parent);

        if (is_link($destination)) {
            $addBlocked($relative, 'Package-managed software path is a symbolic link.');
            continue;
        }

        if (file_exists($destination)) {
            if (!is_file($destination)) {
                $addBlocked($relative, 'Package-managed file path is not a regular file.');
                continue;
            }
            if (!is_writable($destination)) {
                $addBlocked($relative, 'Existing package-managed file is not writable by PHP.');
            }
            if (!is_dir($parent) || !is_writable($parent)) {
                $addBlocked($relative, 'Containing directory is not writable for software replacement, cleanup, and rollback.');
            }
            continue;
        }

        $existingParent = bms_nearest_existing_parent_directory($destination);
        if ($existingParent === '' || !is_writable($existingParent)) {
            $addBlocked($relative, 'Nearest existing parent directory is not writable for a new package-managed file.');
        }
    }

    return [
        'status' => $blocked === [] ? 'available' : 'unavailable',
        'available' => $blocked === [],
        'checked' => count($paths),
        'blocked' => $blocked,
    ];
}

/**
 * Identify the web server family exposed to PHP.
 *
 * @return array{family:string,label:string,software:string,status:string,message:string}
 */
function bms_web_server_capability(): array
{
    $software = trim((string)($_SERVER['SERVER_SOFTWARE'] ?? ''));
    $lower = strtolower($software);

    if ($software === '') {
        return [
            'family' => 'unknown',
            'label' => 'Unknown',
            'software' => '',
            'status' => 'warning',
            'message' => 'Web server software could not be detected. Confirm that Bonumark routing and private-path protections are configured for this host.',
        ];
    }

    if (str_contains($lower, 'litespeed')) {
        return [
            'family' => 'litespeed',
            'label' => 'LiteSpeed',
            'software' => $software,
            'status' => 'pass',
            'message' => 'LiteSpeed detected. Bonumark ships Apache-compatible .htaccess routing and private-path protections.',
        ];
    }

    if (str_contains($lower, 'apache')) {
        return [
            'family' => 'apache',
            'label' => 'Apache',
            'software' => $software,
            'status' => 'pass',
            'message' => 'Apache detected. Bonumark ships .htaccess routing and private-path protections.',
        ];
    }

    if (str_contains($lower, 'nginx')) {
        return [
            'family' => 'nginx',
            'label' => 'Nginx',
            'software' => $software,
            'status' => 'pass',
            'message' => 'Nginx detected. Bonumark includes a tested configuration example under docs/server/. Verify the separate Public URL mode and Private folder exposure checks on this installation.',
        ];
    }

    return [
        'family' => 'other',
        'label' => $software,
        'software' => $software,
        'status' => 'warning',
        'message' => 'Web server detected as ' . $software . '. Configure routing and private-path protections equivalent to the shipped Apache/LiteSpeed and Nginx examples.',
    ];
}

/**
 * Parse a PHP shorthand byte value such as 2M, 128M, or 1G.
 * Returns null when the value cannot be interpreted.
 */
function bms_php_ini_bytes(string $value): ?int
{
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    if (!preg_match('/^(-?\d+(?:\.\d+)?)\s*([kmgtpe]?)(?:b)?$/i', $value, $matches)) {
        return null;
    }

    $number = (float)$matches[1];
    $unit = strtolower((string)($matches[2] ?? ''));
    $powers = ['' => 0, 'k' => 1, 'm' => 2, 'g' => 3, 't' => 4, 'p' => 5, 'e' => 6];
    if (!array_key_exists($unit, $powers)) {
        return null;
    }

    $bytes = $number * (1024 ** $powers[$unit]);
    if (!is_finite($bytes) || $bytes > PHP_INT_MAX || $bytes < PHP_INT_MIN) {
        return null;
    }
    return (int)floor($bytes);
}

/** The memory a request can use for images where PHP sets no limit: 512 MB. */
const BMS_MEDIA_MEMORY_WITHOUT_LIMIT = 512 * 1024 * 1024;

/**
 * The memory this request has left for images, in bytes: PHP's
 * memory_limit, or the site's own where PHP has none, less what the request
 * already holds.
 */
function bms_media_memory_left(): int
{
    $limit = bms_php_ini_bytes((string)ini_get('memory_limit'));
    if ($limit === null || $limit <= 0) {
        $limit = BMS_MEDIA_MEMORY_WITHOUT_LIMIT;
    }
    return max(0, $limit - memory_get_usage(true));
}

/**
 * The memory an image $width × $height takes to process: GD holds 4 bytes
 * for each pixel it decodes, and cleaning or resizing an image holds the
 * decoded image and the copy it makes at once, so 8 bytes a pixel.
 */
function bms_media_image_decode_bytes(int $width, int $height): float
{
    return (float)max(0, $width) * (float)max(0, $height) * 8.0;
}

/** Whether an image $width × $height fits the memory PHP has left (bms_media_image_decode_bytes()). */
function bms_media_image_fits_memory(int $width, int $height): bool
{
    return bms_media_image_decode_bytes($width, $height) <= (float)bms_media_memory_left();
}

/**
 * The most scans a JPEG has here. Each is a pass over the whole picture: a
 * progressive photo has about ten, and a small file with hundreds takes
 * seconds to read.
 */
const BMS_MEDIA_JPEG_SCANS = 64;

/** The most pixels, in all its frames together, a moving WebP has for Imagick, which reads every frame also for the first. */
const BMS_MEDIA_FRAME_PIXELS = 16000000;

/**
 * How many scans the JPEG at $file has, or 0 when it is none. Counting stops
 * once there are more than BMS_MEDIA_JPEG_SCANS. What counts is each header
 * a scan can begin with, wherever in the file it is: its marker, its length
 * and its number of colours, which have to agree. So no scan is missed for
 * what stands before it, and in a photo no other bytes look like that.
 */
function bms_media_jpeg_scans(string $file): int
{
    $handle = @fopen($file, 'rb');
    $scans = 0;
    if ($handle !== false && fread($handle, 2) === "\xFF\xD8") {
        $data = '';
        while ($scans <= BMS_MEDIA_JPEG_SCANS && ($more = (string)fread($handle, 262144)) !== '') {
            // With the last bytes of what came before, where a header can begin.
            $data = substr($data, -4) . $more;
            $scans += (int)preg_match_all('/\xFF\xDA\x00(?:\x06\x00|\x08\x01|\x0A\x02|\x0C\x03|\x0E\x04)/', $data);
        }
    }
    if ($handle !== false) {
        fclose($handle);
    }
    return $scans;
}

/**
 * The frames of the GIF or WebP at $file: how many it has, and the pixels
 * that are decoded for the first of them ('pixels'): of a GIF that frame's,
 * which can be larger than the picture says it is, and of a WebP every
 * frame's, as Imagick reads them all. Counting stops at 20,000. An image of
 * another kind, or one that can't be read, has one frame of no pixels.
 *
 * @return array{count:int,pixels:float}
 */
function bms_media_image_frames(string $file): array
{
    $frames = ['count' => 0, 'pixels' => 0.0];
    $handle = @fopen($file, 'rb');
    $head = $handle !== false ? (string)fread($handle, 13) : '';
    if (str_starts_with($head, 'GIF8') && strlen($head) === 13) {
        // As much as a Profile picture has, and some more.
        $data = (string)fread($handle, 8388608);
        $end = strlen($data);
        $at = (ord($head[10]) & 0x80) !== 0 ? 3 << ((ord($head[10]) & 7) + 1) : 0;
        while ($at < $end && $data[$at] !== ';' && $frames['count'] < 20000) {
            if ($data[$at] === ',') {
                if ($at + 10 > $end) {
                    break;
                }
                $size = unpack('v2', $data, $at + 5);
                if ($frames['count']++ === 0) {
                    $frames['pixels'] = (float)$size[1] * (float)$size[2];
                }
                $flags = ord($data[$at + 9]);
                $at += 10 + (($flags & 0x80) !== 0 ? 3 << (($flags & 7) + 1) : 0) + 1;
            } else {
                $at += 2;
            }
            // Its parts, each after a byte that says its length.
            while ($at < $end && $data[$at] !== "\0") {
                $at += 1 + ord($data[$at]);
            }
            $at++;
        }
    } elseif (str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP') {
        fseek($handle, 12);
        for ($chunks = 0; strlen($chunk = (string)fread($handle, 8)) === 8; $chunks++) {
            if ($chunks >= 20000) {
                $frames['pixels'] = INF;
                break;
            }
            $length = unpack('V', $chunk, 4)[1];
            $next = ftell($handle) + $length + ($length & 1);
            if (str_starts_with($chunk, 'ANMF') && strlen($frame = (string)fread($handle, 12)) === 12) {
                // Its place, then its width and height less one, each in three bytes.
                $size = static fn(int $at): float => (float)unpack('V', substr($frame, $at, 3) . "\0")[1] + 1.0;
                $frames['count']++;
                $frames['pixels'] += $size(6) * $size(9);
            }
            if (fseek($handle, $next) !== 0) {
                break;
            }
        }
    }
    if ($handle !== false) {
        fclose($handle);
    }
    return $frames['count'] > 0 ? $frames : ['count' => 1, 'pixels' => 0.0];
}

/**
 * Why the uploaded image at $file, $width × $height, isn't processed here,
 * in words for whoever uploads it, or '' when it is: it needs more memory
 * than PHP has left, or it is a JPEG in more scans than
 * BMS_MEDIA_JPEG_SCANS. The Media Library and Profiles both ask this before
 * anything decodes the image.
 */
function bms_media_image_problem(string $file, int $width, int $height): string
{
    if (!bms_media_image_fits_memory($width, $height)) {
        return bms_media_image_too_large_message($width, $height);
    }
    if (bms_media_jpeg_scans($file) > BMS_MEDIA_JPEG_SCANS) {
        return 'This photo is saved in more than ' . BMS_MEDIA_JPEG_SCANS . ' passes, which take a server too long to read. Open it in a photo app, save it again as a normal JPEG, and upload that.';
    }
    return '';
}

/**
 * What $work returns for the image at $file, opened by Imagick, or null when
 * this server has no Imagick or the image takes too much. Imagick reads the
 * first frame alone, and, as it holds images outside PHP's memory_limit, it
 * gets a limit of its own: room for the picture three times over, at the 16
 * bytes a pixel its largest builds take. It may use as much in files, where
 * Imagick goes on when the server gives it little memory, or has it keep all
 * but small pictures there. A WebP that moves is read whole for its first
 * frame, so one with more than BMS_MEDIA_FRAME_PIXELS isn't opened. What the
 * limits were is put back, also when PHP ends the request meanwhile, as for
 * its time or its memory: they are the PHP process's, which may serve another
 * site too.
 *
 * It gets no time limit. ImageMagick counts that from the first picture its
 * process ever read, not from this one, so a PHP worker past it would leave
 * a photo that has to be turned uncleaned. What bounds the time is the
 * picture's size, its frames and its scans.
 */
function bms_media_with_imagick(string $file, callable $work): mixed
{
    if (!class_exists('Imagick') || !bms_media_can_decode($file)) {
        return null;
    }
    $size = @getimagesize($file) ?: [0, 0];
    $frames = bms_media_image_frames($file);
    $moving = $frames['count'] > 1 && ($size['mime'] ?? '') === 'image/webp';
    if ($moving && $frames['pixels'] > BMS_MEDIA_FRAME_PIXELS) {
        return null;
    }
    $room = 67108864 + 48 * max((float)$size[0] * (float)$size[1], $moving ? $frames['pixels'] : 0.0);
    $limits = [];
    $restore = static function () use (&$limits): void {
        foreach ($limits as $type => $bytes) {
            // No limit is a number that, read as a float, is past the largest integer.
            Imagick::setResourceLimit($type, $bytes < PHP_INT_MAX ? (int)$bytes : PHP_INT_MAX);
        }
        $limits = [];
    };
    register_shutdown_function($restore);
    foreach ([Imagick::RESOURCETYPE_MEMORY, Imagick::RESOURCETYPE_MAP, Imagick::RESOURCETYPE_DISK] as $type) {
        $limits[$type] = Imagick::getResourceLimit($type);
        Imagick::setResourceLimit($type, (int)min($room, $limits[$type]));
    }
    $image = null;
    try {
        $image = new Imagick($file . '[0]');
        return $work($image);
    } finally {
        $image?->clear();
        $restore();
    }
}

/**
 * What $work returns, while the image at $file, once GD has decoded it, is
 * kept for the next one that needs it (bms_media_gd_image()): an upload is
 * cleaned and gets each of its sizes from one decode.
 */
function bms_media_decoding_once(string $file, callable $work): mixed
{
    if (isset($GLOBALS['bms_media_decoded'])) {
        return $work();
    }
    $GLOBALS['bms_media_decoded'] = ['file' => $file, 'image' => null];
    try {
        return $work();
    } finally {
        unset($GLOBALS['bms_media_decoded']);
    }
}

/** Keep $image as the image at $file, when bms_media_decoding_once() is for that file. */
function bms_media_keep_decoded(string $file, GdImage $image): void
{
    if (($GLOBALS['bms_media_decoded']['file'] ?? null) === $file) {
        $GLOBALS['bms_media_decoded']['image'] = $image;
    }
}

/**
 * The image at $file, $width × $height, as GD decodes it with $load, such as
 * imagecreatefromjpeg, or as it was kept (bms_media_decoding_once()). Null
 * when it doesn't fit the memory PHP has left (bms_media_can_decode()), or
 * GD can't read it.
 */
function bms_media_gd_image(string $file, string $load, int $width = 0, int $height = 0): ?GdImage
{
    if (($GLOBALS['bms_media_decoded']['file'] ?? null) === $file && $GLOBALS['bms_media_decoded']['image'] instanceof GdImage) {
        return $GLOBALS['bms_media_decoded']['image'];
    }
    $image = function_exists($load) && bms_media_can_decode($file, $width, $height) ? @$load($file) : null;
    if (!$image instanceof GdImage) {
        return null;
    }
    bms_media_keep_decoded($file, $image);
    return $image;
}

/**
 * Whether the image at $file may be decoded, by GD or by Imagick: whether
 * its size, read by getimagesize() unless given, fits the memory PHP has
 * left, and, for a JPEG, whether it has no more than BMS_MEDIA_JPEG_SCANS.
 * An image whose size cannot be read is left to the decoder.
 */
function bms_media_can_decode(string $file, int $width = 0, int $height = 0): bool
{
    if ($width < 1 || $height < 1) {
        $info = is_file($file) ? @getimagesize($file) : false;
        if (!is_array($info)) {
            return true;
        }
        $width = (int)($info[0] ?? 0);
        $height = (int)($info[1] ?? 0);
    }
    return bms_media_image_fits_memory($width, $height) && bms_media_jpeg_scans($file) <= BMS_MEDIA_JPEG_SCANS;
}

/** Why an image $width × $height is refused when it does not fit the memory PHP has left, with the size to resize it to. */
function bms_media_image_too_large_message(int $width, int $height): string
{
    $megapixels = max(0.1, floor((int)bms_media_memory_left() / 8 / 100000) / 10);
    return 'This image is ' . $width . ' × ' . $height . ' pixels, more than this server has the memory to process. Resize it to at most ' . number_format($megapixels, 1) . ' megapixels and upload it again.';
}

/**
 * $bytes as a size people read. 'compact' counts up to PB and drops the
 * tenths from 10 up: 950 B, 1.5 KB, 12 MB, 1.5 GB. 'tenths' counts up to MB
 * and keeps the tenths: 1.5 KB, 12.3 MB, 1536 MB. 'megabytes' counts in MB
 * with one decimal and a thousands comma: 0.8 MB, 1,536.0 MB.
 */
function bms_format_bytes(int $bytes, string $style = 'compact'): string
{
    if ($style === 'megabytes') {
        return number_format($bytes / 1048576, 1) . ' MB';
    }
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    $units = $style === 'tenths' ? ['KB', 'MB'] : ['KB', 'MB', 'GB', 'TB', 'PB'];
    $value = (float)$bytes;
    foreach ($units as $unit) {
        $value /= 1024;
        if ($value < 1024 || $unit === end($units)) {
            break;
        }
    }
    $rounded = $style !== 'tenths' && $value >= 10 ? round($value, 0) : round($value, 1);
    return rtrim(rtrim(number_format($rounded, 1, '.', ''), '0'), '.') . ' ' . $unit;
}

/**
 * Report the effective media upload ceiling imposed by Bonumark and PHP.
 * post_max_size=0 is treated as unlimited per PHP behavior. Where PHP's
 * file_uploads is off, there is no size to raise, and the message says that.
 *
 * @return array{status:string,effective_bytes:int,bonumark_bytes:int,upload_max_bytes:?int,post_max_bytes:?int,message:string}
 */
function bms_upload_limit_capability(): array
{
    $bonumarkMb = max(1, min(128, (int)bms_setting_or_config('media_upload_limit_mb')));
    $bonumarkBytes = $bonumarkMb * 1024 * 1024;

    $uploadRaw = (string)ini_get('upload_max_filesize');
    $postRaw = (string)ini_get('post_max_size');
    $uploadBytes = bms_php_ini_bytes($uploadRaw);
    $postBytesParsed = bms_php_ini_bytes($postRaw);
    $postBytes = $postBytesParsed === 0 ? null : $postBytesParsed;

    $limits = [$bonumarkBytes];
    if ($uploadBytes !== null && $uploadBytes >= 0) {
        $limits[] = $uploadBytes;
    }
    if ($postBytes !== null && $postBytes >= 0) {
        $limits[] = $postBytes;
    }
    $effective = min($limits);

    $status = $effective >= $bonumarkBytes ? 'pass' : 'warning';
    $parts = [
        'Bonumark limit ' . $bonumarkMb . ' MB',
        'PHP upload_max_filesize ' . ($uploadRaw !== '' ? $uploadRaw : 'unknown'),
        'PHP post_max_size ' . ($postRaw !== '' ? $postRaw : 'unknown'),
    ];
    $message = implode('; ', $parts) . '. Effective PHP/Bonumark file ceiling is no higher than ' . bms_format_bytes($effective) . '. A web server or reverse proxy can impose a lower request limit.';
    if ($status !== 'pass') {
        $message .= ' The hosting PHP limits are lower than the configured Bonumark media limit.';
    }
    if (!filter_var(ini_get('file_uploads'), FILTER_VALIDATE_BOOLEAN)) {
        $status = 'warning';
        $effective = 0;
        $message = 'PHP takes no uploads here, so none in Media, the editor or the composer either, because its setting file_uploads is off. Ask your host to turn file_uploads on.';
    }

    return [
        'status' => $status,
        'effective_bytes' => $effective,
        'bonumark_bytes' => $bonumarkBytes,
        'upload_max_bytes' => $uploadBytes,
        'post_max_bytes' => $postBytes,
        'message' => $message,
    ];
}

/**
 * Report whether Admin can install/update theme ZIPs directly.
 * Core theme use does not require these directories to be writable.
 *
 * @return array{status:string,available:bool,blocked:list<string>,message:string}
 */
function bms_theme_zip_install_capability(): array
{
    $blocked = [];
    if (!class_exists('ZipArchive')) {
        $blocked[] = 'ZipArchive is unavailable.';
    }

    $targets = [
        '_bonumark_stream/tmp' => bms_root_path('tmp'),
        '_bonumark_stream/themes' => bms_root_path('themes'),
        'assets/themes' => bms_public_path('assets/themes'),
    ];
    foreach ($targets as $relative => $path) {
        $candidate = is_dir($path) ? $path : bms_nearest_existing_parent_directory($path);
        if ($candidate === '' || !is_writable($candidate)) {
            $blocked[] = $relative . ' is not writable by PHP.';
        }
    }

    $available = $blocked === [];
    return [
        'status' => $available ? 'available' : 'unavailable',
        'available' => $available,
        'blocked' => $blocked,
        'message' => $available
            ? 'Admin theme ZIP installation is available.'
            : 'Core theme operation is supported, but Admin theme ZIP installation is unavailable. ' . implode(' ', $blocked) . ' Install or update optional themes through an external/manual deployment workflow.',
    ];
}
