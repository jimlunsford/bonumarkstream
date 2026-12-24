<?php

/**
 * Profile images: the profile picture, the cover and Profile photos: where
 * each is stored, checking and storing an upload, and the profile picture's
 * sizes and markup. profiles.php loads this file.
 */

require_once __DIR__ . '/profiles.php';

/**
 * What differs between the Profile images: the profile picture ('avatar'),
 * the cover ('cover') and the Profile photos ('photo'). The functions named
 * bms_profile_image_* serve all three and read their differences here.
 */
function bms_profile_image_kind(string $kind): array
{
    $jpgPngWebp = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
    return match ($kind) {
        'avatar' => [
            'field' => 'avatar',
            'folder' => 'avatars',
            'file_prefix' => 'avatar',
            'extensions' => ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'],
            'max_bytes' => 1024 * 1024 * 4,
            // Only the picture asks finfo for a type getimagesize() did not name.
            'finfo' => true,
            'widths' => [96, 192],
            'webp' => false,
            'messages' => [
                'upload_signed_out' => 'You must be signed in to upload a profile picture.',
                'remove_signed_out' => 'You must be signed in to remove a profile picture.',
                'failed' => 'Profile picture upload failed. Choose an image and try again.',
                'type' => 'Profile pictures must be JPG, PNG, GIF, or WebP images.',
                'empty' => 'The profile picture file was empty.',
                'too_large' => 'Profile picture is too large. Keep uploads under 4 MB.',
                'unreadable' => 'Bonumark Stream could not read the profile picture file.',
                'invalid' => 'The uploaded profile picture does not appear to be a valid image.',
                'mismatch' => 'Profile picture type did not match the file extension.',
                'folder' => 'Could not create the profile picture upload folder.',
                'store' => 'Could not store the profile picture.',
            ],
        ],
        'cover' => [
            'field' => 'cover_image',
            'folder' => 'profile-covers',
            'file_prefix' => 'cover',
            'extensions' => $jpgPngWebp,
            'max_bytes' => 1024 * 1024 * 6,
            'finfo' => false,
            'widths' => [480, 640, 960, 1280, 1600],
            'webp' => true,
            'fallback_width' => 1280,
            'sizes' => '(max-width: 760px) calc(100vw - 1rem), (max-width: 1120px) calc(100vw - 2rem), 1040px',
            'picture_class' => 'profile-cover-picture',
            // The cover loads first. Its <img> needs a size, given right after alt.
            'image' => ['loading' => 'eager', 'decoding' => 'async', 'fetchpriority' => 'high', 'class' => 'profile-cover-image ledger-profile-cover-image'],
            'needs_size' => true,
            'size_first' => true,
            'messages' => [
                'upload_signed_out' => 'You must be signed in to upload a cover image.',
                'remove_signed_out' => 'You must be signed in to remove a cover image.',
                'failed' => 'Cover image upload failed. Choose an image and try again.',
                'type' => 'Cover images must be JPG, PNG, or WebP images.',
                'empty' => 'The cover image file was empty.',
                'too_large' => 'Cover image is too large. Keep uploads under 6 MB.',
                'unreadable' => 'Bonumark Stream could not read the cover image file.',
                'invalid' => 'The uploaded cover does not appear to be a valid image.',
                'mismatch' => 'Cover image type did not match the file extension.',
                'folder' => 'Could not create the profile cover upload folder.',
                'store' => 'Could not store the cover image.',
            ],
        ],
        'photo' => [
            'folder' => 'profile-photos',
            'extensions' => $jpgPngWebp,
            // Profile galleries render substantially smaller slots than normal Stream media.
            // Keep dedicated small candidates so phones and multi-column desktop layouts do
            // not have to download a 480px image for a roughly 140-260px rendered slot.
            'widths' => [240, 360, 480, 800, 1200],
            'webp' => true,
            'fallback_width' => 480,
            // `auto` lets modern browsers use the actual laid-out slot for lazy
            // images, which stays accurate even when a code-free theme changes the
            // gallery column count. The following lengths are safe fallbacks.
            'sizes' => 'auto, (max-width: 640px) calc(50vw - 1.25rem), (max-width: 1100px) calc(50vw - 2rem), 520px',
            'picture_class' => 'profile-photo-picture',
            // Photos load lazily, at low priority. Their size, when known, comes after the class.
            'image' => ['loading' => 'lazy', 'decoding' => 'async', 'fetchpriority' => 'low', 'class' => 'profile-photo-image'],
            'needs_size' => false,
            'size_first' => false,
        ],
        default => throw new InvalidArgumentException('Unknown Profile image kind: ' . $kind),
    };
}

