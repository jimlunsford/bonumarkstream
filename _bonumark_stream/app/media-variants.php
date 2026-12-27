<?php

/**
 * Image sizes: making them for an upload, checking them, regenerating them
 * in batches, and deleting them. media.php loads this file.
 */

require_once __DIR__ . '/media.php';

function bms_media_image_dimensions_for_public_path(string $relativePath): array
{
    $relativePath = trim(str_replace('\\', '/', $relativePath), '/');
    if ($relativePath === '' || !str_starts_with($relativePath, 'media/')) {
        return [];
    }

    $file = bms_media_current_file($relativePath);
    if (!is_file($file)) {
        return [];
    }

    $info = @getimagesize($file);
    if (!is_array($info) || empty($info[0]) || empty($info[1])) {
        return [];
    }

    return [
        'width' => (int)$info[0],
        'height' => (int)$info[1],
        'mime' => strtolower((string)($info['mime'] ?? '')),
        'file' => $file,
    ];
}

function bms_media_resize_capability(string $mime): array
{
    return match (strtolower($mime)) {
        'image/jpeg', 'image/pjpeg' => ['load' => 'imagecreatefromjpeg', 'save' => 'imagejpeg', 'quality' => 82],
        'image/png' => ['load' => 'imagecreatefrompng', 'save' => 'imagepng', 'quality' => 7],
        'image/webp' => ['load' => 'imagecreatefromwebp', 'save' => 'imagewebp', 'quality' => 82],
        default => [],
    };
}

function bms_media_generated_relative_path(string $relativePath, int $targetWidth): string
{
    $relativePath = trim(str_replace('\\', '/', $relativePath), '/');
    if (str_starts_with($relativePath, 'media/')) {
        $relativePath = substr($relativePath, 6);
    }

    $directory = trim((string)pathinfo($relativePath, PATHINFO_DIRNAME), '.');
    $filename = (string)pathinfo($relativePath, PATHINFO_FILENAME);
    $extension = strtolower((string)pathinfo($relativePath, PATHINFO_EXTENSION));
    $filename = preg_replace('/[^a-zA-Z0-9._-]+/', '-', $filename) ?: 'image';
    $directory = $directory !== '' ? trim($directory, '/') . '/' : '';

    return 'media/_generated/' . $directory . $filename . '-' . $targetWidth . 'w.' . $extension;
}

function bms_media_generate_responsive_variant(string $relativePath, int $targetWidth, array $dimensions): string
{
    $sourceWidth = (int)($dimensions['width'] ?? 0);
    $sourceHeight = (int)($dimensions['height'] ?? 0);
    $sourceFile = (string)($dimensions['file'] ?? '');
    $mime = (string)($dimensions['mime'] ?? '');

    if ($sourceWidth < 1 || $sourceHeight < 1 || $targetWidth < 1 || $targetWidth >= $sourceWidth || !is_file($sourceFile)) {
        return '';
    }

    $generatedRelative = bms_media_generated_relative_path($relativePath, $targetWidth);
    $generatedFile = bms_media_write_target($generatedRelative);
    if (is_file($generatedFile)) {
        return $generatedRelative;
    }

    $generatedDir = dirname($generatedFile);
    if (!is_dir($generatedDir) && !mkdir($generatedDir, 0755, true)) {
        return '';
    }

    $targetHeight = max(1, (int)round($sourceHeight * ($targetWidth / $sourceWidth)));
    $saved = false;

    $capability = bms_media_resize_capability($mime);
    if ($capability && function_exists($capability['save']) && function_exists('imagecreatetruecolor')) {
        $source = bms_media_gd_image($sourceFile, $capability['load'], $sourceWidth, $sourceHeight);
        if ($source !== null) {
            $target = imagecreatetruecolor($targetWidth, $targetHeight);
            if ($target) {
                if (in_array($mime, ['image/png', 'image/webp'], true)) {
                    imagealphablending($target, false);
                    imagesavealpha($target, true);
                    $transparent = imagecolorallocatealpha($target, 0, 0, 0, 127);
                    if ($transparent !== false) {
                        imagefilledrectangle($target, 0, 0, $targetWidth, $targetHeight, $transparent);
                    }
                }
                imagecopyresampled($target, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $sourceWidth, $sourceHeight);
                $saved = (bool)@$capability['save']($target, $generatedFile, (int)$capability['quality']);
                unset($target);
            }
            unset($source);
        }
    }

    if (!$saved) {
        try {
            $saved = bms_media_with_imagick($sourceFile, static function (Imagick $image) use ($mime, $targetWidth, $targetHeight, $generatedFile): bool {
                $image->resizeImage($targetWidth, $targetHeight, Imagick::FILTER_LANCZOS, 1, true);
                if ($mime === 'image/jpeg' || $mime === 'image/pjpeg') {
                    $image->setImageCompressionQuality(82);
                    $image->setImageFormat('jpeg');
                } elseif ($mime === 'image/webp') {
                    $image->setImageCompressionQuality(82);
                    $image->setImageFormat('webp');
                } elseif ($mime === 'image/png') {
                    $image->setImageFormat('png');
                }
                // A smaller size carries no location or camera data, as one GD
                // makes does not.
                if (method_exists($image, 'stripImage')) {
                    $image->stripImage();
                }
                return (bool)$image->writeImage($generatedFile);
            }) === true;
        } catch (Throwable $e) {
            $saved = false;
        }
    }

    if (!$saved) {
        @unlink($generatedFile);
        return '';
    }
    bms_media_keep_colour_profile($sourceFile, $generatedFile);

    @chmod($generatedFile, 0644);
    return $generatedRelative;
}

