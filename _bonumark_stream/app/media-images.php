<?php

/**
 * A library image in a page: its srcset and its attributes.
 * media.php loads this file.
 */

require_once __DIR__ . '/media.php';
// The first image of a list or post takes the priority there (bms_image_priority_take()).
require_once __DIR__ . '/markdown.php';

/**
 * One entry of srcset: the address of the image at $relativePath, then its
 * width. srcset parts an entry from its width at a space, so each space in
 * the address, as in a media library file whose name has one, is written as
 * %20, as src writes it (bms_markdown_image_html()). The other spaces HTML
 * reads there, a tab, a line feed, a form feed and a carriage return, are
 * written as their codes too.
 */
function bms_media_srcset_entry(string $relativePath, int $width): string
{
    return strtr(bms_url_path($relativePath), [' ' => '%20', "\t" => '%09', "\n" => '%0A', "\f" => '%0C', "\r" => '%0D']) . ' ' . $width . 'w';
}

function bms_media_responsive_image_data(string $url, string $alt = '', array $options = []): array
{
    $url = trim($url);
    $resolved = bms_media_resolve_existing_public_relative_from_url($url);
    if ($resolved !== '') {
        $url = bms_url_path($resolved);
    }

    $loading = (string)($options['loading'] ?? 'lazy');
    $loading = in_array($loading, ['lazy', 'eager'], true) ? $loading : 'lazy';
    $decoding = (string)($options['decoding'] ?? 'async');
    $decoding = in_array($decoding, ['async', 'sync', 'auto'], true) ? $decoding : 'async';
    $sizes = trim((string)($options['sizes'] ?? '(max-width: 720px) calc(100vw - 2rem), min(100vw - 4rem, 900px)'));

    $data = [
        'src' => $url,
        'alt' => $alt,
        'width' => 0,
        'height' => 0,
        'srcset' => '',
        'sizes' => $sizes,
        'loading' => $loading,
        'decoding' => $decoding,
        'fetchpriority' => (string)($options['fetchpriority'] ?? ''),
    ];

    $relative = bms_media_public_relative_from_url($url);
    if ($relative === '') {
        return $data;
    }

    $data['src'] = bms_url_path($relative);

    $dimensions = bms_media_image_dimensions_for_public_path($relative);
    if (!$dimensions) {
        return $data;
    }

    $sourceWidth = (int)$dimensions['width'];
    $sourceHeight = (int)$dimensions['height'];
    $data['width'] = $sourceWidth;
    $data['height'] = $sourceHeight;

    $media = bms_media_find_by_public_path($relative);
    if (!$media) {
        return $data;
    }

    $recorded = bms_media_decode_image_variants($media);
    if (!$recorded) {
        return $data;
    }

    $candidates = [];
    foreach ($recorded as $variant) {
        if (!is_array($variant)) {
            continue;
        }
        $path = trim(str_replace('\\', '/', (string)($variant['path'] ?? '')), '/');
        $width = (int)($variant['width'] ?? 0);
        if ($path === '' || $width < 120 || !str_starts_with($path, 'media/_generated/')) {
            continue;
        }
        if (preg_match('#(^|/)\.\.(/|$)#', $path) === 1 || preg_match('/[\r\n]/', $path) === 1) {
            continue;
        }
        if ($sourceWidth > 0 && $width >= $sourceWidth) {
            continue;
        }
        if (!bms_media_file_exists($path)) {
            continue;
        }
        $variantDimensions = bms_media_image_dimensions_for_public_path($path);
        if (!$variantDimensions || (int)$variantDimensions['width'] !== $width) {
            continue;
        }
        $candidates[$width] = bms_media_srcset_entry($path, $width);
    }

    if (!$candidates) {
        return $data;
    }

    ksort($candidates, SORT_NUMERIC);
    if ($sourceWidth > 0) {
        $candidates[$sourceWidth] = bms_media_srcset_entry($relative, $sourceWidth);
    }

    $data['srcset'] = implode(', ', array_values(array_unique($candidates)));
    return $data;
}

