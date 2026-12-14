<?php

/**
 * A cover or Profile photo as shown: its WebP and smaller sizes, their
 * srcsets, its <img> or <picture>, and the cover's preload link.
 * profiles.php loads this file.
 */

require_once __DIR__ . '/profiles.php';

function bms_profile_modern_image_quality(): int
{
    return 78;
}

function bms_profile_modern_variant_relative_path(string $relative, int $targetWidth): string
{
    $generated = bms_media_generated_relative_path($relative, $targetWidth);
    if ($generated === '') {
        return '';
    }
    return preg_replace('/\.[^.]+$/', '.webp', $generated) ?: '';
}

function bms_profile_generate_modern_variant(string $relative, int $targetWidth, array $dimensions, int $quality = 78): string
{
    $relative = trim(str_replace('\\', '/', $relative), '/');
    if ($relative === ''
        || (!str_starts_with($relative, 'media/profile-covers/') && !str_starts_with($relative, 'media/profile-photos/'))) {
        return '';
    }

    $sourceWidth = (int)($dimensions['width'] ?? 0);
    $sourceHeight = (int)($dimensions['height'] ?? 0);
    $sourceFile = (string)($dimensions['file'] ?? '');
    $mime = strtolower((string)($dimensions['mime'] ?? ''));
    if ($sourceWidth < 1 || $sourceHeight < 1 || $targetWidth < 1 || $targetWidth > $sourceWidth || !is_file($sourceFile)) {
        return '';
    }

    // A WebP source already has the desired modern encoding. Reuse the normal
    // responsive path for downscaled candidates and its cleaned copy at full
    // size, never the stored file.
    if ($mime === 'image/webp') {
        if ($targetWidth === $sourceWidth) {
            return bms_profile_image_full_copy($relative);
        }
        return bms_media_generate_responsive_variant($relative, $targetWidth, $dimensions);
    }

    // Prefer an already-generated same-width fallback derivative as the encoder
    // source. v0.5.119 creates these bounded JPEG/PNG/WebP files first, so an
    // upgraded Profile can modernize a small derivative instead of repeatedly
    // decoding a multi-megapixel phone original on the first public request.
    if ($targetWidth < $sourceWidth) {
        $boundedRelative = bms_media_generated_relative_path($relative, $targetWidth);
        $boundedFile = $boundedRelative !== '' ? bms_public_path($boundedRelative) : '';
        if ($boundedFile !== '' && is_file($boundedFile)) {
            $boundedInfo = @getimagesize($boundedFile);
            if (is_array($boundedInfo) && (int)($boundedInfo[0] ?? 0) === $targetWidth && (int)($boundedInfo[1] ?? 0) > 0) {
                $sourceWidth = (int)$boundedInfo[0];
                $sourceHeight = (int)$boundedInfo[1];
                $sourceFile = $boundedFile;
                $mime = strtolower((string)($boundedInfo['mime'] ?? $mime));
            }
        }
    }

    if (!in_array($mime, ['image/jpeg', 'image/pjpeg', 'image/png'], true)) {
        return '';
    }

    $generatedRelative = bms_profile_modern_variant_relative_path($relative, $targetWidth);
    if ($generatedRelative === '') {
        return '';
    }
    $generatedFile = bms_public_path($generatedRelative);
    if (is_file($generatedFile)) {
        return $generatedRelative;
    }

    $generatedDir = dirname($generatedFile);
    if (!is_dir($generatedDir) && !mkdir($generatedDir, 0755, true) && !is_dir($generatedDir)) {
        return '';
    }

    $targetHeight = max(1, (int)round($sourceHeight * ($targetWidth / $sourceWidth)));
    $quality = max(60, min(90, $quality));
    $saved = false;

    $capability = bms_media_resize_capability($mime);
    if ($capability
        && function_exists((string)($capability['load'] ?? ''))
        && function_exists('imagewebp')
        && function_exists('imagecreatetruecolor')
        && bms_media_can_decode($sourceFile, $sourceWidth, $sourceHeight)) {
        $load = (string)$capability['load'];
        $source = @$load($sourceFile);
        if ($source) {
            $target = imagecreatetruecolor($targetWidth, $targetHeight);
            if ($target) {
                if ($mime === 'image/png') {
                    imagealphablending($target, false);
                    imagesavealpha($target, true);
                    $transparent = imagecolorallocatealpha($target, 0, 0, 0, 127);
                    if ($transparent !== false) {
                        imagefilledrectangle($target, 0, 0, $targetWidth, $targetHeight, $transparent);
                    }
                }
                imagecopyresampled($target, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $sourceWidth, $sourceHeight);
                $saved = (bool)@imagewebp($target, $generatedFile, $quality);
                unset($target);
            }
            unset($source);
        }
    }

    if (!$saved && class_exists('Imagick') && bms_media_can_decode($sourceFile, $sourceWidth, $sourceHeight)) {
        try {
            $formats = method_exists('Imagick', 'queryFormats') ? Imagick::queryFormats('WEBP') : [];
            if ($formats) {
                $image = new Imagick($sourceFile);
                if ($image->getNumberImages() > 1) {
                    $image->setIteratorIndex(0);
                }
                $image->resizeImage($targetWidth, $targetHeight, Imagick::FILTER_LANCZOS, 1, true);
                $image->setImageFormat('webp');
                $image->setImageCompressionQuality($quality);
                if (method_exists($image, 'stripImage')) {
                    $image->stripImage();
                }
                $saved = (bool)$image->writeImage($generatedFile);
                $image->clear();
                $image->destroy();
            }
        } catch (Throwable $e) {
            $saved = false;
        }
    }

    if (!$saved) {
        @unlink($generatedFile);
        return '';
    }

    @chmod($generatedFile, 0644);
    return $generatedRelative;
}