function bms_media_upload_derivative_widths(): array
{
    return [
        'small' => 480,
        'medium' => 800,
        'large' => 1200,
    ];
}

function bms_media_variant_metadata(string $relativePath): array
{
    $relativePath = trim(str_replace('\\', '/', $relativePath), '/');
    if ($relativePath === '' || !str_starts_with($relativePath, 'media/')) {
        return [];
    }

    $file = bms_media_current_file($relativePath);
    if (!is_file($file)) {
        return [];
    }

    $dimensions = bms_media_image_dimensions_for_public_path($relativePath);
    if (!$dimensions) {
        return [];
    }

    return [
        'path' => $relativePath,
        'url' => bms_url_path($relativePath),
        'width' => (int)$dimensions['width'],
        'height' => (int)$dimensions['height'],
        'mime' => (string)($dimensions['mime'] ?? ''),
        'file_size' => (int)filesize($file),
    ];
}

function bms_media_generate_upload_derivatives(string $publicPath): array
{
    $relative = bms_media_public_relative_from_url($publicPath);
    if ($relative === '' || str_starts_with($relative, 'media/_generated/')) {
        return [];
    }

    $dimensions = bms_media_image_dimensions_for_public_path($relative);
    if (!$dimensions) {
        return [];
    }

    $mime = strtolower((string)($dimensions['mime'] ?? ''));
    if (!bms_media_resize_capability($mime)) {
        return [];
    }

    $sourceWidth = (int)($dimensions['width'] ?? 0);
    if ($sourceWidth < 1) {
        return [];
    }

    return bms_media_decoding_once((string)$dimensions['file'], static function () use ($relative, $dimensions, $sourceWidth): array {
        $variants = [];
        foreach (bms_media_upload_derivative_widths() as $label => $targetWidth) {
            $targetWidth = (int)$targetWidth;
            if ($targetWidth < 1 || $targetWidth >= $sourceWidth) {
                continue;
            }
            $generated = bms_media_generate_responsive_variant($relative, $targetWidth, $dimensions);
            if ($generated === '') {
                continue;
            }
            $metadata = bms_media_variant_metadata($generated);
            if ($metadata) {
                $variants[(string)$label] = $metadata;
            }
        }
        return $variants;
    });
}

function bms_media_derivative_environment(string $mime = ''): array
{
    $mime = strtolower(trim($mime));
    $capability = $mime !== '' ? bms_media_resize_capability($mime) : [];
    $gdReady = false;
    if ($capability) {
        $gdReady = function_exists((string)$capability['load'])
            && function_exists((string)$capability['save'])
            && function_exists('imagecreatetruecolor')
            && function_exists('imagecopyresampled');
    }

    $generatedRoot = bms_public_path('media/_generated');
    $generatedParent = is_dir($generatedRoot) ? $generatedRoot : dirname($generatedRoot);
    $generatedWritable = is_dir($generatedRoot) ? is_writable($generatedRoot) : (is_dir($generatedParent) && is_writable($generatedParent));

    return [
        'mime' => $mime,
        'mime_supported' => (bool)$capability,
        'gd_available' => $gdReady,
        'imagick_available' => class_exists('Imagick'),
        'can_resize' => (bool)$capability && ($gdReady || class_exists('Imagick')),
        'generated_root' => $generatedRoot,
        'generated_root_exists' => is_dir($generatedRoot),
        'generated_root_writable' => $generatedWritable,
        'memory_limit' => (string)ini_get('memory_limit'),
        'upload_max_filesize' => (string)ini_get('upload_max_filesize'),
        'post_max_size' => (string)ini_get('post_max_size'),
    ];
}

