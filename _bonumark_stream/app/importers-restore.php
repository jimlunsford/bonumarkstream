<?php

/**
 * Restoring a Bonumark export's Media Library and revisions: keeping the
 * export until the import finishes, reading files from it, and restoring
 * them in steps. importers.php loads this file.
 */

require_once __DIR__ . '/importers.php';

/**
 * Keep the export a preview reads its media from until the import finishes.
 * A file from the import folder stays there and is recorded by name, size,
 * and time. Any other file, such as a browser upload, moves into private
 * import staging under $token.
 *
 * @param array<string,mixed> $file
 * @return array{kind:string,name:string,size:int,modified:int}
 */
function bms_import_keep_archive(array $file, string $token): array
{
    $archive = is_array($file['bms_archive'] ?? null) ? $file['bms_archive'] : [];
    if (($archive['kind'] ?? '') === 'folder') {
        return ['kind' => 'folder', 'name' => (string)$archive['name'], 'size' => (int)$archive['size'], 'modified' => (int)$archive['modified']];
    }
    $source = (string)($file['tmp_name'] ?? '');
    $directory = bms_import_staging_root($token);
    if (!bms_make_folder($directory)) {
        throw new RuntimeException('Could not create the private import staging folder.');
    }
    $destination = $directory . '/source.zip';
    $kept = is_uploaded_file($source) ? move_uploaded_file($source, $destination) : copy($source, $destination);
    if (!$kept || !is_file($destination)) {
        throw new RuntimeException('Could not keep the export for the media restore.');
    }
    @chmod($destination, 0600);
    clearstatcache(true, $destination);
    return ['kind' => 'staged', 'name' => 'source.zip', 'size' => (int)filesize($destination), 'modified' => (int)filemtime($destination)];
}

/**
 * Open the export a media library restore reads from, or null for a preview
 * whose media was staged when it was created. A file in the import folder
 * must be the one the preview read.
 */
function bms_import_open_media_archive(array $library): ?ZipArchive
{
    $archive = is_array($library['archive'] ?? null) ? $library['archive'] : [];
    $kind = (string)($archive['kind'] ?? '');
    if ($kind === '') {
        return null;
    }
    if ($kind === 'folder') {
        $entry = bms_import_folder_entry((string)($archive['name'] ?? ''));
        if ($entry === null || $entry['size'] !== (int)($archive['size'] ?? -1) || $entry['modified'] !== (int)($archive['modified'] ?? -1)) {
            throw new BMS_ImportSourceUnavailable(bms_import_source_unavailable_message(BMS_ImportSourceUnavailable::CHANGED), BMS_ImportSourceUnavailable::CHANGED);
        }
        $path = $entry['path'];
    } elseif ($kind === 'staged') {
        $path = bms_import_staging_path((string)($library['token'] ?? ''), 'source.zip');
    } else {
        throw new BMS_ImportSourceUnavailable(bms_import_source_unavailable_message(BMS_ImportSourceUnavailable::MISSING), BMS_ImportSourceUnavailable::MISSING);
    }
    if (!is_file($path) || !class_exists('ZipArchive')) {
        throw new BMS_ImportSourceUnavailable(bms_import_source_unavailable_message(BMS_ImportSourceUnavailable::MISSING), BMS_ImportSourceUnavailable::MISSING);
    }
    $zip = new ZipArchive();
    if ($zip->open($path, defined('ZipArchive::RDONLY') ? ZipArchive::RDONLY : 0) !== true) {
        throw new BMS_ImportSourceUnavailable(bms_import_source_unavailable_message(BMS_ImportSourceUnavailable::UNREADABLE), BMS_ImportSourceUnavailable::UNREADABLE);
    }
    return $zip;
}

/**
 * Copy one ZIP entry into private import staging without reading it into
 * memory (bms_zip_copy_entry()), and return its staged name. The entry must
 * be in the export's media folder: media/, or $root . 'media/' for an export
 * inside a folder.
 */