function bms_profile_modern_variant_srcset(string $relative, array $widths, bool $ensureMissing = false): array
{
    $relative = trim(str_replace('\\', '/', $relative), '/');
    if ($relative === '' || (!str_starts_with($relative, 'media/profile-covers/') && !str_starts_with($relative, 'media/profile-photos/'))) {
        return [];
    }

    $dimensions = bms_media_image_dimensions_for_public_path($relative);
    $sourceWidth = (int)($dimensions['width'] ?? 0);
    if ($sourceWidth < 1) {
        return [];
    }

    $requested = [];
    foreach ($widths as $width) {
        $width = (int)$width;
        if ($width > 0 && $width <= $sourceWidth) {
            $requested[$width] = $width;
        }
    }

    // If the source itself is smaller than the largest normal candidate, encode
    // one full-resolution WebP so the browser never has to jump back to a heavy
    // JPEG/PNG original just because its exact width was not in the preset list.
    $largestPreset = $widths ? max(array_map('intval', $widths)) : 0;
    if ($largestPreset > 0 && $sourceWidth <= $largestPreset) {
        $requested[$sourceWidth] = $sourceWidth;
    }

    ksort($requested, SORT_NUMERIC);
    $srcset = [];
    foreach ($requested as $width) {
        $generated = bms_profile_modern_variant_relative_path($relative, $width);
        if (strtolower((string)($dimensions['mime'] ?? '')) === 'image/webp' && $width === $sourceWidth) {
            $generated = bms_profile_image_full_copy($relative, $ensureMissing);
        } elseif ($ensureMissing && ($generated === '' || !is_file(bms_public_path($generated)))) {
            $generated = bms_profile_generate_modern_variant(
                $relative,
                $width,
                $dimensions,
                bms_profile_modern_image_quality()
            );
        }

        if ($generated !== '' && is_file(bms_public_path($generated))) {
            $srcset[$width] = bms_media_srcset_entry($generated, $width);
        }
    }

    return array_values($srcset);
}

/**
 * The address an <img> falls back to: the candidate $preferredWidth wide,
 * or the cleaned copy at the image's own size when it is no wider or that
 * candidate cannot be made; never the stored file. '' when there is none.
 */
function bms_profile_bounded_fallback_url(string $relative, int $preferredWidth, bool $ensureMissing = false): string
{
    $relative = trim(str_replace('\\', '/', $relative), '/');
    $dimensions = bms_media_image_dimensions_for_public_path($relative);
    $sourceWidth = (int)($dimensions['width'] ?? 0);
    if ($relative === '' || $sourceWidth < 1) {
        return '';
    }

    if ($sourceWidth > $preferredWidth) {
        $generated = bms_media_generated_relative_path($relative, $preferredWidth);
        if ($ensureMissing && $generated !== '' && !is_file(bms_public_path($generated))) {
            $generated = bms_media_generate_responsive_variant($relative, $preferredWidth, $dimensions);
        }
        if ($generated !== '' && is_file(bms_public_path($generated))) {
            return bms_url_path($generated);
        }
    }
    $copy = bms_profile_image_full_copy($relative, $ensureMissing);
    return $copy !== '' ? bms_url_path($copy) : '';
}

function bms_profile_image_variant_srcset(string $relative, array $widths, bool $ensureMissing = false): array
{
    $relative = trim(str_replace('\\', '/', $relative), '/');
    if ($relative === '' || !str_starts_with($relative, 'media/') || str_starts_with($relative, 'media/_generated/')) {
        return [];
    }

    $dimensions = bms_media_image_dimensions_for_public_path($relative);
    $sourceWidth = (int)($dimensions['width'] ?? 0);
    if ($sourceWidth < 1) {
        return [];
    }

    $srcset = [];
    foreach ($widths as $width) {
        $width = (int)$width;
        if ($width < 1 || $width >= $sourceWidth) {
            continue;
        }

        $generated = bms_media_generated_relative_path($relative, $width);
        if ($ensureMissing && $generated !== '' && !is_file(bms_public_path($generated))) {
            $generated = bms_media_generate_responsive_variant($relative, $width, $dimensions);
        }
        if ($generated !== '' && is_file(bms_public_path($generated))) {
            $srcset[$width] = bms_media_srcset_entry($generated, $width);
        }
    }

    // At its own size, the cleaned copy stands in for the stored file.
    $copy = bms_profile_image_full_copy($relative, $ensureMissing);
    if ($copy !== '') {
        $srcset[$sourceWidth] = bms_media_srcset_entry($copy, $sourceWidth);
    }
    ksort($srcset, SORT_NUMERIC);
    return array_values(array_unique($srcset));
}

