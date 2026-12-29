<?php
/**
 * The Media Library: the files it takes, checking and storing an upload,
 * who may change an item, finding, changing and removing items, and how an
 * item is labelled and written in Markdown.
 *
 * The rest is in the media-*.php files, by topic. This file loads them
 * first, so they are all defined before anything else runs, as when they
 * were all in this file.
 */
require_once __DIR__ . '/media-privacy.php';
require_once __DIR__ . '/media-uploads.php';
require_once __DIR__ . '/media-lookup.php';
require_once __DIR__ . '/media-variants.php';
require_once __DIR__ . '/media-images.php';
require_once __DIR__ . '/media-usage.php';
require_once __DIR__ . '/database.php';

function bms_allowed_media_extensions(): array
{
    return [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'mp3' => 'audio/mpeg',
        'm4a' => 'audio/mp4',
        'wav' => 'audio/wav',
        'ogg' => 'audio/ogg',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'mov' => 'video/quicktime',
        'pdf' => 'application/pdf',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'txt' => 'text/plain',
    ];
}

function bms_allowed_media_accept_attribute(): string
{
    return 'image/*,audio/*,video/*,.pdf,.doc,.docx,.txt';
}

function bms_allowed_media_extensions_label(): string
{
    return 'JPG, PNG, GIF, WebP, MP3, M4A, WAV, OGG, MP4, WebM, MOV, PDF, DOC, DOCX, and TXT';
}

function bms_media_public_root(string $path = ''): string
{
    return bms_public_path('media' . ($path ? '/' . ltrim($path, '/') : ''));
}

function bms_media_url(string $relativePath): string
{
    $relativePath = trim(str_replace('\\', '/', $relativePath), '/');
    if (str_starts_with($relativePath, 'media/')) {
        return bms_url_path($relativePath);
    }
    return bms_url_path('media/' . $relativePath);
}

function bms_media_file_hash(string $path): string
{
    return is_file($path) ? hash_file('sha256', $path) : '';
}

function bms_media_expected_mime_for_extension(string $extension): string
{
    $allowed = bms_allowed_media_extensions();
    return (string)($allowed[strtolower($extension)] ?? 'application/octet-stream');
}