function bms_import_extract_archive_entry(ZipArchive $zip, string $entry, string $token, int $maxBytes, string $root = ''): string
{
    $entry = bms_zip_entry_name($entry);
    if ($entry === '' || !str_starts_with($entry, $root . 'media/')) {
        throw new RuntimeException('The export names a media file outside its media folder.');
    }
    $staged = substr(sha1($entry), 0, 12) . '-' . preg_replace('/[^a-z0-9._-]/i', '-', basename($entry));
    $destination = bms_import_staging_path($token, $staged);
    $directory = dirname($destination);
    if (!bms_make_folder($directory)) {
        throw new RuntimeException('Could not create the private import staging folder.');
    }
    try {
        bms_zip_copy_entry($zip, $entry, $destination, $maxBytes);
    } catch (BmsZipEntryException $e) {
        throw new RuntimeException($e->reason() === 'declared_size'
            ? 'The export does not include a readable copy of ' . basename($entry) . '.'
            : 'Could not read ' . basename($entry) . ' from the export.');
    }
    @chmod($destination, 0600);
    return $staged;
}

/**
 * Restore one media library file from the export: it and its derivatives are
 * copied into staging, restored, and removed from staging again. The files
 * restored are held until the file's record is saved, so a request stopped
 * before then leaves none in media/.
 *
 * @return array{status:string,path:string,message:string}
 */
function bms_import_restore_archived_media_item(array $item, ?ZipArchive $zip, string $token, string $root = ''): array
{
    $staged = [];
    try {
        $limit = bms_current_media_upload_limit_bytes();
        $entry = (string)($item['entry'] ?? '');
        if ($zip !== null && $entry !== '') {
            $item['staged'] = $staged[] = bms_import_extract_archive_entry($zip, $entry, $token, $limit, $root);
            $variants = [];
            foreach ((array)($item['variants'] ?? []) as $variant) {
                if (!is_array($variant)) {
                    continue;
                }
                $variantEntry = (string)($variant['entry'] ?? '');
                if ($variantEntry !== '') {
                    try {
                        $variant['staged'] = $staged[] = bms_import_extract_archive_entry($zip, $variantEntry, $token, $limit, $root);
                    } catch (Throwable $e) {
                        // A derivative that cannot be read is left out; Media → Regenerate can create it again.
                        continue;
                    }
                }
                $variants[] = $variant;
            }
            $item['variants'] = $variants;
        }
        return bms_media_hold(static fn(): array => bms_portability_restore_media_item($item, $token));
    } finally {
        foreach ($staged as $name) {
            @unlink(bms_import_staging_path($token, $name));
        }
    }
}

/**
 * Restore the media library of a Bonumark export, from the file after
 * position $restore['media_next'], until every file is done or $deadline (a
 * microtime) passes. Each file returns to its exported path, and its row
 * records where it was restored, so the posts that use it follow. Files are
 * read from the export one at a time and rows a few at a time, so memory use
 * does not grow with the export. Restoring a file again is safe: a file
 * already in place with the same bytes keeps its record.
 *
 * @param array<string,mixed> $restore
 * @return array<string,mixed> $restore with its media counts and next file updated
 */
function bms_import_restore_media_library_step(array $preview, array $restore, ?float $deadline = null): array
{
    $previewId = (int)($preview['id'] ?? 0);
    $library = is_array($preview['details']['media_library'] ?? null) ? $preview['details']['media_library'] : [];
    $token = (string)($library['token'] ?? '');
    $root = (string)($library['root'] ?? '');
    $zip = bms_import_open_media_archive($library);
    $pdo = bms_db();
    $select = $pdo->prepare('SELECT position, item_json FROM ' . bms_table('import_preview_media') . ' WHERE preview_id = ? AND position > ? ORDER BY position LIMIT 20');
    $record = $pdo->prepare('UPDATE ' . bms_table('import_preview_media') . ' SET status = ?, restored_path = ? WHERE preview_id = ? AND position = ?');
    try {
        while (true) {
            $select->execute([$previewId, (int)($restore['media_next'] ?? 0)]);
            $rows = $select->fetchAll(PDO::FETCH_ASSOC);
            if ($rows === []) {
                break;
            }
            foreach ($rows as $row) {
                $item = json_decode((string)$row['item_json'], true);
                $item = is_array($item) ? $item : [];
                $original = bms_portability_clean_media_path((string)($item['public_path'] ?? ''));
                try {
                    $result = bms_import_restore_archived_media_item($item, $zip, $token, $root);
                } catch (Throwable $e) {
                    $result = ['status' => 'failed', 'path' => '', 'message' => 'Could not restore media ' . basename($original) . ': ' . bms_failure_message($e, 'An error on this site stopped the restore. The server error log has the detail.', 'import-media-restore')];
                }
                $record->execute([$result['status'], $result['path'] !== '' ? $result['path'] : null, $previewId, (int)$row['position']]);
                $key = 'media_' . $result['status'];
                $restore[$key] = (int)($restore[$key] ?? 0) + 1;
                $warnings = is_array($restore['media_warnings'] ?? null) ? $restore['media_warnings'] : [];
                if ($result['path'] !== '' && $original !== '' && $result['path'] !== $original) {
                    $warnings[] = 'Restored media ' . basename($original) . ' as ' . basename($result['path']) . ' because a different file already uses its name.';
                }
                if ($result['message'] !== '') {
                    $warnings[] = $result['message'];
                }
                $restore['media_warnings'] = array_slice($warnings, 0, 50);
                $restore['media_next'] = (int)$row['position'];
                if ($deadline !== null && microtime(true) >= $deadline) {
                    break 2;
                }
            }
        }
    } finally {
        if ($zip !== null) {
            $zip->close();
        }
    }
    return $restore;
}

