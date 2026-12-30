<?php

/**
 * Profile photos: their text, the ones shown, the form's rows, and storing
 * an upload. profiles.php loads this file.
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

/**
 * The rows of $photos, stored ones or a refused save's, in the Edit Profile
 * form: each photo's stored path and address, its text, whether a file the
 * page can't show again came with it, and, while there is room, an empty row.
 */
function bms_profile_photo_form_rows(array $photos, int $userId): array
{
    $rows = [];
    foreach (array_slice($photos, 0, BMS_PROFILE_PHOTO_LIMIT) as $slot => $photo) {
        $path = bms_profile_image_stored_path((string)($photo['path'] ?? ''), 'photo', $userId);
        $rows[] = [
            'slot' => $slot,
            'path' => $path,
            'url' => $path !== '' ? bms_profile_image_url($path, 'photo', $userId) : '',
            'alt' => (string)($photo['alt'] ?? ''),
            'caption' => (string)($photo['caption'] ?? ''),
            'file' => !empty($photo['file']),
            'mark' => (string)($photo['mark'] ?? ''),
            'starter' => false,
        ];
    }
    $slot = count($rows);
    if ($slot < BMS_PROFILE_PHOTO_LIMIT) {
        $rows[] = [
            'slot' => $slot,
            'path' => '',
            'url' => '',
            'alt' => '',
            'caption' => '',
            'file' => false,
            'mark' => '',
            'starter' => $slot > 0,
        ];
    }
    return $rows;
}

/** The file $files has for the photo in row $slot of the form, or [] when it has none, or one in another shape. */
function bms_profile_photo_file_for_slot(array $files, int $slot): array
{
    $group = $files['profile_photo_files'] ?? null;
    $file = [];
    foreach (['name', 'type', 'tmp_name', 'error', 'size'] as $key) {
        $value = is_array($group) && is_array($group[$key] ?? null) ? ($group[$key][$slot] ?? null) : null;
        if (!is_scalar($value)) {
            return [];
        }
        $file[$key] = $value;
    }
    return $file;
}

/** Check an uploaded Profile photo, as bms_media_validate_upload() does. A RuntimeException says why it is refused. */
function bms_profile_photo_validate_upload(array $file): array
{
    if (bms_profile_file_was_too_large($file)) {
        throw new RuntimeException('Profile photo is too large. Keep uploads under ' . bms_format_bytes(bms_profile_image_max_bytes('photo')) . '.');
    }
    $valid = bms_media_validate_upload($file);
    $allowed = bms_profile_image_kind('photo')['extensions'];
    if (!isset($allowed[strtolower((string)$valid['extension'])]) || !in_array(strtolower((string)$valid['mime']), array_values($allowed), true)) {
        throw new RuntimeException('Profile photos must be JPG, PNG, or WebP images.');
    }
    return $valid;
}

/** Put a checked Profile photo in the account's folder, cleaned, make its sizes, and return its stored path. */
function bms_profile_photo_store_upload(array $valid, int $userId): string
{
    $extension = strtolower((string)$valid['extension']);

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
        $publicPath = 'media/' . $relativeWithinMedia;
        bms_profile_image_store_file($valid, $destination, $publicPath, 'photo', 'Could not store the Profile photo.');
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
 * The photo rows of $form (bms_profile_form_from_request()), in its order,
 * at most four: each one's stored photo or '', its text, checked, whether to
 * remove it, and the file that came for it, or []. 'upload' is for the path
 * that file is stored at.
 */
function bms_profile_photo_rows_from_form(array $form, array $files, int $userId): array
{
    $removals = array_map(static fn(string $path): string => bms_profile_image_stored_path($path, 'photo', $userId), $form['photo_removals']);
    $rows = [];
    foreach ($form['photos'] as $slot => $photo) {
        $path = bms_profile_image_stored_path($photo['path'], 'photo', $userId);
        $row = ['path' => $path, 'remove' => $path !== '' && ($photo['remove'] || in_array($path, $removals, true)), 'file' => [], 'upload' => '', 'alt' => '', 'caption' => '', 'mark' => $photo['mark']];
        if (!$row['remove']) {
            $row['alt'] = bms_profile_text_with_limit($photo['alt'], 240, 'Profile photo alt text');
            $row['caption'] = bms_profile_text_with_limit($photo['caption'], 500, 'Profile photo caption');
            $row['file'] = $photo['file'] ? bms_profile_photo_file_for_slot($files, (int)$slot) : [];
        }
        $rows[] = $row;
    }
    foreach ($removals as $path) {
        if ($path !== '' && !in_array($path, array_column($rows, 'path'), true)) {
            $rows[] = ['path' => $path, 'remove' => true, 'file' => [], 'upload' => '', 'alt' => '', 'caption' => '', 'mark' => ''];
        }
    }
    return $rows;
}

/**
 * $rows (bms_profile_photo_rows_from_form()) where the form with $key was sent
 * before, as after a slow save was stopped in the browser: a new photo that
 * its first save stored, and that is still in $stored, the Profile's photos,
 * is named by its path in place of its file. 'sent' says which file a row's
 * is, for bms_profile_note_photos_sent().
 */
function bms_profile_photo_rows_sent_before(string $key, array $rows, array $stored): array
{
    $before = $key !== '' && is_array($_SESSION['bms_profile_photos_sent'][$key] ?? null) ? $_SESSION['bms_profile_photos_sent'][$key] : [];
    $free = array_diff(array_column($stored, 'path'), array_column($rows, 'path'));
    foreach ($rows as $index => $row) {
        $file = (string)($row['file']['tmp_name'] ?? '');
        $rows[$index]['sent'] = $key !== '' && $file !== '' && is_file($file) ? (string)hash_file('sha256', $file) : '';
        foreach ($rows[$index]['sent'] !== '' ? $before : [] as $photo) {
            if (($photo['sent'] ?? '') === $rows[$index]['sent'] && in_array($photo['path'] ?? '', $free, true)) {
                $rows[$index] = ['path' => $photo['path'], 'file' => [], 'mark' => ''] + $rows[$index];
                $free = array_diff($free, [$photo['path']]);
                break;
            }
        }
    }
    return $rows;
}

/** Keep, for bms_profile_photo_rows_sent_before(), the new photos of $rows that a save of the form with $key stored: of the newest 20 forms. */
function bms_profile_note_photos_sent(string $key, array $rows): void
{
    $new = array_values(array_filter($rows, static fn(array $row): bool => $row['sent'] !== '' && $row['upload'] !== ''));
    if ($key === '' || $new === [] || session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    $forms = is_array($_SESSION['bms_profile_photos_sent'] ?? null) ? $_SESSION['bms_profile_photos_sent'] : [];
    $forms[$key] = [...(array)($forms[$key] ?? []), ...array_map(static fn(array $row): array => ['sent' => $row['sent'], 'path' => $row['upload']], $new)];
    $_SESSION['bms_profile_photos_sent'] = array_slice($forms, -20, null, true);
}

/**
 * The photos $stored once the form's $rows are applied to them
 * (bms_profile_photo_rows_from_form()). A stored photo the form doesn't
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