function bms_media_mime_matches_extension(string $extension, string $mime): bool
{
    $extension = strtolower($extension);
    $mime = strtolower(trim($mime));
    if ($mime === '') {
        return true;
    }

    $expected = strtolower(bms_media_expected_mime_for_extension($extension));
    if ($mime === $expected) {
        return true;
    }

    $aliases = [
        'jpg' => ['image/jpeg', 'image/pjpeg'],
        'jpeg' => ['image/jpeg', 'image/pjpeg'],
        'm4a' => ['audio/mp4', 'audio/x-m4a', 'audio/aac'],
        'wav' => ['audio/wav', 'audio/x-wav'],
        'mp4' => ['video/mp4', 'application/mp4'],
        'mov' => ['video/quicktime', 'video/mp4'],
        'txt' => ['text/plain', 'text/x-plain'],
        'doc' => ['application/msword', 'application/octet-stream'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
        'pdf' => ['application/pdf', 'application/octet-stream'],
    ];

    return in_array($mime, $aliases[$extension] ?? [], true);
}


function bms_current_media_upload_limit_mb(): int
{
    $mb = (int)bms_setting_or_config('media_upload_limit_mb');
    return max(1, min(128, $mb));
}

function bms_current_media_upload_limit_bytes(): int
{
    return bms_current_media_upload_limit_mb() * 1024 * 1024;
}

/** The largest file an upload form can send here, in bytes: the site's own limit, or PHP's for a file or a whole request, whichever is smallest. */
function bms_media_upload_max_bytes(): int
{
    $limits = [bms_current_media_upload_limit_bytes()];
    foreach (['upload_max_filesize', 'post_max_size'] as $setting) {
        $bytes = bms_php_ini_bytes((string)ini_get($setting));
        if ($bytes !== null && $bytes > 0) {
            $limits[] = $bytes;
        }
    }
    return min($limits);
}

/** The ending a file named by what is in it gets when that is a JPG, PNG, GIF or WebP image, otherwise ''. */
function bms_media_image_extension_of_file(string $path): string
{
    $info = $path !== '' && is_file($path) ? @getimagesize($path) : false;
    return match (is_array($info) ? $info[2] : 0) {
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG => 'png',
        IMAGETYPE_GIF => 'gif',
        IMAGETYPE_WEBP => 'webp',
        default => '',
    };
}

/**
 * Check a file for the Media Library and return it as the library reads it.
 * Its type is its name's ending, and what is in it has to match. With
 * $byContent, for a caller that names the stored file by the extension
 * returned, an image whose name has another ending, or none, is taken as
 * what it is: a WebP named photo.jpg, a PNG named IMG_4021. With
 * $imagesOnly, a file refused for its type is told the image types alone.
 */
function bms_media_validate_upload(array $file, bool $byContent = false, bool $imagesOnly = false): array
{
    if (in_array($file['error'] ?? UPLOAD_ERR_NO_FILE, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
        throw new RuntimeException('Media file is too large. This server takes files of up to ' . bms_format_bytes(bms_media_upload_max_bytes(), 'tenths') . '.');
    }
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Upload failed. Choose a media file and try again.');
    }

    $originalName = (string)($file['name'] ?? '');
    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $allowed = bms_allowed_media_extensions();
    if ($byContent) {
        $image = bms_media_image_extension_of_file((string)($file['tmp_name'] ?? ''));
        if ($image !== '' && ($allowed[$extension] ?? '') !== $allowed[$image]) {
            $extension = $image;
        }
    }
    if (!isset($allowed[$extension])) {
        throw new RuntimeException($imagesOnly
            ? 'Unsupported image type. Allowed formats: JPG, PNG, GIF, and WebP.'
            : 'Unsupported media type. Allowed formats: ' . bms_allowed_media_extensions_label() . '.');
    }

    $size = (int)($file['size'] ?? 0);
    if ($size <= 0) {
        throw new RuntimeException('The uploaded media file was empty.');
    }
    $limitBytes = bms_current_media_upload_limit_bytes();
    if ($size > $limitBytes) {
        throw new RuntimeException('Media file is too large. Keep uploads under ' . bms_format_bytes($limitBytes, 'tenths') . '.');
    }

    $tmp = (string)($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_file($tmp)) {
        throw new RuntimeException('Bonumark Stream could not read the uploaded media file.');
    }

    $width = null;
    $height = null;
    $mime = '';
    $isImage = str_starts_with((string)$allowed[$extension], 'image/');

    if ($isImage) {
        $imageInfo = @getimagesize($tmp);
        if (!is_array($imageInfo) || empty($imageInfo[0]) || empty($imageInfo[1])) {
            throw new RuntimeException('The uploaded file does not appear to be a valid image.');
        }
        $width = (int)$imageInfo[0];
        $height = (int)$imageInfo[1];
        $mime = (string)($imageInfo['mime'] ?? '');
        // Judged before anything decodes it.
        $problem = bms_media_image_problem($tmp, $width, $height);
        if ($problem !== '') {
            throw new RuntimeException($problem);
        }
    }

    if ($mime === '' && function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $mime = (string)finfo_file($finfo, $tmp);
            unset($finfo);
        }
    }

    if (!bms_media_mime_matches_extension($extension, $mime)) {
        throw new RuntimeException('Media type did not match the file extension.');
    }

    $normalizedMime = $mime !== '' ? ($mime === 'image/pjpeg' ? 'image/jpeg' : $mime) : (string)$allowed[$extension];
    if (in_array($extension, ['docx'], true)) {
        $normalizedMime = (string)$allowed[$extension];
    }

    return [
        'tmp' => $tmp,
        'original_name' => $originalName !== '' ? $originalName : ('media.' . $extension),
        'extension' => $extension,
        'mime' => $normalizedMime,
        'size' => $size,
        'width' => $width,
        'height' => $height,
    ];
}

