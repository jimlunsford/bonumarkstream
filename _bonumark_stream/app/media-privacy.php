<?php

/**
 * Location and camera data: cleaning it from an uploaded image, with GD or
 * Imagick, and how an item's state is shown. media.php loads this file.
 */

require_once __DIR__ . '/media.php';

function bms_media_privacy_mode(): string
{
    $mode = strtolower(trim((string)bms_setting_or_config('media_privacy_mode')));
    return in_array($mode, ['best_effort', 'strict'], true) ? $mode : 'best_effort';
}

function bms_media_privacy_status_label(string $status): string
{
    return match (strtolower(trim($status))) {
        'cleaned' => 'Metadata removed',
        'unconfirmed' => 'Metadata warning',
        'strict_rejected' => 'Rejected',
        'not_applicable' => 'Filename randomized',
        'legacy_unchecked' => 'Legacy file',
        default => 'Not checked',
    };
}

function bms_media_privacy_status_class(string $status): string
{
    return match (strtolower(trim($status))) {
        'cleaned' => 'published',
        'unconfirmed' => 'warning',
        'strict_rejected' => 'danger',
        'not_applicable' => 'draft',
        'legacy_unchecked' => 'draft',
        default => 'draft',
    };
}

function bms_media_privacy_default_note(string $status): string
{
    return match (strtolower(trim($status))) {
        'cleaned' => 'Filename randomized and image metadata removed by re-encoding on this server.',
        'unconfirmed' => 'Filename randomized, but Bonumark Stream could not confirm metadata removal on this server.',
        'not_applicable' => 'Filename randomized. Metadata stripping applies to supported image uploads.',
        'legacy_unchecked' => 'This media item was uploaded before media privacy status was tracked.',
        default => 'Filename randomized where supported. Metadata status was not confirmed.',
    };
}

function bms_media_privacy_status(array $media): array
{
    $status = trim((string)($media['privacy_status'] ?? 'legacy_unchecked'));
    if ($status === '') {
        $status = 'legacy_unchecked';
    }
    $note = trim((string)($media['privacy_note'] ?? ''));
    if ($note === '') {
        $note = bms_media_privacy_default_note($status);
    }
    return [
        'status' => $status,
        'label' => bms_media_privacy_status_label($status),
        'class' => bms_media_privacy_status_class($status),
        'note' => $note,
        'checked_at' => trim((string)($media['privacy_checked_at'] ?? '')),
    ];
}

/**
 * How Admin shows the privacy state of $media: bms_media_privacy_status(),
 * but a video or audio file says that its data stays in it, as a GIF does,
 * whenever it was uploaded. 'warning' is the notice for its own page, or ''.
 */
function bms_media_privacy_shown(array $media): array
{
    $shown = bms_media_privacy_status($media) + ['warning' => ''];
    $kind = strtolower(bms_media_kind_label($media));
    if (in_array($kind, ['video', 'audio'], true)) {
        return array_replace($shown, [
            'label' => bms_media_privacy_status_label('unconfirmed'),
            'class' => bms_media_privacy_status_class('unconfirmed'),
            'note' => 'Filename randomized, but ' . ($kind === 'video' ? 'a video' : 'an audio file') . ' keeps what was saved in it, such as the place and the camera or phone. Only images are cleaned.',
            'warning' => ($kind === 'video' ? 'This video' : 'This audio file') . ' may still say where, when and with what it was recorded, to anyone who downloads it. Only images are cleaned. To take that out, remove it with another program and upload the file again.',
        ]);
    }
    if ($shown['status'] === 'unconfirmed') {
        $shown['warning'] = 'This image may still contain camera, device, date, editing, or location metadata. The public filename was randomized.';
    }
    return $shown;
}

function bms_media_exif_orientation(string $source): int
{
    if (!function_exists('exif_read_data') || !is_file($source)) {
        return 1;
    }
    try {
        $data = @exif_read_data($source);
        $orientation = is_array($data) ? (int)($data['Orientation'] ?? 1) : 1;
        return $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
    } catch (Throwable $e) {
        return 1;
    }
}

function bms_media_apply_gd_orientation(GdImage $image, int $orientation): GdImage
{
    if (!function_exists('imagerotate')) {
        return $image;
    }

    $oriented = null;
    switch ($orientation) {
        case 2:
            if (function_exists('imageflip')) {
                imageflip($image, IMG_FLIP_HORIZONTAL);
            }
            return $image;
        case 3:
            $oriented = imagerotate($image, 180, 0);
            break;
        case 4:
            if (function_exists('imageflip')) {
                imageflip($image, IMG_FLIP_VERTICAL);
            }
            return $image;
        case 5:
            if (function_exists('imageflip')) {
                imageflip($image, IMG_FLIP_HORIZONTAL);
            }
            $oriented = imagerotate($image, 270, 0);
            break;
        case 6:
            $oriented = imagerotate($image, 270, 0);
            break;
        case 7:
            if (function_exists('imageflip')) {
                imageflip($image, IMG_FLIP_HORIZONTAL);
            }
            $oriented = imagerotate($image, 90, 0);
            break;
        case 8:
            $oriented = imagerotate($image, 90, 0);
            break;
    }

    if ($oriented instanceof GdImage) {
        unset($image);
        return $oriented;
    }

    return $image;
}