function bms_media_image_variant_status(array $media): array
{
    $publicPath = trim(str_replace('\\', '/', (string)($media['public_path'] ?? '')), '/');
    $mime = strtolower((string)($media['mime_type'] ?? ''));
    $isImage = str_starts_with($mime, 'image/');
    $relative = bms_media_public_relative_from_url($publicPath);
    $sourceFile = $relative !== '' ? bms_public_path($relative) : '';
    $sourceExists = $sourceFile !== '' && is_file($sourceFile);
    $dimensions = $sourceExists ? bms_media_image_dimensions_for_public_path($relative) : [];
    $sourceWidth = (int)($dimensions['width'] ?? ($media['width'] ?? 0));
    $sourceHeight = (int)($dimensions['height'] ?? ($media['height'] ?? 0));
    $environment = bms_media_derivative_environment((string)($dimensions['mime'] ?? $mime));
    $recorded = bms_media_decode_image_variants($media);
    $targets = [];

    foreach (bms_media_upload_derivative_widths() as $label => $targetWidth) {
        $targetWidth = (int)$targetWidth;
        $variant = is_array($recorded[$label] ?? null) ? $recorded[$label] : [];
        $recordedPath = trim(str_replace('\\', '/', (string)($variant['path'] ?? '')), '/');
        $expectedPath = $relative !== '' ? bms_media_generated_relative_path($relative, $targetWidth) : '';
        $path = $recordedPath !== '' ? $recordedPath : $expectedPath;
        $file = $path !== '' ? bms_public_path($path) : '';
        $exists = $file !== '' && is_file($file);
        $reason = '';

        if (!$isImage) {
            $reason = 'Not an image file.';
        } elseif (!$sourceExists) {
            $reason = 'Original file is missing on disk.';
        } elseif ($sourceWidth < 1 || $sourceHeight < 1) {
            $reason = 'Image dimensions are not available.';
        } elseif ($targetWidth >= $sourceWidth) {
            $reason = 'Skipped because the original is not wider than ' . $targetWidth . 'px.';
        } elseif (!$environment['mime_supported']) {
            $reason = 'Skipped because this image type is not supported for resizing.';
        } elseif (!$environment['can_resize']) {
            $reason = 'Skipped because GD or Imagick image resizing is not available for this image type.';
        } elseif (!$environment['generated_root_writable']) {
            $reason = 'Skipped because the generated media folder is not writable.';
        } elseif (!$exists) {
            $reason = 'Not generated yet or generation failed before the file was written.';
        }

        $targets[(string)$label] = [
            'label' => (string)$label,
            'target_width' => $targetWidth,
            'path' => $path,
            'exists' => $exists,
            'file_size' => $exists ? (int)filesize($file) : 0,
            'reason' => $reason,
        ];
    }

    $created = 0;
    foreach ($targets as $target) {
        if (!empty($target['exists'])) {
            $created++;
        }
    }

    $summary = 'Ready';
    if (!$isImage) {
        $summary = 'Not an image';
    } elseif (!$sourceExists) {
        $summary = 'Original missing';
    } elseif (!$environment['mime_supported']) {
        $summary = 'Unsupported image type';
    } elseif (!$environment['can_resize']) {
        $summary = 'No resize engine available';
    } elseif (!$environment['generated_root_writable']) {
        $summary = 'Generated folder not writable';
    } elseif ($sourceWidth > 0 && $created < 1) {
        $hasEligible = false;
        foreach (bms_media_upload_derivative_widths() as $targetWidth) {
            if ((int)$targetWidth < $sourceWidth) {
                $hasEligible = true;
                break;
            }
        }
        $summary = $hasEligible ? 'No variants generated' : 'Original smaller than derivative targets';
    } elseif ($created > 0) {
        $summary = $created . ' variant' . ($created === 1 ? '' : 's') . ' available';
    }

    return [
        'is_image' => $isImage,
        'public_path' => $publicPath,
        'relative_path' => $relative,
        'source_exists' => $sourceExists,
        'source_width' => $sourceWidth,
        'source_height' => $sourceHeight,
        'source_file_size' => $sourceExists ? (int)filesize($sourceFile) : 0,
        'mime' => (string)($dimensions['mime'] ?? $mime),
        'environment' => $environment,
        'targets' => $targets,
        'created_count' => $created,
        'summary' => $summary,
    ];
}