function bms_media_random_basename(): string
{
    try {
        return 'bms-' . bin2hex(random_bytes(12));
    } catch (Throwable $e) {
        return 'bms-' . strtolower(str_replace('.', '', uniqid('', true)));
    }
}

function bms_media_unique_relative_path(string $originalName, string $extension): string
{
    $folder = date('Y/m');
    $extension = strtolower(preg_replace('/[^a-z0-9]+/i', '', $extension) ?? '');
    $extension = $extension !== '' ? $extension : 'bin';

    for ($attempt = 0; $attempt < 20; $attempt++) {
        $relative = $folder . '/' . bms_media_random_basename() . '.' . $extension;
        if (!bms_media_file_exists('media/' . $relative)) {
            return $relative;
        }
    }

    return $folder . '/' . bms_media_random_basename() . '-' . time() . '.' . $extension;
}

function bms_media_store_uploaded_file(string $source, string $destination): bool
{
    return is_uploaded_file($source)
        ? move_uploaded_file($source, $destination)
        : copy($source, $destination);
}

function bms_media_user_can_manage_item(array $media): bool
{
    if (!function_exists('bms_current_user')) {
        return false;
    }

    return function_exists('bms_current_user_can') && bms_current_user_can('manage_media');
}

function bms_require_media_item_access(array $media): void
{
    if (!bms_media_user_can_manage_item($media)) {
        bms_abort_request('You do not have permission to manage this media item.', 403);
    }
}

function bms_media_normalize_status(string $status): string
{
    $status = strtolower(trim($status));
    return in_array($status, ['active', 'trash', 'all'], true) ? $status : 'active';
}

function bms_media_is_trashed(array $media): bool
{
    return trim((string)($media['trashed_at'] ?? '')) !== '';
}

function bms_media_ids_from_request(array $source): array
{
    $raw = $source['media_ids'] ?? [];
    if (!is_array($raw)) {
        $raw = [$raw];
    }

    $ids = [];
    foreach ($raw as $value) {
        $id = (int)$value;
        if ($id > 0) {
            $ids[$id] = $id;
        }
    }
    return array_values($ids);
}

function bms_media_user_scope_sql(string $alias = ''): array
{
    return ['', []];
}

function bms_media_list(int $limit = 100, string $search = '', string $status = 'active'): array
{
    try {
        $limit = max(1, min(500, $limit));
        $status = bms_media_normalize_status($status);
        $sql = 'SELECT * FROM ' . bms_table('media');
        $params = [];
        $where = [];

        [$ownerWhere, $ownerParams] = bms_media_user_scope_sql();
        if ($ownerWhere !== '') {
            $where[] = $ownerWhere;
            $params = array_merge($params, $ownerParams);
        }

        if ($status === 'trash') {
            $where[] = 'trashed_at IS NOT NULL';
        } elseif ($status === 'active') {
            $where[] = 'trashed_at IS NULL';
        }

        $search = trim($search);
        if ($search !== '') {
            $where[] = '(original_filename LIKE :search_original_filename OR filename LIKE :search_filename OR alt_text LIKE :search_alt_text OR caption LIKE :search_caption)';
            $pattern = '%' . $search . '%';
            $params['search_original_filename'] = $pattern;
            $params['search_filename'] = $pattern;
            $params['search_alt_text'] = $pattern;
            $params['search_caption'] = $pattern;
        }

        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }

        $sql .= $status === 'trash'
            ? ' ORDER BY trashed_at DESC, updated_at DESC, id DESC LIMIT ' . $limit
            : ' ORDER BY created_at DESC, id DESC LIMIT ' . $limit;
        $stmt = bms_db()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll() ?: [];
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_media_list', $e);
        return [];
    }
}