/**
 * $path as the stored path of a Profile image of $kind, or '' when it is
 * not one: a path inside the kind's own folder of media/ (avatars/ for the
 * profile picture, profile-covers/ for the cover, profile-photos/ for a
 * photo, and there the account's own folder when $userId is given) with no
 * ".." part. A full address is not a stored path. Only the text is read:
 * bms_profile_image_path() also looks at the file.
 */
function bms_profile_image_stored_path(string $path, string $kind, int $userId = 0): string
{
    $path = trim(str_replace('\\', '/', $path));
    if ($path === '' || preg_match('#^https?://#i', $path) === 1 || preg_match('/[\0\r\n]/', $path) === 1) {
        return '';
    }
    $path = ltrim($path, '/');
    if (!str_starts_with($path, 'media/')) {
        $path = 'media/' . $path;
    }
    if (!str_starts_with($path, bms_profile_image_folder($kind, $userId) . '/') || preg_match('#(^|/)\.\.(/|$)#', $path) === 1) {
        return '';
    }
    return $path;
}

/** The folder of media/ that holds the Profile images of $kind: the account's own folder there when $userId is given. */
function bms_profile_image_folder(string $kind, int $userId = 0): string
{
    return 'media/' . bms_profile_image_kind($kind)['folder'] . ($userId > 0 ? '/' . $userId : '');
}

/**
 * $path as the stored path of a Profile image of $kind
 * (bms_profile_image_stored_path()), or '' when it is not one or when what
 * is there, once links are followed, is outside the kind's folder (and the
 * account's own folder there when $userId is given). A picture, cover or
 * photo is checked here before it is shown or deleted.
 */
function bms_profile_image_path(string $path, string $kind, int $userId = 0): string
{
    $relative = bms_profile_image_stored_path($path, $kind, $userId);
    if ($relative === '') {
        return '';
    }
    $file = bms_public_path($relative);
    if (!file_exists($file) && !is_link($file)) {
        // Nothing is there to show or delete.
        return $relative;
    }
    $realFile = realpath($file);
    $realFolder = realpath(bms_public_path(bms_profile_image_folder($kind)));
    if ($realFile === false || $realFolder === false) {
        return '';
    }
    $inside = rtrim(str_replace('\\', '/', $realFolder), '/') . '/' . ($userId > 0 ? $userId . '/' : '');
    return str_starts_with(str_replace('\\', '/', $realFile), $inside) ? $relative : '';
}

/**
 * The copy of a stored Profile image that pages show at its own size, in
 * media/_generated/ as <name>-<its width>w.<type>, or '' when there is none
 * and none can be made. Pages never show the stored file itself: an image
 * stored before uploads were cleaned keeps the location and camera data it
 * was uploaded with. A missing copy is made once, with that data removed,
 * as an upload is cleaned (bms_media_privacy_clean_with_gd() or
 * bms_media_privacy_clean_with_imagick(); for a GIF, its first frame by
 * bms_profile_image_clean_gif()); with $clean false the stored file is
 * copied as it is, for an upload that was just cleaned.
 */