/**
 * Whether $entry, a ZIP entry of an export whose files sit at $root, holds
 * one revision of a Full export (bms_portability_revision_entry()).
 */
function bms_import_is_revision_entry(string $entry, string $root): bool
{
    $prefix = $root . 'revisions/';
    return str_starts_with($entry, $prefix) && preg_match('#^[A-Za-z0-9_-]+\.json$#D', substr($entry, strlen($prefix))) === 1;
}

/** Whether a preview's export carries revisions that are not restored yet. */
function bms_import_revisions_pending(array $preview): bool
{
    $restore = is_array($preview['restore'] ?? null) ? $preview['restore'] : [];
    return (int)($preview['details']['revisions']['count'] ?? 0) > 0 && empty($restore['revisions_done']);
}

/**
 * Whether a preview's import is over: a step reached its last item, whatever
 * became of each, and no revision of its export waits. Import offers no
 * Continue Import then.
 */
function bms_import_preview_is_over(array $preview): bool
{
    return (!empty($preview['progress']['finished']) || (int)$preview['next_position'] > (int)$preview['item_count']) && !bms_import_revisions_pending($preview);
}

/** The lock that lets one request at a time write a preview's import. */
function bms_import_preview_lock_name(array $preview): string
{
    return 'bms_import_' . substr(hash('sha256', (string)(bms_db_config()['name'] ?? '') . '|' . bms_table_prefix() . '|' . $preview['token']), 0, 40);
}

/**
 * Restore the revisions of a Bonumark Full export, from the ZIP entry at
 * position $restore['revisions_next'], until every one is read or $deadline
 * (a microtime) passes; at least one is read. It runs once every item of
 * the preview is written, since a revision goes to the post its item became.
 *
 * A revision of a post this import wrote goes to that post, under the post's
 * slug when the import renamed it. One whose post the export does not carry,
 * such as a post in Trash or one deleted, is restored without a post, under
 * its own slug, unless the same revision is here already. One whose post
 * was skipped or not imported is left out. A revision that uses a media file
 * the import restored under another name follows it, as the posts do.
 * Revisions are read one at a time, and up to 100 are written in one
 * transaction with the position after them, so a step stopped part way
 * never writes one twice.
 *
 * @param array<string,mixed> $restore
 * @return array<string,mixed> $restore with its revision counts and position updated
 */