function bms_media_find(int $id): ?array
{
    if ($id <= 0) {
        return null;
    }
    try {
        $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('media') . ' WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_media_find', $e, true);
        return null;
    }
}

function bms_media_find_by_public_path(string $publicPath): ?array
{
    $relative = bms_media_public_relative_from_url($publicPath);
    if ($relative === '') {
        $relative = trim(str_replace('\\', '/', html_entity_decode($publicPath, ENT_QUOTES | ENT_HTML5, 'UTF-8')), '/');
    }

    if ($relative === '' || !str_starts_with($relative, 'media/') || str_starts_with($relative, 'media/_generated/')) {
        return null;
    }
    if (preg_match('#(^|/)\.\.(/|$)#', $relative) === 1 || preg_match('/[\r\n]/', $relative) === 1) {
        return null;
    }
    if (!bms_is_installed()) {
        return null;
    }

    try {
        $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('media') . ' WHERE public_path = :public_path LIMIT 1');
        $stmt->execute(['public_path' => $relative]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_media_find_by_public_path', $e, true);
        return null;
    }
}

/** Matches the distributed utf8mb4 VARCHAR(255) metadata contract. */
function bms_media_validate_alt_text(string $value): string
{
    $value = trim($value);
    if (preg_match('//u', $value) !== 1) {
        throw new InvalidArgumentException('Alt text must be valid UTF-8 text.');
    }
    if (bms_text_length($value) > 255) {
        throw new InvalidArgumentException('Alt text must be 255 characters or fewer. Shorten the description and try again.');
    }
    return $value;
}

function bms_media_update(int $id, string $altText, string $caption): void
{
    $altText = bms_media_validate_alt_text($altText);
    if ($id <= 0) {
        throw new RuntimeException('Invalid media item.');
    }
    $media = bms_media_find($id);
    if (!$media) {
        throw new RuntimeException('Media item not found.');
    }
    bms_require_media_item_access($media);
    $stmt = bms_db()->prepare('UPDATE ' . bms_table('media') . ' SET alt_text = :alt_text, caption = :caption, updated_at = NOW() WHERE id = :id');
    $stmt->execute([
        'alt_text' => trim($altText),
        'caption' => trim($caption),
        'id' => $id,
    ]);
}

function bms_media_trash(int $id): void
{
    $media = bms_media_find($id);
    if (!$media) {
        throw new RuntimeException('Media item not found.');
    }
    bms_require_media_item_access($media);
    if (bms_media_is_trashed($media)) {
        return;
    }

    $stmt = bms_db()->prepare('UPDATE ' . bms_table('media') . ' SET trashed_at = NOW(), trashed_by = :trashed_by, updated_at = NOW() WHERE id = :id');
    $stmt->execute([
        'trashed_by' => bms_current_user_id(),
        'id' => $id,
    ]);
}

function bms_media_restore(int $id): void
{
    $media = bms_media_find($id);
    if (!$media) {
        throw new RuntimeException('Media item not found.');
    }
    bms_require_media_item_access($media);
    if (!bms_media_is_trashed($media)) {
        return;
    }

    $stmt = bms_db()->prepare('UPDATE ' . bms_table('media') . ' SET trashed_at = NULL, trashed_by = NULL, updated_at = NOW() WHERE id = :id');
    $stmt->execute(['id' => $id]);
}

function bms_media_delete_permanently(int $id): void
{
    $media = bms_media_find($id);
    if (!$media) {
        throw new RuntimeException('Media item not found.');
    }
    bms_require_media_item_access($media);
    if (!bms_media_is_trashed($media)) {
        throw new RuntimeException('Move this media item to trash before permanent deletion.');
    }
    bms_media_remove_stored($media);
}

/**
 * Remove a media item for good: its file, its smaller sizes and copies,
 * and its record. The caller has checked that it may.
 */