function bms_profile_image_full_copy(string $relative, bool $ensureMissing = true, bool $clean = true): string
{
    $relative = trim(str_replace('\\', '/', $relative), '/');
    if ($relative === '' || !str_starts_with($relative, 'media/') || str_starts_with($relative, 'media/_generated/')) {
        return '';
    }

    $dimensions = bms_media_image_dimensions_for_public_path($relative);
    $width = (int)($dimensions['width'] ?? 0);
    $source = (string)($dimensions['file'] ?? '');
    if ($width < 1 || $source === '' || !is_file($source)) {
        return '';
    }

    $copy = bms_media_generated_relative_path($relative, $width);
    $file = $copy !== '' ? bms_public_path($copy) : '';
    if ($file === '' || is_file($file)) {
        return $file === '' ? '' : $copy;
    }
    if (!$ensureMissing) {
        return '';
    }

    $dir = dirname($file);
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        return '';
    }
    $mime = strtolower((string)($dimensions['mime'] ?? ''));
    if (!$clean) {
        $made = @copy($source, $file);
    } elseif ($mime === 'image/gif') {
        $made = bms_profile_image_clean_gif($source, $file);
    } else {
        $made = bms_media_privacy_clean_with_gd($source, $file, $mime);
        if (!$made) {
            @unlink($file);
            $made = bms_media_privacy_clean_with_imagick($source, $file, $mime);
        }
    }
    if (!$made || !is_file($file)) {
        @unlink($file);
        return '';
    }
    @chmod($file, 0644);
    return $copy;
}

/**
 * A GIF profile picture's copy: its first frame, written by GD without the
 * comments and extensions the GIF carried. False when GD cannot read it.
 */
function bms_profile_image_clean_gif(string $source, string $destination): bool
{
    if (!function_exists('imagecreatefromgif') || !function_exists('imagegif') || !bms_media_can_decode($source)) {
        return false;
    }
    $image = @imagecreatefromgif($source);
    if (!$image instanceof GdImage) {
        return false;
    }
    $saved = (bool)@imagegif($image, $destination);
    unset($image);
    return $saved && is_file($destination) && filesize($destination) > 0;
}

/**
 * Make the candidates of a stored Profile image: a copy in its own type at
 * each of the kind's widths below its own and at its own
 * (bms_profile_image_full_copy()), and for a cover or photo a WebP copy at
 * each width up to its own, and at its own when that is below the largest.
 */
function bms_profile_image_generate_variants(string $path, string $kind): void
{
    $relative = bms_profile_image_path($path, $kind);
    if ($relative === '' || !is_file(bms_public_path($relative))) {
        return;
    }
    bms_profile_image_full_copy($relative);

    $dimensions = bms_media_image_dimensions_for_public_path($relative);
    $sourceWidth = (int)($dimensions['width'] ?? 0);
    if ($sourceWidth < 1 || empty($dimensions['height'])) {
        return;
    }

    $settings = bms_profile_image_kind($kind);
    foreach ($settings['widths'] as $width) {
        if ($width < $sourceWidth) {
            bms_media_generate_responsive_variant($relative, $width, $dimensions);
        }
        if ($settings['webp'] && $width <= $sourceWidth) {
            bms_profile_generate_modern_variant($relative, $width, $dimensions, bms_profile_modern_image_quality());
        }
    }

    if ($settings['webp'] && $sourceWidth < max($settings['widths'])) {
        bms_profile_generate_modern_variant($relative, $sourceWidth, $dimensions, bms_profile_modern_image_quality());
    }
}

/**
 * Delete a stored Profile image and its candidates, once
 * bms_profile_image_path() finds it inside the kind's folder: for a photo,
 * the account's own folder when $userId is given.
 */
function bms_profile_image_delete_file(string $path, string $kind, int $userId = 0): void
{
    $relative = bms_profile_image_path($path, $kind, $userId);
    if ($relative === '') {
        return;
    }

    $file = bms_public_path($relative);
    if (is_file($file)) {
        @unlink($file);
    }
    bms_media_delete_generated_variants($relative);
}

/**
 * The address pages show a stored cover or photo at, at its own size: its
 * copy (bms_profile_image_full_copy()), never the stored file. '' when it
 * is not one, its file is gone, or no copy can be made.
 */
function bms_profile_image_url(string $path, string $kind, int $userId = 0): string
{
    $relative = bms_profile_image_path($path, $kind, $userId);
    if ($relative === '' || !is_file(bms_public_path($relative))) {
        return '';
    }
    $copy = bms_profile_image_full_copy($relative);
    return $copy !== '' ? bms_url_path($copy) : '';
}