function bms_media_image_attributes(string $url, string $alt = '', array $options = []): string
{
    // Display-first rendering: the original image remains the fallback src.
    // Responsive output is added only when Bonumark has recorded derivative
    // metadata and the derivative files still exist on disk. No derivative URL is
    // guessed or generated during public rendering. Width and height are only
    // output when Bonumark can verify them or when a caller supplies fixed display
    // dimensions, such as avatars.
    $rawUrl = html_entity_decode(trim($url), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $src = '';
    $resolvedRelative = '';
    // The first image of a list of Stream cards, or of a single post, loads
    // at once, with high priority (bms_with_first_image_priority()).
    if (bms_image_priority_take()) {
        $options = array_replace($options, ['loading' => 'eager', 'fetchpriority' => 'high', 'decoding' => 'async']);
    }

    $resolved = bms_media_resolve_existing_public_relative_from_url($rawUrl);
    if ($resolved !== '') {
        $resolvedRelative = $resolved;
        $src = bms_url_path($resolved);
    }

    if ($src === '') {
        $relative = bms_media_public_relative_from_url($rawUrl);
        if ($relative !== '') {
            $resolvedRelative = $relative;
            $src = bms_url_path($relative);
        }
    }

    if ($src === '') {
        $clean = function_exists('bms_clean_url') ? bms_clean_url($rawUrl) : $rawUrl;
        $src = $clean !== '#' ? $clean : '';
    }

    if ($src === '') {
        $src = $rawUrl;
    }

    $loading = (string)($options['loading'] ?? 'lazy');
    $loading = in_array($loading, ['lazy', 'eager'], true) ? $loading : 'lazy';
    $decoding = (string)($options['decoding'] ?? 'async');
    $decoding = in_array($decoding, ['async', 'sync', 'auto'], true) ? $decoding : 'async';

    $attributes = [
        'src' => $src,
        'alt' => $alt,
        'loading' => $loading,
        'decoding' => $decoding,
    ];

    $explicitWidth = (int)($options['width'] ?? 0);
    $explicitHeight = (int)($options['height'] ?? 0);
    if ($explicitWidth > 0 && $explicitHeight > 0) {
        $attributes['width'] = (string)$explicitWidth;
        $attributes['height'] = (string)$explicitHeight;
    } elseif ($resolvedRelative !== '') {
        $dimensions = bms_media_image_dimensions_for_public_path($resolvedRelative);
        if (!empty($dimensions['width']) && !empty($dimensions['height'])) {
            $attributes['width'] = (string)(int)$dimensions['width'];
            $attributes['height'] = (string)(int)$dimensions['height'];
        }
    }

    $sizes = trim((string)($options['sizes'] ?? ''));
    $responsiveAllowed = (($options['responsive'] ?? true) !== false)
        && $sizes !== ''
        && $explicitWidth <= 0
        && $explicitHeight <= 0
        && $resolvedRelative !== ''
        && !str_starts_with($resolvedRelative, 'media/_generated/');
    if ($responsiveAllowed) {
        $responsive = bms_media_responsive_image_data($src, $alt, $options);
        $srcset = trim((string)($responsive['srcset'] ?? ''));
        if ($srcset !== '') {
            $attributes['srcset'] = $srcset;
            $attributes['sizes'] = trim((string)($responsive['sizes'] ?? $sizes));
        }
    }

    $fetchPriority = trim((string)($options['fetchpriority'] ?? ''));
    if (in_array($fetchPriority, ['high', 'low', 'auto'], true)) {
        $attributes['fetchpriority'] = $fetchPriority;
    }

    $class = trim((string)($options['class'] ?? ''));
    if ($class !== '') {
        $attributes['class'] = $class;
    }

    $html = [];
    foreach ($attributes as $name => $value) {
        $html[] = $name . '="' . htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8') . '"';
    }
    return implode(' ', $html);
}