function bms_media_remove_stored(array $media): void
{
    $publicPath = trim((string)($media['public_path'] ?? ''));
    if ($publicPath !== '' && str_starts_with($publicPath, 'media/')) {
        $file = bms_public_path($publicPath);
        if (is_file($file)) {
            @unlink($file);
        }
        bms_media_delete_recorded_variants($media);
        bms_media_delete_generated_variants($publicPath);
    }
    $stmt = bms_db()->prepare('DELETE FROM ' . bms_table('media') . ' WHERE id = :id');
    $stmt->execute(['id' => (int)($media['id'] ?? 0)]);
}

function bms_media_bulk_action(array $ids, string $action): array
{
    $action = strtolower(trim($action));
    $results = [
        'processed' => 0,
        'failed' => 0,
        'messages' => [],
    ];

    foreach (array_values(array_unique(array_map('intval', $ids))) as $id) {
        if ($id <= 0) {
            continue;
        }
        try {
            if ($action === 'trash') {
                bms_media_trash($id);
            } elseif ($action === 'restore') {
                bms_media_restore($id);
            } elseif ($action === 'delete_permanently') {
                bms_media_delete_permanently($id);
            } else {
                throw new RuntimeException('Unsupported bulk media action.');
            }
            $results['processed']++;
        } catch (Throwable $e) {
            $results['failed']++;
            $results['messages'][] = bms_failure_message($e, 'An error on this site stopped the change. The server error log has the detail.', 'media-bulk-action');
        }
    }

    return $results;
}

function bms_media_bulk_action_label(string $action): string
{
    return match (strtolower(trim($action))) {
        'trash' => 'moved to trash',
        'restore' => 'restored',
        'delete_permanently' => 'permanently deleted',
        default => 'processed',
    };
}

function bms_media_public_url_for_item(array $media): string
{
    $publicPath = trim((string)($media['public_path'] ?? ''));
    if (str_starts_with($publicPath, 'media/')) {
        return bms_url_path($publicPath);
    }
    return bms_media_url($publicPath);
}


function bms_media_mime_type(array $media): string
{
    return strtolower(trim((string)($media['mime_type'] ?? '')));
}

function bms_media_is_image_item(array $media): bool
{
    return str_starts_with(bms_media_mime_type($media), 'image/');
}

function bms_media_kind_label(array $media): string
{
    $mime = bms_media_mime_type($media);
    if (str_starts_with($mime, 'image/')) {
        return 'Image';
    }
    if (str_starts_with($mime, 'audio/')) {
        return 'Audio';
    }
    if (str_starts_with($mime, 'video/')) {
        return 'Video';
    }
    if ($mime === 'application/pdf') {
        return 'PDF';
    }
    if (str_contains($mime, 'wordprocessingml') || $mime === 'application/msword') {
        return 'Document';
    }
    if ($mime === 'text/plain') {
        return 'Text file';
    }
    return 'File';
}

function bms_media_file_label(array $media): string
{
    return trim((string)($media['original_filename'] ?? $media['filename'] ?? 'Media file'));
}


/**
 * The Markdown that shows a library item: an image, or a link to a sound, a
 * video or a document, which the page makes a player of or leaves a link. A
 * code mark in the words is written as an apostrophe: a pair of them would be
 * read as code, and the image would not show.
 */
function bms_media_markdown(array $media): string
{
    $label = trim((string)($media['alt_text'] ?? ''));
    if ($label === '') {
        $label = bms_media_file_label($media);
    }
    $label = str_replace(["\n", "\r", '[', ']', '`'], [' ', ' ', '', '', "'"], $label);
    $url = bms_media_public_url_for_item($media);

    $mime = bms_media_mime_type($media);
    if (bms_media_is_image_item($media)) {
        return '![' . $label . '](' . $url . ')';
    }
    if (str_starts_with($mime, 'audio/')) {
        return '[Audio: ' . $label . '](' . $url . ')';
    }
    if (str_starts_with($mime, 'video/')) {
        return '[Video: ' . $label . '](' . $url . ')';
    }

    return '[' . $label . '](' . $url . ')';
}

