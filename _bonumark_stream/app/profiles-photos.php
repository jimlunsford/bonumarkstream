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

/**
 * The photo rows the Edit Profile form sent, in its order, at most four: each
 * one's stored photo or '', its text, whether to remove it, and the file
 * uploaded for it, which is stored now. $newPaths gets each file stored.
 */
function bms_profile_photo_rows_from_request(array $post, array $files, int $userId, array &$newPaths): array
{
    $sent = is_array($post['profile_photos'] ?? null) ? $post['profile_photos'] : [];
    $order = is_array($post['profile_photo_order'] ?? null) ? array_values($post['profile_photo_order']) : array_keys($sent);
    $removePaths = array_map(static fn(mixed $path): string => bms_profile_image_stored_path((string)$path, 'photo', $userId), is_array($post['profile_photo_remove_paths'] ?? null) ? $post['profile_photo_remove_paths'] : []);
    $rows = [];
    foreach ($order as $slotRaw) {
        $slot = (int)$slotRaw;
        if ($slot < 0 || $slot > 3 || isset($rows[$slot]) || !is_array($sent[$slot] ?? null)) {
            continue;
        }
        $path = bms_profile_image_stored_path((string)($sent[$slot]['existing_path'] ?? ''), 'photo', $userId);
        $row = ['path' => $path, 'remove' => $path !== '' && (!empty($sent[$slot]['remove']) || in_array($path, $removePaths, true)), 'upload' => '', 'alt' => '', 'caption' => ''];
        if (!$row['remove']) {
            $row['alt'] = bms_profile_text_with_limit((string)($sent[$slot]['alt'] ?? ''), 240, 'Profile photo alt text');
            $row['caption'] = bms_profile_text_with_limit((string)($sent[$slot]['caption'] ?? ''), 500, 'Profile photo caption');
            $file = bms_profile_photo_file_for_slot($files, $slot);
            if ($file && (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $row['upload'] = $newPaths[] = bms_profile_photo_store_upload($file, $userId);
            }
        }
        $rows[$slot] = $row;
    }
    foreach ($removePaths as $path) {
        if ($path !== '' && !in_array($path, array_column($rows, 'path'), true)) {
            $rows[] = ['path' => $path, 'remove' => true, 'upload' => '', 'alt' => '', 'caption' => ''];
        }
    }
    return array_values($rows);
}

/**
 * The photos $stored once the form's $rows are applied to them
 * (bms_profile_photo_rows_from_request()). A stored photo the form doesn't
 * name, which another browser added since the form was opened, stays, after
 * the form's own, and one that is no longer stored stays removed.
 */
function bms_profile_photos_with_rows(array $stored, array $rows): array
{
    $left = array_column($stored, null, 'path');
    $photos = [];
    foreach ($rows as $row) {
        $path = $row['upload'] !== '' ? $row['upload'] : (isset($left[$row['path']]) ? $row['path'] : '');
        if (!$row['remove'] && $path !== '') {
            $photos[] = ['path' => $path, 'alt' => $row['alt'], 'caption' => $row['caption']];
        }
        unset($left[$row['path']]);
    }
    return array_merge($photos, array_values($left));
}

/**
 * The photos part of a Profile save. The account's row is held from the read
 * of the stored photos to the write, as a Profile can have no row of its own
 * yet: a photo another browser added or removed since the form was opened
 * stays added or removed. When the two together are more than four, no photo
 * changes. Uploads are stored before the row is held. A file goes only once
 * the stored photos no longer name it, and a new one also when the save fails.
 */
function bms_apply_current_user_profile_photos_from_request(array $post, array $files): array
{
    $current = bms_current_user();
    $userId = (int)($current['id'] ?? 0);
    if ($userId < 1) {
        throw new RuntimeException('You must be signed in to edit Profile photos.');
    }

    $newPaths = [];
    $written = false;
    try {
        $rows = bms_profile_photo_rows_from_request($post, $files, $userId, $newPaths);
        $gone = bms_content_transaction(static function () use ($current, $userId, $rows, &$written): array {
            $held = bms_db()->prepare('SELECT id FROM ' . bms_table('users') . ' WHERE id = ? FOR UPDATE');
            $held->execute([$userId]);
            if ($held->fetchColumn() === false) {
                throw new RuntimeException('You must be signed in to edit Profile photos.');
            }
            $identity = bms_profile_identity_to_use($current, 'its photos were not changed');
            $stored = bms_profile_safe_photos(is_array($identity['profile_photos'] ?? null) ? $identity['profile_photos'] : [], $userId);
            $photos = bms_profile_photos_with_rows($stored, $rows);
            if (count($photos) > 4) {
                throw new RuntimeException('Your Profile was saved, but not its photos. A photo was added in another browser meanwhile, and a Profile has up to four. Check the photos here, then make your change again.');
            }
            bms_profile_identity_save($userId, array_replace($identity, ['profile_photos' => $photos]), ['profile_photos_json']);
            $written = true;
            return array_diff(array_column($stored, 'path'), array_column($photos, 'path'));
        }, 'Check the photos before you try again.');
    } catch (Throwable $e) {
        // Where the database didn't confirm what was written, a new file the
        // stored photos name, or may name, stays.
        $named = [];
        if ($written) {
            try {
                $named = array_column(bms_stored_profile_identity($userId, $current)['profile_photos'], 'path');
            } catch (Throwable $unread) {
                $named = $newPaths;
            }
        }
        foreach (array_diff($newPaths, $named) as $path) {
            bms_profile_image_delete_file($path, 'photo', $userId);
        }
        throw $e;
    }

    foreach ($gone as $path) {
        bms_profile_image_delete_file($path, 'photo', $userId);
    }

    return bms_profile_identity_for_user($userId, $current);
}