/**
 * The attributes of a cover's or photo's <img>, or '' when $path is not a
 * stored image of $kind. A missing smaller candidate is made once, for an
 * image an earlier release stored with fewer of them.
 */
function bms_profile_image_attributes(string $path, string $kind, string $alt = ''): string
{
    $relative = bms_profile_image_path($path, $kind);
    if ($relative === '' || !is_file(bms_public_path($relative))) {
        return '';
    }

    $settings = bms_profile_image_kind($kind);
    $dimensions = bms_media_image_dimensions_for_public_path($relative);
    $sourceWidth = (int)($dimensions['width'] ?? 0);
    $sourceHeight = (int)($dimensions['height'] ?? 0);
    $size = $sourceWidth > 0 && $sourceHeight > 0 ? ['width' => (string)$sourceWidth, 'height' => (string)$sourceHeight] : [];
    if ($size === [] && $settings['needs_size']) {
        return '';
    }

    // Covers and photos are not in the Media Library table, so their
    // generated files are read directly rather than through recorded variants.
    // Only those are shown: an image with none shows nothing.
    $srcset = bms_profile_image_variant_srcset($relative, $settings['widths'], true);
    $fallbackUrl = bms_profile_bounded_fallback_url($relative, $settings['fallback_width'], true);
    if ($fallbackUrl === '') {
        return '';
    }
    $attributes = [
        'src' => $fallbackUrl,
        'alt' => $alt,
    ];
    $attributes = $settings['size_first'] ? $attributes + $size + $settings['image'] : $attributes + $settings['image'] + $size;
    if ($srcset) {
        $attributes['srcset'] = implode(', ', $srcset);
        $attributes['sizes'] = $settings['sizes'];
    }

    $html = [];
    foreach ($attributes as $name => $value) {
        $html[] = $name . '="' . htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8') . '"';
    }
    return implode(' ', $html);
}

/**
 * A cover or photo as shown: a <picture> with a WebP source before its
 * <img>, or the <img> alone when the image is WebP itself or has no WebP
 * candidates; '' when $path is not a stored image of $kind.
 */
function bms_profile_image_picture_markup(string $path, string $kind, string $alt = ''): string
{
    $relative = bms_profile_image_path($path, $kind);
    $attributes = bms_profile_image_attributes($path, $kind, $alt);
    if ($relative === '' || $attributes === '') {
        return '';
    }

    $settings = bms_profile_image_kind($kind);
    $modernSrcset = bms_profile_modern_variant_srcset($relative, $settings['widths'], true);
    if (!$modernSrcset || strtolower((string)(bms_media_image_dimensions_for_public_path($relative)['mime'] ?? '')) === 'image/webp') {
        return '<img ' . $attributes . '>';
    }

    return '<picture class="' . $settings['picture_class'] . '">'
        . '<source type="image/webp" srcset="' . htmlspecialchars(implode(', ', $modernSrcset), ENT_QUOTES, 'UTF-8') . '" sizes="' . htmlspecialchars($settings['sizes'], ENT_QUOTES, 'UTF-8') . '">'
        . '<img ' . $attributes . '>'
        . '</picture>';
}

function bms_profile_cover_preload_markup(string $coverPath): string
{
    $relative = bms_profile_image_path($coverPath, 'cover');
    if ($relative === '' || !is_file(bms_public_path($relative))) {
        return '';
    }

    $settings = bms_profile_image_kind('cover');
    $sizes = $settings['sizes'];
    $modernSrcset = bms_profile_modern_variant_srcset($relative, $settings['widths'], true);
    if ($modernSrcset) {
        $last = (string)end($modernSrcset);
        $href = (string)preg_replace('/\s+\d+w$/', '', $last);
        return '<link rel="preload" as="image" type="image/webp" href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8')
            . '" imagesrcset="' . htmlspecialchars(implode(', ', $modernSrcset), ENT_QUOTES, 'UTF-8')
            . '" imagesizes="' . htmlspecialchars($sizes, ENT_QUOTES, 'UTF-8') . '" fetchpriority="high">';
    }

    $fallbackSrcset = bms_profile_image_variant_srcset($relative, $settings['widths'], true);
    $href = bms_profile_bounded_fallback_url($relative, $settings['fallback_width'], true);
    if (!$fallbackSrcset || $href === '') {
        return '';
    }
    return '<link rel="preload" as="image" href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8')
        . '" imagesrcset="' . htmlspecialchars(implode(', ', $fallbackSrcset), ENT_QUOTES, 'UTF-8')
        . '" imagesizes="' . htmlspecialchars($sizes, ENT_QUOTES, 'UTF-8') . '" fetchpriority="high">';
}