function bms_media_regenerate_image_variants(int $id): array
{
    $media = bms_media_find($id);
    if (!$media) {
        throw new RuntimeException('Media item not found.');
    }
    if (!bms_media_is_image_item($media)) {
        throw new RuntimeException('Only image media can generate optimized variants.');
    }

    $publicPath = trim(str_replace('\\', '/', (string)($media['public_path'] ?? '')), '/');
    $relative = bms_media_public_relative_from_url($publicPath);
    if ($relative === '') {
        throw new RuntimeException('The original image path could not be resolved.');
    }
    $file = bms_public_path($relative);
    if (!is_file($file)) {
        throw new RuntimeException('The original image file is missing on disk.');
    }

    bms_media_delete_recorded_variants($media);
    bms_media_delete_generated_variants($publicPath);

    $variants = bms_media_generate_upload_derivatives($publicPath);
    $dimensions = bms_media_image_dimensions_for_public_path($relative);
    $json = $variants ? json_encode($variants, JSON_UNESCAPED_SLASHES) : null;

    $stmt = bms_db()->prepare('UPDATE ' . bms_table('media') . ' SET file_size = :file_size, width = :width, height = :height, mime_type = :mime_type, file_hash = :file_hash, image_variants_json = :image_variants_json, updated_at = NOW() WHERE id = :id');
    $stmt->execute([
        'file_size' => (int)filesize($file),
        'width' => !empty($dimensions['width']) ? (int)$dimensions['width'] : null,
        'height' => !empty($dimensions['height']) ? (int)$dimensions['height'] : null,
        'mime_type' => (string)($dimensions['mime'] ?? ($media['mime_type'] ?? '')),
        'file_hash' => bms_media_file_hash($file),
        'image_variants_json' => $json,
        'id' => $id,
    ]);

    $updated = bms_media_find($id) ?? $media;
    $report = bms_media_image_variant_status($updated);
    $report['generated_now'] = count($variants);
    return $report;
}

function bms_media_regeneration_batch_size(): int
{
    return 5;
}

function bms_media_regeneration_mode(string $mode): string
{
    $mode = strtolower(trim($mode));
    return in_array($mode, ['missing', 'all'], true) ? $mode : 'missing';
}

function bms_media_regeneration_candidate_sql(string $mode = 'missing', int $afterId = 0, int $limit = 5): array
{
    $mode = bms_media_regeneration_mode($mode);
    $afterId = max(0, $afterId);
    $limit = max(1, min(25, $limit));

    $where = [
        'trashed_at IS NULL',
        'id > :after_id',
        'mime_type LIKE :image_mime',
        'public_path LIKE :media_prefix',
        'public_path NOT LIKE :generated_prefix',
    ];
    $params = [
        'after_id' => $afterId,
        'image_mime' => 'image/%',
        'media_prefix' => 'media/%',
        'generated_prefix' => 'media/_generated/%',
    ];

    if ($mode === 'missing') {
        $where[] = "(image_variants_json IS NULL OR image_variants_json = '' OR image_variants_json = '[]')";
    }

    $sql = 'SELECT * FROM ' . bms_table('media') . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY id ASC LIMIT ' . $limit;
    return [$sql, $params];
}

function bms_media_regeneration_candidates(string $mode = 'missing', int $afterId = 0, int $limit = 5): array
{
    if (!bms_is_installed()) {
        return [];
    }
    [$sql, $params] = bms_media_regeneration_candidate_sql($mode, $afterId, $limit);
    try {
        $stmt = bms_db()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll() ?: [];
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_media_regeneration_candidates', $e);
        return [];
    }
}

function bms_media_regeneration_count(string $mode = 'missing'): int
{
    if (!bms_is_installed()) {
        return 0;
    }
    $mode = bms_media_regeneration_mode($mode);
    $where = [
        'trashed_at IS NULL',
        'mime_type LIKE :image_mime',
        'public_path LIKE :media_prefix',
        'public_path NOT LIKE :generated_prefix',
    ];
    $params = [
        'image_mime' => 'image/%',
        'media_prefix' => 'media/%',
        'generated_prefix' => 'media/_generated/%',
    ];
    if ($mode === 'missing') {
        $where[] = "(image_variants_json IS NULL OR image_variants_json = '' OR image_variants_json = '[]')";
    }

    try {
        $stmt = bms_db()->prepare('SELECT COUNT(*) FROM ' . bms_table('media') . ' WHERE ' . implode(' AND ', $where));
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_media_regeneration_count', $e);
        return 0;
    }
}

