<?php

/**
 * Profile photos: their text, the ones shown, the form's rows, and saving
 * them from the form. profiles.php loads this file.
 */

require_once __DIR__ . '/profiles.php';

function bms_profile_photo_text(string $value, int $limit): string
{
    $value = trim($value);
    if (function_exists('mb_substr')) {
        return bms_text_substr($value, 0, $limit);
    }
    return substr($value, 0, $limit);
}

function bms_profile_safe_photos(array $photos, int $userId = 0): array
{
    $safe = [];
    foreach ($photos as $photo) {
        if (!is_array($photo) || count($safe) >= 4) {
            continue;
        }
        $path = bms_profile_image_stored_path((string)($photo['path'] ?? ''), 'photo', $userId);
        if ($path === '') {
            continue;
        }
        $safe[] = [
            'path' => $path,
            'alt' => bms_profile_photo_text((string)($photo['alt'] ?? ''), 240),
            'caption' => bms_profile_photo_text((string)($photo['caption'] ?? ''), 500),
        ];
    }
    return $safe;
}

function bms_profile_public_photos(array $identity, int $userId): array
{
    $items = [];
    foreach (bms_profile_safe_photos(is_array($identity['profile_photos'] ?? null) ? $identity['profile_photos'] : [], $userId) as $photo) {
        $url = bms_profile_image_url((string)$photo['path'], 'photo', $userId);
        if ($url === '') {
            continue;
        }
        $attributes = bms_profile_image_attributes((string)$photo['path'], 'photo', (string)$photo['alt']);
        if ($attributes === '') {
            continue;
        }
        $items[] = [
            'path' => (string)$photo['path'],
            'url' => $url,
            'alt' => (string)$photo['alt'],
            'caption' => (string)$photo['caption'],
            'image_attributes' => $attributes,
            'image_markup' => bms_profile_image_picture_markup((string)$photo['path'], 'photo', (string)$photo['alt']),
        ];
        if (count($items) >= 4) {
            break;
        }
    }
    return $items;
}

function bms_profile_photo_form_rows(array $identity, int $userId): array
{
    $rows = [];
    $slot = 0;
    foreach (bms_profile_safe_photos(is_array($identity['profile_photos'] ?? null) ? $identity['profile_photos'] : [], $userId) as $photo) {
        if ($slot >= 4) {
            break;
        }
        $photo['slot'] = $slot;
        $photo['url'] = bms_profile_image_url((string)$photo['path'], 'photo', $userId);
        $photo['starter'] = false;
        $rows[] = $photo;
        $slot++;
    }
    if ($slot < 4) {
        $rows[] = [
            'slot' => $slot,
            'path' => '',
            'url' => '',
            'alt' => '',
            'caption' => '',
            'starter' => $slot > 0,
        ];
    }
    return $rows;
}

function bms_profile_photo_file_for_slot(array $files, int $slot): array
{
    $group = $files['profile_photo_files'] ?? null;
    if (!is_array($group) || !isset($group['error']) || !is_array($group['error'])) {
        return [];
    }
    return [
        'name' => (string)($group['name'][$slot] ?? ''),
        'type' => (string)($group['type'][$slot] ?? ''),
        'tmp_name' => (string)($group['tmp_name'][$slot] ?? ''),
        'error' => (int)($group['error'][$slot] ?? UPLOAD_ERR_NO_FILE),
        'size' => (int)($group['size'][$slot] ?? 0),
    ];
}

function bms_profile_photo_store_upload(array $file, int $userId): string
{
    $valid = bms_media_validate_upload($file);
    $extension = strtolower((string)($valid['extension'] ?? ''));
    $mime = strtolower((string)($valid['mime'] ?? ''));
    $allowed = bms_profile_image_kind('photo')['extensions'];
    if (!isset($allowed[$extension]) || !in_array($mime, array_values($allowed), true)) {
        throw new RuntimeException('Profile photos must be JPG, PNG, or WebP images.');
    }

    $folder = 'profile-photos/' . $userId;
    try {
        $random = bin2hex(random_bytes(5));
    } catch (Throwable $e) {
        $random = strtolower(str_replace('.', '', uniqid('', true)));
    }
    $filename = 'photo-' . date('YmdHis') . '-' . $random . '.' . $extension;
    $relativeWithinMedia = $folder . '/' . $filename;
    $destination = bms_media_public_root($relativeWithinMedia);
    $dir = dirname($destination);
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('Could not create the Profile photo upload folder.');
    }

    try {
        $privacy = bms_media_privacy_store_upload($valid, $destination);
        @chmod($destination, 0644);
        $publicPath = 'media/' . $relativeWithinMedia;
        if (($privacy['status'] ?? '') === 'cleaned') {
            // Already cleaned: its copy at its own size is the file itself.
            bms_profile_image_full_copy($publicPath, true, false);
        }
        bms_profile_image_generate_variants($publicPath, 'photo');
        return $publicPath;
    } catch (Throwable $e) {
        if (is_file($destination)) {
            @unlink($destination);
        }
        bms_media_delete_generated_variants('media/' . $relativeWithinMedia);
        throw $e;
    }
}

