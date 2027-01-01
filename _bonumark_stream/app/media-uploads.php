<?php

/**
 * Uploads: receiving files, and holding new files until their records are
 * saved. media.php loads this file.
 */

require_once __DIR__ . '/media.php';

function bms_media_upload_files(mixed $field): array
{
    if (!is_array($field) || !array_key_exists('name', $field)) {
        return [];
    }

    if (!is_array($field['name'])) {
        return (($field['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) ? [] : [$field];
    }

    $files = [];
    $count = count($field['name']);
    $keys = ['name', 'full_path', 'type', 'tmp_name', 'error', 'size'];
    for ($index = 0; $index < $count; $index++) {
        $file = [];
        foreach ($keys as $key) {
            if (isset($field[$key]) && is_array($field[$key])) {
                $file[$key] = $field[$key][$index] ?? ($key === 'error' ? UPLOAD_ERR_NO_FILE : '');
            }
        }
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $files[] = $file;
        }
    }

    return $files;
}

function bms_media_discard_new_upload(array $media): void
{
    $id = (int)($media['id'] ?? 0);
    $publicPath = trim((string)($media['public_path'] ?? ''));
    if ($publicPath !== '' && str_starts_with($publicPath, 'media/')) {
        $file = bms_public_path($publicPath);
        if (is_file($file)) {
            @unlink($file);
        }
        bms_media_delete_recorded_variants($media);
        bms_media_delete_generated_variants($publicPath);
    }
    if ($id > 0) {
        try {
            $stmt = bms_db()->prepare('DELETE FROM ' . bms_table('media') . ' WHERE id = :id');
            $stmt->execute(['id' => $id]);
        } catch (Throwable $e) {
            // Best-effort cleanup for a newly uploaded item that was never attached.
        }
    }
}

/*
 * Media held until its record is saved.
 *
 * An import writes each item, with the media files it copies, in one
 * database transaction, and restores each media library file before it
 * saves the file's record. A file written straight into media/ stays there
 * with no record when the request stops before the record is saved, at a
 * time or memory limit or in a crash. Inside bms_media_hold(), each new
 * media file is written instead to the same path inside a private folder,
 * _bonumark_stream/import-staging/media-hold/<token>/, and moved into
 * media/ once the records are saved. What a stopped request leaves there is
 * moved into place when its record was saved, and removed after a day when
 * it was not (bms_media_hold_sweep()).
 */

/** The private folder held media files wait in, a folder for each hold. */
function bms_media_hold_root(): string
{
    return bms_root_path('import-staging/media-hold');
}

/**
 * Run $write with the media files it writes held, then move them into
 * media/. $write saves their records before it returns: call this outside
 * any database transaction, with $write committing its own. When $write
 * throws, the files it wrote are removed and the exception goes on. Inside
 * another hold, $write runs in that one.
 */
function bms_media_hold(callable $write): mixed
{
    if (isset($GLOBALS['bms_media_hold'])) {
        return $write();
    }
    $folder = bms_media_hold_root() . '/' . bin2hex(random_bytes(12));
    $GLOBALS['bms_media_hold'] = $folder;
    try {
        $result = $write();
    } catch (Throwable $e) {
        bms_media_hold_remove($folder);
        throw $e;
    } finally {
        unset($GLOBALS['bms_media_hold']);
    }
    bms_media_hold_place($folder);
    return $result;
}

/** $publicPath, such as media/2026/05/photo.jpg, when it is a path inside media/; otherwise ''. */
function bms_media_hold_path(string $publicPath): string
{
    $path = trim(str_replace('\\', '/', $publicPath), '/');
    if (!str_starts_with($path, 'media/') || preg_match('#(^|/)\.{1,2}(/|$)|//|[\x00-\x1f]#', $path) === 1) {
        return '';
    }
    return $path;
}

/**
 * The file to write a new media file to that belongs at $publicPath: that
 * place in media/ or, inside a hold, the same path in the hold's folder.
 */
function bms_media_write_target(string $publicPath): string
{
    $folder = $GLOBALS['bms_media_hold'] ?? null;
    if (!is_string($folder)) {
        return bms_public_path($publicPath);
    }
    $path = bms_media_hold_path($publicPath);
    if ($path === '') {
        throw new RuntimeException('A media file would be written outside the media folder.');
    }
    $file = $folder . '/' . $path;
    $directory = dirname($file);
    if (!@bms_make_folder($directory, 0700)) {
        throw new RuntimeException('Could not create the private folder that holds imported media until it is saved: _bonumark_stream/import-staging/media-hold.');
    }
    return $file;
}

/** The file the media at $publicPath is in now: the held copy while the open hold has one, otherwise its place in media/. */
function bms_media_current_file(string $publicPath): string
{
    $folder = $GLOBALS['bms_media_hold'] ?? null;
    if (is_string($folder)) {
        $path = bms_media_hold_path($publicPath);
        if ($path !== '' && is_file($folder . '/' . $path)) {
            return $folder . '/' . $path;
        }
    }
    return bms_public_path($publicPath);
}

/** True when the media file at $publicPath exists, in media/ or held while its record is saved. */
function bms_media_file_exists(string $publicPath): bool
{
    return is_file(bms_media_current_file($publicPath));
}

/**
 * The files of a hold folder, each under the media path it belongs at:
 * derivatives first, so an original is moved last.
 *
 * @return array<string,string> media path => held file
 */
function bms_media_hold_files(string $folder): array
{
    $root = $folder . '/media';
    if (!is_dir($root) || is_link($root)) {
        return [];
    }
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $item) {
        if ($item->isLink() || !$item->isFile()) {
            continue;
        }
        $path = bms_media_hold_path('media/' . str_replace(DIRECTORY_SEPARATOR, '/', substr($item->getPathname(), strlen($root) + 1)));
        if ($path !== '') {
            $files[$path] = $item->getPathname();
        }
    }
    uksort($files, static fn(string $a, string $b): int => [!str_starts_with($a, 'media/_generated/'), $a] <=> [!str_starts_with($b, 'media/_generated/'), $b]);
    return $files;
}

/**
 * Move the files of a hold folder into media/, then remove the folder. A
 * file whose place is already taken is never replaced: its held copy is
 * removed. A file that cannot be moved stays held, for
 * bms_media_hold_sweep() to move later, and the error log names it.
 * Returns whether every file is in place.
 */
function bms_media_hold_place(string $folder): bool
{
    $placed = true;
    foreach (bms_media_hold_files($folder) as $path => $file) {
        $destination = bms_public_path($path);
        if (file_exists($destination) || is_link($destination)) {
            @unlink($file);
            continue;
        }
        if ((!@bms_make_folder(dirname($destination)) || !@rename($file, $destination)) && !file_exists($destination)) {
            $placed = false;
            error_log('Bonumark Stream could not move a held media file into place: ' . $path);
        }
    }
    if ($placed) {
        bms_media_hold_remove($folder);
    }
    return $placed;
}

/**
 * Deal with a hold folder a stopped request left behind. When the records
 * of its files were saved, the files go into place ('placed'): a record
 * with a held file's path and SHA-256 is the record of that file. When they
 * were not and nothing in the folder has changed since $cutoff (a Unix
 * time), the folder is removed ('removed'). Otherwise it is left as it is
 * ('kept'), as its request may still be running. A database error is
 * thrown, so a folder is never removed for a record that could not be
 * looked up.
 */
function bms_media_hold_sweep(string $folder, int $cutoff, int $lastChange): string
{
    $files = bms_media_hold_files($folder);
    $lookup = bms_db()->prepare('SELECT 1 FROM ' . bms_table('media') . ' WHERE public_path = ? AND file_hash = ? LIMIT 1');
    foreach ($files as $path => $file) {
        if (str_starts_with($path, 'media/_generated/')) {
            continue;
        }
        $lookup->execute([$path, (string)hash_file('sha256', $file)]);
        if ($lookup->fetchColumn() !== false) {
            return bms_media_hold_place($folder) ? 'placed' : 'kept';
        }
    }
    if ($lastChange < $cutoff) {
        bms_media_hold_remove($folder);
        return is_dir($folder) ? 'kept' : 'removed';
    }
    return 'kept';
}

/** Remove a hold folder and everything in it, without following symbolic links. */
function bms_media_hold_remove(string $folder): void
{
    if (!is_dir($folder) || is_link($folder)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($folder);
}

/**
 * What takes long in bms_media_upload(), for a caller that stores $file later:
 * checks it as that does, and writes it to $destination as the Media Library
 * keeps it, an image cleaned. bms_media_upload() then takes the result as its
 * option 'read', and $destination as the file.
 *
 * @return array{valid:array<string,mixed>,privacy:array<string,string>}
 */
function bms_media_read_ahead(array $file, string $destination): array
{
    $valid = bms_media_validate_upload($file, true);
    return ['valid' => array_diff_key($valid, ['tmp' => true]), 'privacy' => bms_media_privacy_store_upload($valid, $destination)];
}

function bms_media_upload(array $file, string $altText = '', string $caption = '', array $options = []): array
{
    if (!bms_is_installed()) {
        throw new RuntimeException('Bonumark Stream must be installed before uploading media.');
    }

    $altText = bms_media_validate_alt_text($altText);
    $read = $options['read'] ?? null;
    if ($read !== null && $read['privacy']['status'] === 'unconfirmed' && bms_media_privacy_mode() === 'strict') {
        // The site takes only what can be cleaned now.
        $read = null;
    }
    $valid = $read['valid'] ?? bms_media_validate_upload($file, true, !empty($options['image_only']));
    if (!empty($options['image_only']) && !str_starts_with((string)$valid['mime'], 'image/')) {
        throw new RuntimeException('This upload must be an image file.');
    }
    $generateDerivatives = array_key_exists('generate_derivatives', $options) ? (bool)$options['generate_derivatives'] : true;
    $relative = bms_media_unique_relative_path((string)$valid['original_name'], (string)$valid['extension']);
    // Inside a hold, the file waits in the hold's folder until its record is saved.
    $destination = bms_media_write_target('media/' . $relative);
    $dir = dirname($destination);
    if (!@bms_make_folder($dir)) {
        throw new RuntimeException('Could not create the media upload folder.');
    }

    $imageVariants = [];
    try {
        // One decode serves the cleaned file and its smaller sizes.
        [$privacy, $imageVariants] = bms_media_decoding_once($destination, static function () use ($file, $read, $valid, $destination, $relative, $generateDerivatives): array {
            if ($read !== null && !@rename((string)$file['tmp_name'], $destination) && !@copy((string)$file['tmp_name'], $destination)) {
                throw new RuntimeException('Could not store the uploaded media file.');
            }
            $privacy = $read['privacy'] ?? bms_media_privacy_store_upload($valid, $destination);
            @chmod($destination, 0644);
            return [$privacy, $generateDerivatives && str_starts_with((string)$valid['mime'], 'image/') ? bms_media_generate_upload_derivatives('media/' . $relative) : []];
        });
        $altText = trim($altText);
        $caption = trim($caption);
        if ($altText === '') {
            $altText = str_starts_with((string)$valid['mime'], 'image/') ? 'Uploaded image' : 'Uploaded media';
        }

        $storedSize = is_file($destination) ? (int)filesize($destination) : (int)$valid['size'];
        $storedWidth = (int)$valid['width'];
        $storedHeight = (int)$valid['height'];
        if (str_starts_with((string)$valid['mime'], 'image/')) {
            $storedInfo = @getimagesize($destination);
            if (is_array($storedInfo) && !empty($storedInfo[0]) && !empty($storedInfo[1])) {
                $storedWidth = (int)$storedInfo[0];
                $storedHeight = (int)$storedInfo[1];
            }
        }

        $imageVariantsJson = $imageVariants ? json_encode($imageVariants, JSON_UNESCAPED_SLASHES) : null;

        // A file a Remote API token stores records the token in the same
        // row, so no request ever finds the file by the name it was
        // uploaded with under the owner's rule (bms_media_name_rule()).
        // Before migration 0043 adds the column, no token is recorded.
        $apiTokenId = (int)($options['api_token_id'] ?? 0);
        $recordToken = $apiTokenId > 0 && bms_media_api_token_ready();
        $stmt = bms_db()->prepare('INSERT INTO ' . bms_table('media') . ' (filename, original_filename, public_path, mime_type, file_size, width, height, alt_text, caption, uploaded_by, ' . ($recordToken ? 'api_token_id, ' : '') . 'file_hash, image_variants_json, privacy_status, privacy_note, privacy_checked_at, created_at, updated_at) VALUES (:filename, :original_filename, :public_path, :mime_type, :file_size, :width, :height, :alt_text, :caption, :uploaded_by, ' . ($recordToken ? ':api_token_id, ' : '') . ':file_hash, :image_variants_json, :privacy_status, :privacy_note, NOW(), NOW(), NOW())');
        $stmt->execute(($recordToken ? ['api_token_id' => $apiTokenId] : []) + [
            'filename' => basename($relative),
            'original_filename' => (string)$valid['original_name'],
            'public_path' => 'media/' . $relative,
            'mime_type' => (string)$valid['mime'],
            'file_size' => $storedSize,
            'width' => $storedWidth > 0 ? $storedWidth : null,
            'height' => $storedHeight > 0 ? $storedHeight : null,
            'alt_text' => $altText,
            'caption' => $caption,
            'uploaded_by' => array_key_exists('uploaded_by', $options) ? ($options['uploaded_by'] !== null ? (int)$options['uploaded_by'] : null) : bms_current_user_id(),
            'file_hash' => bms_media_file_hash($destination),
            'image_variants_json' => $imageVariantsJson,
            'privacy_status' => (string)($privacy['status'] ?? 'unconfirmed'),
            'privacy_note' => (string)($privacy['note'] ?? bms_media_privacy_default_note('unconfirmed')),
        ]);

        return bms_media_find((int)bms_db()->lastInsertId()) ?? [];
    } catch (Throwable $e) {
        if (is_file($destination)) {
            @unlink($destination);
        }
        foreach ($imageVariants as $variant) {
            $path = trim((string)($variant['path'] ?? ''));
            if ($path !== '') {
                $filePath = bms_media_current_file($path);
                if (is_file($filePath)) {
                    @unlink($filePath);
                }
            }
        }
        throw $e;
    }
}