/** Whether the stored file of a profile picture, cover or photo is there, whether or not pages can show it. */
function bms_profile_image_stored(string $path, string $kind, int $userId = 0): bool
{
    $relative = bms_profile_image_path($path, $kind, $userId);
    return $relative !== '' && is_file(bms_public_path($relative));
}

/**
 * Check an uploaded profile picture or cover: [] when no file was sent,
 * otherwise its temporary file, type and size. A RuntimeException says why
 * an upload is refused.
 */
function bms_profile_image_validate_upload(array $file, string $kind): array
{
    $settings = bms_profile_image_kind($kind);
    $messages = $settings['messages'];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return [];
    }

    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException($messages['failed']);
    }

    $originalName = (string)($file['name'] ?? $settings['file_prefix']);
    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $allowed = $settings['extensions'];
    if (!isset($allowed[$extension])) {
        throw new RuntimeException($messages['type']);
    }

    $size = (int)($file['size'] ?? 0);
    if ($size <= 0) {
        throw new RuntimeException($messages['empty']);
    }
    if ($size > $settings['max_bytes']) {
        throw new RuntimeException($messages['too_large']);
    }

    $tmp = (string)($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_file($tmp)) {
        throw new RuntimeException($messages['unreadable']);
    }

    $imageInfo = @getimagesize($tmp);
    if (!is_array($imageInfo) || empty($imageInfo[0]) || empty($imageInfo[1])) {
        throw new RuntimeException($messages['invalid']);
    }
    if (!bms_media_image_fits_memory((int)$imageInfo[0], (int)$imageInfo[1])) {
        throw new RuntimeException(bms_media_image_too_large_message((int)$imageInfo[0], (int)$imageInfo[1]));
    }

    $mime = (string)($imageInfo['mime'] ?? '');
    if ($mime === '' && $settings['finfo'] && function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $mime = (string)finfo_file($finfo, $tmp);
            unset($finfo);
        }
    }

    if (!bms_media_mime_matches_extension($extension, $mime)) {
        throw new RuntimeException($messages['mismatch']);
    }

    return [
        'tmp' => $tmp,
        'original_name' => $originalName,
        'extension' => $extension,
        'mime' => $mime !== '' ? $mime : (string)$allowed[$extension],
        'width' => (int)$imageInfo[0],
        'height' => (int)$imageInfo[1],
    ];
}

/**
 * Put a checked profile picture or cover upload in the account's folder, as
 * <avatar|cover>-<date and time>-<8 hex digits>.<type>, cleaned by
 * bms_media_privacy_store_upload(), make its candidates, and return its
 * stored path.
 */
function bms_profile_image_store_upload(array $valid, string $kind, int $userId): string
{
    $settings = bms_profile_image_kind($kind);
    $relative = $settings['folder'] . '/' . $userId . '/' . $settings['file_prefix'] . '-' . date('YmdHis') . '-' . bin2hex(random_bytes(4)) . '.' . (string)$valid['extension'];
    $destination = bms_media_public_root($relative);
    $dir = dirname($destination);
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
        throw new RuntimeException($settings['messages']['folder']);
    }

    // Stored as a post photo is: a new image without its location and
    // camera data, or refused in Strict privacy mode when it cannot be
    // cleaned here.
    $path = 'media/' . $relative;
    try {
        $privacy = bms_media_privacy_store_upload($valid, $destination);
        if (!is_file($destination)) {
            throw new RuntimeException($settings['messages']['store']);
        }
        @chmod($destination, 0644);
        if (($privacy['status'] ?? '') === 'cleaned') {
            bms_profile_image_full_copy($path, true, false);
        }
        bms_profile_image_generate_variants($path, $kind);
    } catch (Throwable $e) {
        if (is_file($destination)) {
            @unlink($destination);
        }
        bms_media_delete_generated_variants($path);
        throw $e;
    }
    return $path;
}

/**
 * Store an uploaded profile picture or cover for the signed-in account and
 * save its path, then delete the one it replaces. When the save fails, the
 * new file is deleted and the old file and path stay as they were. Returns
 * the account for a picture, the Profile identity for a cover.
 */