function bms_apply_current_user_profile_photos_from_request(array $post, array $files): array
{
    $current = bms_current_user();
    $userId = (int)($current['id'] ?? 0);
    if ($userId < 1) {
        throw new RuntimeException('You must be signed in to edit Profile photos.');
    }

    $identity = bms_profile_identity_to_use($current, 'its photos were not changed');
    $currentPhotos = bms_profile_safe_photos(is_array($identity['profile_photos'] ?? null) ? $identity['profile_photos'] : [], $userId);
    $currentByPath = [];
    foreach ($currentPhotos as $photo) {
        $currentByPath[(string)$photo['path']] = $photo;
    }

    $rows = is_array($post['profile_photos'] ?? null) ? $post['profile_photos'] : [];
    $order = is_array($post['profile_photo_order'] ?? null) ? array_values($post['profile_photo_order']) : array_keys($rows);
    $removePaths = is_array($post['profile_photo_remove_paths'] ?? null) ? $post['profile_photo_remove_paths'] : [];
    $remove = [];
    foreach ($removePaths as $path) {
        $path = bms_profile_image_stored_path((string)$path, 'photo', $userId);
        if ($path !== '' && isset($currentByPath[$path])) {
            $remove[$path] = true;
        }
    }

    $newPaths = [];
    $replacedOrRemoved = [];
    $represented = [];
    $photos = [];

    try {
        foreach ($order as $slotRaw) {
            if (count($photos) >= 4) {
                break;
            }
            $slot = (int)$slotRaw;
            if ($slot < 0 || $slot > 3 || !is_array($rows[$slot] ?? null)) {
                continue;
            }
            $row = $rows[$slot];
            $existingPath = bms_profile_image_stored_path((string)($row['existing_path'] ?? ''), 'photo', $userId);
            if ($existingPath !== '' && !isset($currentByPath[$existingPath])) {
                $existingPath = '';
            }
            if ($existingPath !== '') {
                $represented[$existingPath] = true;
            }
            if (!empty($row['remove']) && $existingPath !== '') {
                $remove[$existingPath] = true;
                continue;
            }
            if ($existingPath !== '' && isset($remove[$existingPath])) {
                continue;
            }

            $alt = bms_profile_text_with_limit((string)($row['alt'] ?? ''), 240, 'Profile photo alt text');
            $caption = bms_profile_text_with_limit((string)($row['caption'] ?? ''), 500, 'Profile photo caption');
            $file = bms_profile_photo_file_for_slot($files, $slot);
            $hasUpload = $file && (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
            $path = $existingPath;

            if ($hasUpload) {
                $path = bms_profile_photo_store_upload($file, $userId);
                $newPaths[] = $path;
                if ($existingPath !== '') {
                    $replacedOrRemoved[$existingPath] = true;
                }
            }

            if ($path === '') {
                continue;
            }
            $photos[] = ['path' => $path, 'alt' => $alt, 'caption' => $caption];
        }

        foreach ($currentPhotos as $photo) {
            if (count($photos) >= 4) {
                break;
            }
            $path = (string)$photo['path'];
            if (isset($represented[$path]) || isset($remove[$path]) || isset($replacedOrRemoved[$path])) {
                continue;
            }
            $photos[] = $photo;
        }

        foreach ($remove as $path => $_) {
            $replacedOrRemoved[$path] = true;
        }

        bms_profile_identity_save($userId, array_replace($identity, ['profile_photos' => array_values($photos)]), ['profile_photos_json']);
    } catch (Throwable $e) {
        foreach ($newPaths as $path) {
            bms_profile_image_delete_file((string)$path, 'photo', $userId);
        }
        throw $e;
    }

    foreach (array_keys($replacedOrRemoved) as $path) {
        bms_profile_image_delete_file((string)$path, 'photo', $userId);
    }

    return bms_profile_identity_for_user($userId, $current);
}
