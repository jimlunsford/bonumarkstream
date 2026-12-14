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

/**
 * The memory PHP has left for this request, in bytes: memory_limit less
 * what the request already holds. Null when PHP sets no limit.
 */
function bms_media_memory_left(): ?int
{
    $limit = bms_php_ini_bytes((string)ini_get('memory_limit'));
    if ($limit === null || $limit <= 0) {
        return null;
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
    $left = bms_media_memory_left();
    return $left === null || bms_media_image_decode_bytes($width, $height) <= (float)$left;
}

/**
 * Whether the image at $file may be decoded, by GD or by Imagick: whether
 * its size, read by getimagesize() unless given, fits the memory PHP has
 * left. An image whose size cannot be read is left to the decoder.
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
    return bms_media_image_fits_memory($width, $height);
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
 * post_max_size=0 is treated as unlimited per PHP behavior.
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