function bms_update_current_user_profile_image(array $file, string $kind): array
{
    $messages = bms_profile_image_kind($kind)['messages'];
    $current = bms_current_user();
    $userId = (int)($current['id'] ?? 0);
    if ($userId < 1) {
        throw new RuntimeException($messages['upload_signed_out']);
    }

    $valid = bms_profile_image_validate_upload($file, $kind);
    if (!$valid) {
        return $kind === 'avatar' ? $current : bms_profile_identity_for_user($userId, $current);
    }

    $identity = $kind === 'avatar' ? [] : bms_profile_identity_to_use($current, 'its cover image was not changed');
    $path = bms_profile_image_store_upload($valid, $kind, $userId);
    try {
        if ($kind === 'avatar') {
            bms_user_avatar_save_path($userId, $path);
        } else {
            bms_profile_identity_save($userId, array_replace($identity, ['cover_image_path' => $path]), ['cover_image_path']);
        }
    } catch (Throwable $e) {
        bms_profile_image_delete_file($path, $kind);
        throw $e;
    }

    if ($kind === 'avatar') {
        bms_profile_image_delete_file((string)($current['avatar_path'] ?? ''), $kind);
        return bms_find_user_by_id($userId) ?? bms_current_user();
    }
    bms_profile_image_delete_file((string)($identity['cover_image_path'] ?? ''), $kind);
    return bms_profile_identity_for_user($userId, bms_find_user_by_id($userId) ?? $current);
}

/**
 * Clear the signed-in account's profile picture or cover, then delete its
 * file. Returns the account for a picture, the Profile identity for a
 * cover.
 */
function bms_remove_current_user_profile_image(string $kind): array
{
    $messages = bms_profile_image_kind($kind)['messages'];
    $current = bms_current_user();
    $userId = (int)($current['id'] ?? 0);
    if ($userId < 1) {
        throw new RuntimeException($messages['remove_signed_out']);
    }

    if ($kind === 'avatar') {
        bms_user_avatar_save_path($userId, '');
        bms_profile_image_delete_file((string)($current['avatar_path'] ?? ''), $kind);
        return bms_find_user_by_id($userId) ?? bms_current_user();
    }

    $identity = bms_profile_identity_to_use($current, 'its cover image was not removed');
    $stmt = bms_db()->prepare('UPDATE ' . bms_table('user_profiles') . " SET cover_image_path = '', updated_at = NOW() WHERE user_id = :user_id");
    $stmt->execute(['user_id' => $userId]);
    bms_profile_image_delete_file((string)($identity['cover_image_path'] ?? ''), $kind);
    return bms_profile_identity_for_user($userId, $current);
}

/**
 * The profile picture or cover part of a Profile save: remove it when
 * asked, otherwise store the file the request sent for it, if any.
 */
function bms_apply_current_user_profile_image_from_request(array $files, string $kind, bool $remove = false): array
{
    if ($remove) {
        return bms_remove_current_user_profile_image($kind);
    }

    $file = $files[bms_profile_image_kind($kind)['field']] ?? null;
    if (is_array($file) && (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE)) {
        return bms_update_current_user_profile_image($file, $kind);
    }

    $current = bms_current_user();
    return $kind === 'avatar' ? $current : bms_profile_identity_for_user((int)($current['id'] ?? 0), $current);
}

/** Save an account's profile picture path ('' for none). */
function bms_user_avatar_save_path(int $userId, string $path): void
{
    $stmt = bms_db()->prepare('UPDATE ' . bms_table('users') . ' SET avatar_path = :avatar_path, updated_at = NOW() WHERE id = :id');
    $stmt->execute(['avatar_path' => $path, 'id' => $userId]);
}