/**
 * The ICC colour profile of the JPEG at $file, or ''. It says which colours
 * the pixels' numbers mean, as the Display P3 of many phones does, and names
 * itself and who made it, but holds nothing of the photo. Only one for RGB is
 * returned: GD and Imagick write a cleaned file's pixels as RGB. So is only
 * one that fits a single segment. Those of cameras, phones and photo apps
 * take 1 to 60 KB, and every size of the picture carries it.
 */
function bms_media_jpeg_colour_profile(string $file): string
{
    $handle = @fopen($file, 'rb');
    if ($handle === false) {
        return '';
    }
    $parts = [];
    $count = 0;
    if (fread($handle, 2) === "\xFF\xD8") {
        // The segments before the picture's first scan, each a marker and a length.
        while (strlen($segment = (string)fread($handle, 4)) === 4 && $segment[0] === "\xFF" && $segment[1] !== "\xDA" && ($length = unpack('n', $segment, 2)[1] - 2) >= 0) {
            if ($segment[1] !== "\xE2" || $length < 15) {
                fseek($handle, $length, SEEK_CUR);
                continue;
            }
            // A long profile comes in numbered parts.
            $data = (string)fread($handle, $length);
            if (str_starts_with($data, "ICC_PROFILE\0") && strlen($data) === $length) {
                $count = ord($data[13]);
                $parts[ord($data[12])] = substr($data, 14);
            }
        }
    }
    fclose($handle);
    ksort($parts);
    $profile = implode('', $parts);
    if ($parts === [] || count($parts) !== $count || strlen($profile) < 128 || strlen($profile) > 65519 || substr($profile, 36, 4) !== 'acsp' || substr($profile, 16, 4) !== 'RGB ') {
        return '';
    }
    $size = unpack('N', $profile)[1];
    return $size >= 128 && $size <= strlen($profile) ? substr($profile, 0, $size) : '';
}

/**
 * Put the colour profile of the JPEG at $source, if it has one, in the JPEG
 * or WebP made of it at $destination, which GD writes without one, and
 * Imagick without anything the photo carried. Nothing else of $source goes
 * in. A file it can't be put in stays as it is.
 */
function bms_media_keep_colour_profile(string $source, string $destination): void
{
    $profile = bms_media_jpeg_colour_profile($source);
    $image = $profile !== '' ? (string)@file_get_contents($destination) : '';
    $with = '';
    if (str_starts_with($image, "\xFF\xD8")) {
        // After the JFIF header, which comes first when there is one.
        $at = substr($image, 2, 2) === "\xFF\xE0" ? 4 + unpack('n', $image, 4)[1] : 2;
        $segment = "\xFF\xE2" . pack('n', strlen($profile) + 16) . "ICC_PROFILE\0\x01\x01" . $profile;
        $with = bms_media_jpeg_colour_profile($destination) === '' ? substr($image, 0, $at) . $segment . substr($image, $at) : '';
    } elseif (str_starts_with($image, 'RIFF') && substr($image, 8, 4) === 'WEBP' && in_array($kind = substr($image, 12, 4), ['VP8 ', 'VP8X'], true)) {
        // The profile is a part of its own, which the extended form names.
        $size = @getimagesize($destination) ?: [0, 0];
        $three = static fn(int $value): string => substr(pack('V', $value), 0, 3);
        $head = $kind === 'VP8X' ? substr($image, 12, 18) : 'VP8X' . pack('V', 10) . "\0\0\0\0" . $three($size[0] - 1) . $three($size[1] - 1);
        if ($size[0] > 0 && $size[1] > 0 && (ord($head[8]) & 0x20) === 0) {
            $head[8] = chr(ord($head[8]) | 0x20);
            $body = 'WEBP' . $head . 'ICCP' . pack('V', strlen($profile)) . $profile . (strlen($profile) % 2 === 1 ? "\0" : '') . substr($image, $kind === 'VP8X' ? 30 : 12);
            $with = 'RIFF' . pack('V', strlen($body)) . $body;
        }
    }
    if ($with === '') {
        return;
    }
    $temporary = $destination . '.' . bin2hex(random_bytes(4));
    if (@file_put_contents($temporary, $with) !== strlen($with) || !@rename($temporary, $destination)) {
        @unlink($temporary);
    }
}