function bms_media_regeneration_summary(): array
{
    if (!bms_is_installed()) {
        return ['total_images' => 0, 'with_variants' => 0, 'missing_variants' => 0, 'all_candidates' => 0];
    }

    try {
        $base = 'FROM ' . bms_table('media') . " WHERE trashed_at IS NULL AND mime_type LIKE 'image/%' AND public_path LIKE 'media/%' AND public_path NOT LIKE 'media/_generated/%'";
        $total = (int)bms_db()->query('SELECT COUNT(*) ' . $base)->fetchColumn();
        $with = (int)bms_db()->query("SELECT COUNT(*) " . $base . " AND image_variants_json IS NOT NULL AND image_variants_json <> '' AND image_variants_json <> '[]'")->fetchColumn();
        return [
            'total_images' => $total,
            'with_variants' => $with,
            'missing_variants' => max(0, $total - $with),
            'all_candidates' => $total,
        ];
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_media_regeneration_summary', $e);
        return ['total_images' => 0, 'with_variants' => 0, 'missing_variants' => 0, 'all_candidates' => 0];
    }
}

function bms_media_regeneration_run_batch(string $mode = 'missing', int $afterId = 0, int $limit = 5): array
{
    $mode = bms_media_regeneration_mode($mode);
    $limit = max(1, min(25, $limit));
    $items = bms_media_regeneration_candidates($mode, max(0, $afterId), $limit);
    $result = [
        'mode' => $mode,
        'limit' => $limit,
        'after_id' => max(0, $afterId),
        'last_id' => max(0, $afterId),
        'processed' => 0,
        'generated' => 0,
        'skipped' => 0,
        'failed' => 0,
        'items' => [],
        'has_more' => false,
        'remaining_estimate' => 0,
    ];

    foreach ($items as $media) {
        $id = (int)($media['id'] ?? 0);
        if ($id > 0) {
            $result['last_id'] = max((int)$result['last_id'], $id);
        }
        $name = (string)($media['original_filename'] ?? $media['filename'] ?? ('Media #' . $id));
        try {
            $report = bms_media_regenerate_image_variants($id);
            $generated = (int)($report['generated_now'] ?? 0);
            $created = (int)($report['created_count'] ?? 0);
            $summary = bms_media_variant_status_text($report);
            $result['processed']++;
            if ($generated > 0 || $created > 0) {
                $result['generated']++;
            } else {
                $result['skipped']++;
            }
            $result['items'][] = [
                'id' => $id,
                'name' => $name,
                'status' => ($generated > 0 || $created > 0) ? 'generated' : 'skipped',
                'message' => $summary,
            ];
        } catch (Throwable $e) {
            $result['processed']++;
            $result['failed']++;
            $result['items'][] = [
                'id' => $id,
                'name' => $name,
                'status' => 'failed',
                'message' => bms_failure_message($e, 'Its image sizes could not be made because of an error on this site. The server error log has the detail.', 'media-regenerate'),
            ];
        }
    }

    $next = bms_media_regeneration_candidates($mode, (int)$result['last_id'], 1);
    $result['has_more'] = !empty($next);
    $result['remaining_estimate'] = bms_media_regeneration_count($mode);
    return $result;
}

function bms_media_variant_status_text(array $report): string
{
    $summary = trim((string)($report['summary'] ?? ''));
    $created = (int)($report['created_count'] ?? 0);
    if ($summary !== '') {
        return $summary;
    }
    return $created > 0 ? ($created . ' variant' . ($created === 1 ? '' : 's') . ' available') : 'No variants available';
}

function bms_media_decode_image_variants(array $media): array
{
    $raw = trim((string)($media['image_variants_json'] ?? ''));
    if ($raw === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function bms_media_delete_recorded_variants(array $media): void
{
    foreach (bms_media_decode_image_variants($media) as $variant) {
        if (!is_array($variant)) {
            continue;
        }
        $path = trim(str_replace('\\', '/', (string)($variant['path'] ?? '')), '/');
        if ($path === '' || !str_starts_with($path, 'media/_generated/') || str_contains($path, '..')) {
            continue;
        }
        $file = bms_public_path($path);
        if (is_file($file)) {
            @unlink($file);
        }
    }
}

function bms_media_delete_generated_variants(string $publicPath): void
{
    $relative = bms_media_public_relative_from_url($publicPath);
    if ($relative === '') {
        return;
    }

    $pattern = bms_public_path(bms_media_generated_relative_path($relative, 999999));
    $pattern = preg_replace('/-999999w\.[^.]+$/', '-*w.*', $pattern) ?? '';
    if ($pattern === '') {
        return;
    }

    foreach (glob($pattern) ?: [] as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
}