function bms_import_restore_revisions_step(array $preview, array $restore, ?float $deadline = null): array
{
    $previewId = (int)$preview['id'];
    $details = is_array($preview['details'] ?? null) ? $preview['details'] : [];
    $library = is_array($details['media_library'] ?? null) ? $details['media_library'] : [];
    $root = (string)($library['root'] ?? '');
    foreach (['revisions_next', 'revisions_restored', 'revisions_unattached', 'revisions_present', 'revisions_left_out', 'revisions_failed'] as $key) {
        $restore[$key] = (int)($restore[$key] ?? 0);
    }
    $restore['revisions_total'] = (int)($details['revisions']['count'] ?? 0);
    $zip = bms_import_open_media_archive($library);
    if ($zip === null) {
        $restore['revisions_done'] = true;
        return $restore;
    }
    $pdo = bms_db();
    $lock = $pdo->quote(bms_import_preview_lock_name($preview));
    if ((int)$pdo->query('SELECT GET_LOCK(' . $lock . ', 0)')->fetchColumn() !== 1) {
        $zip->close();
        throw new RuntimeException('This import is already running in another window or tab. Wait for it to finish, then reload this page.');
    }
    $state = ['preview_id' => $previewId, 'typed' => bms_revisions_post_type_ready(), 'author_id' => bms_current_user_id(), 'posts' => [], 'statements' => []];
    try {
        $index = (int)$restore['revisions_next'];
        $worked = false;
        while ($index < $zip->numFiles) {
            $pdo->beginTransaction();
            try {
                for ($read = 0; $index < $zip->numFiles; $index++) {
                    if ($read >= 100 || ($worked && $deadline !== null && microtime(true) >= $deadline)) {
                        break;
                    }
                    $entry = bms_zip_entry_name_at($zip, $index);
                    if (!bms_import_is_revision_entry($entry, $root)) {
                        continue;
                    }
                    $worked = true;
                    $read++;
                    $restore['revisions_' . bms_import_restore_revision_entry($zip, $entry, $state)]++;
                }
                $restore['revisions_next'] = $index;
                $restore['revisions_done'] = $index >= $zip->numFiles;
                bms_import_preview_save_restore($previewId, $restore);
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
            if ($deadline !== null && microtime(true) >= $deadline) {
                break;
            }
        }
        $restore['revisions_done'] = $index >= $zip->numFiles;
    } finally {
        $zip->close();
        $pdo->query('SELECT RELEASE_LOCK(' . $lock . ')')->fetchAll();
    }
    return $restore;
}

/**
 * Restore one revision of a Full export (bms_import_restore_revisions_step()):
 * 'restored' when it went to its post, 'unattached' when it was restored
 * without a post, 'present' when the same revision without a post is here
 * already, 'left_out' when its post was not imported, or 'failed' when the
 * entry is not a revision this site can store.
 *
 * @param array<string,mixed> $state the step's preview, statements and posts found
 */
function bms_import_restore_revision_entry(ZipArchive $zip, string $entry, array &$state): string
{
    try {
        $revision = bms_portability_read_revision_document(bms_zip_read_entry($zip, $entry, 16777216));
    } catch (BmsZipEntryException $e) {
        $revision = null;
    }
    // A Page's revision needs the revisions table to record post types.
    if ($revision === null || ($revision['post_type'] === 'page' && !$state['typed'])) {
        return 'failed';
    }
    $postId = null;
    $slug = $revision['slug'];
    if ($revision['post'] !== '') {
        $post = bms_import_revision_post($revision, $state);
        if ($post === false) {
            return 'left_out';
        }
        if ($post !== null) {
            $postId = $post['id'];
            // The import renamed the post: its revisions under the slug it
            // had follow it.
            if ($revision['slug'] === bms_slugify($revision['post_slug']) && $post['slug'] !== '') {
                $slug = $post['slug'];
            }
        }
    }

    $body = $revision['body'];
    $frontMatter = $revision['front_matter'];
    $hash = $revision['content_hash'];
    $values = $frontMatter !== '' ? json_decode($frontMatter, true) : [];
    $values = is_array($values) ? $values : [];
    $featured = is_string($values['featured_media'] ?? null) ? $values['featured_media'] : '';
    $gallery = bms_normalize_media_gallery(is_array($values['media_gallery'] ?? null) ? $values['media_gallery'] : [], $featured);
    $changes = bms_import_item_media_changes(['preview_id' => $state['preview_id'], 'media_map' => [], 'media_removed' => []], (string)$body, $gallery);
    $moved = array_filter($changes['map'], static fn(string $to, string $from): bool => $to !== $from, ARRAY_FILTER_USE_BOTH);
    if ($moved !== []) {
        $body = bms_portability_rewrite_media_references((string)$body, $moved);
        if (isset($values['featured_media']) && is_string($values['featured_media'])) {
            $values['featured_media'] = bms_portability_rewrite_media_value($values['featured_media'], $moved);
        }
        if (is_array($values['media_gallery'] ?? null)) {
            $values['media_gallery'] = array_map(static fn($media) => is_string($media) ? bms_portability_rewrite_media_value($media, $moved) : $media, $values['media_gallery']);
        }
        if ($frontMatter !== '') {
            $frontMatter = (string)json_encode($values, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        $hash = hash('sha256', $body . "\n" . ($frontMatter !== '' ? $frontMatter : '{}'));
    }

    $pdo = bms_db();
    $typed = (bool)$state['typed'];
    $table = bms_table('revisions');
    if ($postId === null) {
        // One that is here already has the same text and the same values. Only
        // the time its post was made can be another: as it was on the site it
        // came from, which is how an earlier version stored it, or as it was
        // here when this site had another time zone.
        $state['statements']['same'] ??= $pdo->prepare('SELECT content_hash, content_body, content_front_matter FROM ' . $table . ' WHERE post_id IS NULL AND slug = ? AND status = ? AND created_at = ?' . ($typed ? ' AND post_type = ?' : ''));
        $state['statements']['same']->execute(array_merge([$slug, $revision['status'], $revision['created_at']], $typed ? [$revision['post_type']] : []));
        $others = static fn(string $json): array => array_diff_key((array)json_decode($json, true), ['stream_created_at' => true]);
        foreach ($state['statements']['same']->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            if (($hash !== null && $row['content_hash'] === $hash) || ($row['content_body'] === $body && $others((string)$row['content_front_matter']) === $others($frontMatter))) {
                return 'present';
            }
        }
    }
    $state['statements']['insert'] ??= $pdo->prepare('INSERT INTO ' . $table . ' (post_id, ' . ($typed ? 'post_type, ' : '') . 'slug, title, status, original_filename, markdown_path, content_body, content_front_matter, content_source, content_hash, author_id, created_at) VALUES (?, ' . ($typed ? '?, ' : '') . '?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    try {
        $state['statements']['insert']->execute(array_merge([$postId], $typed ? [$revision['post_type']] : [], [
            $slug, $revision['title'], $revision['status'], $revision['original_filename'], $revision['markdown_path'],
            $body, $frontMatter !== '' ? $frontMatter : null, $revision['content_source'], $hash, $state['author_id'], $revision['created_at'],
        ]));
    } catch (PDOException $e) {
        bms_log_admin_exception('import-revision', $e);
        return 'failed';
    }
    return $postId === null ? 'unattached' : 'restored';
}

/**
 * The post this import wrote for the export entry a revision names, as
 * ['id' => ..., 'slug' => ...]; null when the preview has no item for that
 * entry, or false when its item was skipped or not imported.
 *
 * @param array{post:string,post_slug:string} $revision
 * @param array<string,mixed> $state
 * @return array{id:int,slug:string}|false|null
 */
function bms_import_revision_post(array $revision, array &$state): array|false|null
{
    $key = $revision['post'];
    if (!array_key_exists($key, $state['posts'])) {
        if (count($state['posts']) >= 1000) {
            $state['posts'] = [];
        }
        $state['statements']['post'] ??= bms_db()->prepare('SELECT i.status, i.post_id, p.slug, JSON_UNQUOTE(JSON_EXTRACT(i.item_json, \'$.source\')) AS source FROM ' . bms_table('import_preview_items') . ' i LEFT JOIN ' . bms_table('posts') . ' p ON p.id = i.post_id WHERE i.preview_id = ? AND i.content_type = ? AND i.slug = ?');
        $slugKey = bms_slug_text($revision['post_slug'] !== '' ? $revision['post_slug'] : basename($key, '.md'));
        $state['statements']['post']->execute([$state['preview_id'], str_starts_with($key, 'markdown/pages/') ? 'page' : 'stream', substr($slugKey, 0, 190)]);
        $found = null;
        foreach ($state['statements']['post']->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ((string)$row['source'] === 'Bonumark export: ' . $key) {
                $found = (string)$row['status'] === 'imported' && (int)$row['post_id'] > 0 && $row['slug'] !== null
                    ? ['id' => (int)$row['post_id'], 'slug' => bms_slug_before_trash((string)$row['slug'])]
                    : false;
                break;
            }
        }
        $state['posts'][$key] = $found;
    }
    return $state['posts'][$key];
}