function bms_media_privacy_clean_with_gd(string $source, string $destination, string $mime): bool
{
    $capability = bms_media_resize_capability($mime);
    if (!$capability || !function_exists((string)$capability['save']) || !function_exists('imagecreatetruecolor')) {
        return false;
    }

    $image = bms_media_gd_image($source, (string)$capability['load']);
    if ($image === null) {
        return false;
    }

    if (in_array(strtolower($mime), ['image/jpeg', 'image/pjpeg'], true)) {
        $image = bms_media_apply_gd_orientation($image, bms_media_exif_orientation($source));
    }

    $width = imagesx($image);
    $height = imagesy($image);
    if ($width < 1 || $height < 1) {
        unset($image);
        return false;
    }

    $target = imagecreatetruecolor($width, $height);
    if (!$target) {
        unset($image);
        return false;
    }

    if (in_array(strtolower($mime), ['image/png', 'image/webp'], true)) {
        imagealphablending($target, false);
        imagesavealpha($target, true);
        $transparent = imagecolorallocatealpha($target, 0, 0, 0, 127);
        if ($transparent !== false) {
            imagefilledrectangle($target, 0, 0, $width, $height, $transparent);
        }
    }

    imagecopy($target, $image, 0, 0, 0, 0, $width, $height);
    unset($image);
    $saved = (bool)@$capability['save']($target, $destination, (int)$capability['quality']);
    if (!$saved || !is_file($destination) || filesize($destination) < 1) {
        return false;
    }
    bms_media_keep_colour_profile($source, $destination);
    // Its smaller sizes are made from what was cleaned.
    bms_media_keep_decoded($destination, $target);
    return true;
}

function bms_media_privacy_clean_with_imagick(string $source, string $destination, string $mime): bool
{
    $type = match ($mime) {
        'image/jpeg', 'image/pjpeg' => 'jpeg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        default => '',
    };
    if ($type === '') {
        return false;
    }

    try {
        $saved = bms_media_with_imagick($source, static function (Imagick $image) use ($type, $destination): bool {
            if (method_exists($image, 'autoOrient')) {
                $image->autoOrient();
            } elseif (method_exists($image, 'autoOrientImage')) {
                $image->autoOrientImage();
            }
            $image->stripImage();
            $image->setImageFormat($type);
            if ($type !== 'png') {
                $image->setImageCompressionQuality(86);
            }
            return (bool)$image->writeImage($destination);
        });
        if ($saved !== true || !is_file($destination) || filesize($destination) < 1) {
            return false;
        }
        bms_media_keep_colour_profile($source, $destination);
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function bms_media_privacy_store_upload(array $valid, string $destination): array
{
    $source = (string)$valid['tmp'];
    $mime = strtolower((string)$valid['mime']);
    $isImage = str_starts_with($mime, 'image/');
    $mode = bms_media_privacy_mode();

    if (!$isImage) {
        if (!bms_media_store_uploaded_file($source, $destination)) {
            throw new RuntimeException('Could not store the uploaded media file.');
        }
        return [
            'status' => 'not_applicable',
            'note' => bms_media_privacy_default_note('not_applicable'),
            'checked_at_sql' => 'NOW()',
        ];
    }

    $supportedMime = in_array($mime, ['image/jpeg', 'image/pjpeg', 'image/png', 'image/webp'], true);
    $cleaned = false;
    if ($supportedMime) {
        $cleaned = bms_media_privacy_clean_with_gd($source, $destination, $mime);
        if (!$cleaned) {
            @unlink($destination);
            $cleaned = bms_media_privacy_clean_with_imagick($source, $destination, $mime);
        }
    }

    if ($cleaned) {
        @chmod($destination, 0644);
        return [
            'status' => 'cleaned',
            'note' => bms_media_privacy_default_note('cleaned'),
            'checked_at_sql' => 'NOW()',
        ];
    }

    if ($mode === 'strict') {
        throw new RuntimeException('This image could not be privacy-cleaned on this server. Switch Media privacy mode to Best effort or upload a JPG, PNG, or WebP image supported by this host.');
    }

    if (!bms_media_store_uploaded_file($source, $destination)) {
        throw new RuntimeException('Could not store the uploaded media file.');
    }

    return [
        'status' => 'unconfirmed',
        'note' => $supportedMime
            ? 'Filename randomized, but image metadata removal could not be confirmed on this server.'
            : 'Filename randomized, but this image type is not supported for metadata removal on this server.',
        'checked_at_sql' => 'NOW()',
    ];
}