function bms_user_avatar_ensure_variant(string $avatarPath, int $targetWidth): string
{
    $targetWidth = (int)$targetWidth;
    if ($targetWidth < 1 || !in_array($targetWidth, bms_profile_image_kind('avatar')['widths'], true)) {
        return '';
    }

    $relative = bms_profile_image_path($avatarPath, 'avatar');
    if ($relative === '') {
        return '';
    }

    $generated = bms_media_generated_relative_path($relative, $targetWidth);
    if ($generated !== '' && is_file(bms_public_path($generated))) {
        return $generated;
    }

    $dimensions = bms_media_image_dimensions_for_public_path($relative);
    if (empty($dimensions['width']) || empty($dimensions['height'])) {
        return '';
    }

    $generated = bms_media_generate_responsive_variant($relative, $targetWidth, $dimensions);
    if ($generated !== '' && is_file(bms_public_path($generated))) {
        return $generated;
    }

    return '';
}

function bms_user_avatar_variant_url(string $avatarPath, int $targetWidth = 192, bool $allowLargerFallback = true): string
{
    $relative = bms_profile_image_path($avatarPath, 'avatar');
    if ($relative === '') {
        return '';
    }

    $targetWidth = max(1, min(512, $targetWidth));
    $exact = bms_user_avatar_ensure_variant($relative, $targetWidth);
    if ($exact !== '') {
        return bms_url_path($exact);
    }

    $widths = bms_profile_image_kind('avatar')['widths'];
    sort($widths, SORT_NUMERIC);
    $preferred = [];
    foreach ($widths as $width) {
        $width = (int)$width;
        if ($width <= $targetWidth) {
            $preferred[] = $width;
        }
    }
    rsort($preferred, SORT_NUMERIC);

    if ($allowLargerFallback) {
        foreach ($widths as $width) {
            $width = (int)$width;
            if ($width > $targetWidth) {
                $preferred[] = $width;
            }
        }
    }

    $preferred = array_values(array_unique($preferred));
    foreach ($preferred as $width) {
        $generated = bms_media_generated_relative_path($relative, (int)$width);
        if ($generated !== '' && is_file(bms_public_path($generated))) {
            return bms_url_path($generated);
        }
    }

    return '';
}

/**
 * The address of an account's profile picture: a full address as stored,
 * or a picture inside media/avatars/ (bms_profile_image_path()), at the
 * candidate nearest $targetWidth or its copy at its own size
 * (bms_profile_image_full_copy()), never the stored file. '' when it has
 * none.
 */
function bms_user_avatar_url(array $user, int $targetWidth = 192, bool $allowLargerFallback = true): string
{
    $path = trim(str_replace('\\', '/', (string)($user['avatar_path'] ?? '')));
    if (preg_match('#^https?://#i', $path) === 1) {
        return $path;
    }

    $relative = bms_profile_image_path($path, 'avatar');
    if ($relative === '' || !is_file(bms_public_path($relative))) {
        return '';
    }
    $variant = bms_user_avatar_variant_url($relative, $targetWidth, $allowLargerFallback);
    if ($variant !== '') {
        return $variant;
    }
    // Never the stored file: its copy at its own size.
    $copy = bms_profile_image_full_copy($relative);
    return $copy !== '' ? bms_url_path($copy) : '';
}

function bms_user_avatar_markup(array $user, string $class = '', int $targetWidth = 96, ?int $displaySize = null, bool $allowLargerFallback = true): string
{
    $targetWidth = max(1, min(512, $targetWidth));
    $displaySize = $displaySize !== null ? max(1, min(512, $displaySize)) : $targetWidth;
    $url = bms_user_avatar_url($user, $targetWidth, $allowLargerFallback);
    $class = trim($class);
    $extraClass = $class !== '' ? ' ' . preg_replace('/[^a-zA-Z0-9_ -]/', '', $class) : '';
    if ($url !== '') {
        $name = trim((string)($user['display_name'] ?? $user['username'] ?? ''));
        $alt = $name !== '' ? $name : 'Profile picture';
        $attributes = bms_media_image_attributes($url, $alt, [
            'class' => 'stream-author-avatar stream-author-image' . $extraClass,
            'loading' => 'lazy',
            'decoding' => 'async',
            'width' => $displaySize,
            'height' => $displaySize,
        ]);
        return '<img ' . $attributes . '>';
    }

    return '<span class="stream-author-avatar stream-author-initials' . $extraClass . '">' . htmlspecialchars(bms_user_initials($user), ENT_QUOTES, 'UTF-8') . '</span>';
}
