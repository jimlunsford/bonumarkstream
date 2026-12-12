<?php
require_once __DIR__ . '/renderer.php';
require_once __DIR__ . '/pages.php';
require_once __DIR__ . '/import-media.php';
require_once __DIR__ . '/import-preview.php';
require_once __DIR__ . '/portability.php';
require_once __DIR__ . '/zip-entries.php';
require_once __DIR__ . '/importers/ImportItem.php';
require_once __DIR__ . '/importers/ImportResult.php';
require_once __DIR__ . '/importers/ImporterInterface.php';
require_once __DIR__ . '/importers/MarkdownImporter.php';
require_once __DIR__ . '/importers/HtmlMarkdown.php';
require_once __DIR__ . '/importers/JsonStream.php';
require_once __DIR__ . '/importers/JsonImporter.php';
require_once __DIR__ . '/importers/WordPressWxrImporter.php';
require_once __DIR__ . '/importers/TwitterArchiveImporter.php';
require_once __DIR__ . '/importers/BlueskyArchiveImporter.php';
require_once __DIR__ . '/importers/BonumarkExportImporter.php';


/** The export an import reads its media from is missing, changed, or unreadable. */
class BMS_ImportSourceUnavailable extends RuntimeException
{
    public const CHANGED = 1;
    public const MISSING = 2;
    public const UNREADABLE = 3;
}

/** What to tell the owner when the export for an import cannot be read. */
function bms_import_source_unavailable_message(int $reason): string
{
    return match ($reason) {
        BMS_ImportSourceUnavailable::CHANGED => 'The export in the import folder is missing or has changed since the preview was created. Create a new preview.',
        BMS_ImportSourceUnavailable::UNREADABLE => 'The export for this import could not be opened. Create a new preview.',
        default => 'The export for this import is no longer available. Create a new preview.',
    };
}

/**
 * True for a file an importer may read: a browser upload, a file in the
 * import folder, or an export Import keeps in private staging. The command
 * line can read any file.
 */
function bms_import_uploaded_file_is_readable(string $path): bool
{
    if ($path === '') {
        return false;
    }
    if (is_uploaded_file($path)) {
        return true;
    }
    if (PHP_SAPI === 'cli' && is_file($path)) {
        return true;
    }
    return bms_import_path_is_private_source($path);
}

/**
 * The largest file Import reads in any format except a Bonumark export, whose
 * media Import reads from the archive one file at a time. Markdown and
 * Bluesky files are read in one piece; WordPress, JSON, and Twitter/X files a
 * piece at a time.
 */
function bms_import_max_upload_bytes(): int
{
    return 128 * 1024 * 1024;
}

/**
 * The largest file this server accepts in a browser upload, from PHP's
 * upload_max_filesize and post_max_size. bytes is 0 when PHP sets no limit.
 * A web server or proxy in front of PHP, such as Nginx with
 * client_max_body_size, can accept less, and PHP cannot see that limit.
 *
 * @return array{enabled:bool,bytes:int,upload_max:string,post_max:string}
 */
function bms_import_browser_upload_limit(): array
{
    $uploadRaw = trim((string)ini_get('upload_max_filesize'));
    $postRaw = trim((string)ini_get('post_max_size'));
    $limits = [];
    foreach ([$uploadRaw, $postRaw] as $raw) {
        $bytes = bms_php_ini_bytes($raw);
        if ($bytes !== null && $bytes > 0) {
            $limits[] = $bytes;
        }
    }
    return [
        'enabled' => in_array(strtolower(trim((string)ini_get('file_uploads'))), ['1', 'on', 'yes', 'true'], true),
        'bytes' => $limits === [] ? 0 : min($limits),
        'upload_max' => $uploadRaw,
        'post_max' => $postRaw,
    ];
}

/** True when this request's body was larger than PHP's post_max_size, so PHP discarded it. */
function bms_import_request_exceeded_post_limit(): bool
{
    $length = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    $limit = bms_php_ini_bytes(trim((string)ini_get('post_max_size')));
    return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $_POST === [] && $_FILES === []
        && $length > 0 && $limit !== null && $limit > 0 && $length > $limit;
}

/**
 * The private folder the owner fills over FTP or SFTP with an import file
 * too large to upload in a browser. Import only reads from it. The owner
 * creates it, so their FTP or SFTP account can write to it.
 */
function bms_import_folder_path(): string
{
    return bms_root_path('imports');
}

/** The import folder as the owner sees it, from the site's root folder. */
function bms_import_folder_relative_path(): string
{
    return '_bonumark_stream/imports/';
}

/** @return list<string> */
function bms_import_file_extensions(): array
{
    return ['md', 'markdown', 'txt', 'json', 'xml', 'zip', 'car'];
}

/**
 * The file called $name directly inside the import folder, or null when
 * Import must not read it. Hidden files, symbolic links, folders, names
 * with a path, and unsupported file types are never read.
 *
 * @return array{name:string,path:string,size:int,modified:int,readable:bool}|null
 */
function bms_import_folder_entry(string $name): ?array
{
    if ($name === '' || strlen($name) > 255 || $name !== basename($name) || str_starts_with($name, '.')
        || preg_match('/[\x00-\x1F\x7F\/\\\\]/', $name) === 1
        || !in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), bms_import_file_extensions(), true)) {
        return null;
    }
    $folder = realpath(bms_import_folder_path());
    if ($folder === false || !is_dir($folder)) {
        return null;
    }
    $path = $folder . DIRECTORY_SEPARATOR . $name;
    clearstatcache(true, $path);
    if (is_link($path) || !is_file($path)) {
        return null;
    }
    $real = realpath($path);
    if ($real === false || dirname($real) !== $folder) {
        return null;
    }
    return ['name' => $name, 'path' => $real, 'size' => (int)filesize($real), 'modified' => (int)filemtime($real), 'readable' => is_readable($real)];
}

/**
 * The files Import can read from the import folder, by name.
 *
 * @return array{exists:bool,readable:bool,files:list<array{name:string,path:string,size:int,modified:int,readable:bool}>}
 */
function bms_import_folder_listing(): array
{
    $folder = bms_import_folder_path();
    if (!is_dir($folder)) {
        return ['exists' => false, 'readable' => false, 'files' => []];
    }
    $names = @scandir($folder);
    if (!is_array($names)) {
        return ['exists' => true, 'readable' => false, 'files' => []];
    }
    $files = [];
    foreach ($names as $name) {
        $entry = bms_import_folder_entry((string)$name);
        if ($entry !== null) {
            $files[] = $entry;
        }
    }
    usort($files, static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
    return ['exists' => true, 'readable' => true, 'files' => $files];
}

/** Why Import cannot read the import folder file called $name, or '' when it can. */
function bms_import_folder_file_problem(string $name): string
{
    $entry = bms_import_folder_entry($name);
    if ($entry === null) {
        return 'Choose a file from the import folder.';
    }
    if (!$entry['readable']) {
        return 'Bonumark Stream cannot read ' . $entry['name'] . ' in the import folder. Give the web server read permission for the file and try again.';
    }
    return '';
}

/**
 * An import folder file as Import reads an upload. Check it with
 * bms_import_folder_file_problem() first.
 *
 * @return array<string,mixed>
 */
function bms_import_folder_file(string $name): array
{
    $entry = bms_import_folder_entry($name);
    if ($entry === null || !$entry['readable']) {
        throw new RuntimeException('The import folder file cannot be read.');
    }
    return [
        'name' => $entry['name'],
        'tmp_name' => $entry['path'],
        'size' => $entry['size'],
        'error' => UPLOAD_ERR_OK,
        'bms_archive' => ['kind' => 'folder', 'name' => $entry['name'], 'size' => $entry['size'], 'modified' => $entry['modified']],
    ];
}

/** True for a file in the import folder or an export kept in private import staging. */
function bms_import_path_is_private_source(string $path): bool
{
    if (is_link($path) || !is_file($path)) {
        return false;
    }
    $real = realpath($path);
    if ($real === false) {
        return false;
    }
    $folder = realpath(bms_import_folder_path());
    if ($folder !== false && dirname($real) === $folder) {
        return bms_import_folder_entry(basename($real)) !== null;
    }
    $staging = realpath(bms_import_staging_root());
    return $staging !== false
        && preg_match('#^' . preg_quote($staging, '#') . '/[a-f0-9]{24}/source\.zip$#', $real) === 1;
}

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
    if (!is_dir($directory) && !mkdir($directory, 0755, true)) {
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
    if (!is_dir($directory) && !mkdir($directory, 0755, true)) {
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
                    $entry = bms_zip_entry_name(ltrim(trim(str_replace('\\', '/', (string)$zip->getNameIndex($index))), '/'));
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
        $state['statements']['same'] ??= $pdo->prepare('SELECT 1 FROM ' . $table . ' WHERE post_id IS NULL AND slug = ? AND status = ? AND created_at = ? AND content_hash <=> ?' . ($typed ? ' AND post_type = ?' : '') . ' LIMIT 1');
        $state['statements']['same']->execute(array_merge([$slug, $revision['status'], $revision['created_at'], $hash], $typed ? [$revision['post_type']] : []));
        $same = $state['statements']['same']->fetchColumn() !== false;
        $state['statements']['same']->closeCursor();
        if ($same) {
            return 'present';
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
        $slugKey = bms_import_slug_key($revision['post_slug'] !== '' ? $revision['post_slug'] : basename($key, '.md'));
        $state['statements']['post']->execute([$state['preview_id'], str_starts_with($key, 'markdown/pages/') ? 'page' : 'stream', substr($slugKey, 0, 190)]);
        $found = null;
        foreach ($state['statements']['post']->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ((string)$row['source'] === 'Bonumark export: ' . $key) {
                $found = (string)$row['status'] === 'imported' && (int)$row['post_id'] > 0 && $row['slug'] !== null
                    ? ['id' => (int)$row['post_id'], 'slug' => (string)$row['slug']]
                    : false;
                break;
            }
        }
        $state['posts'][$key] = $found;
    }
    return $state['posts'][$key];
}

/**
 * The time a request may spend restoring media before it stops and lets the
 * owner continue: about 10 seconds, less when PHP allows little time.
 */
function bms_import_step_seconds(): float
{
    $limit = (int)ini_get('max_execution_time');
    return $limit > 0 ? max(2.0, min(10.0, $limit * 0.4)) : 10.0;
}

/** @return list<BMS_ImporterInterface> */
function bms_importers(): array
{
    return [
        new BMS_MarkdownImporter(),
        new BMS_JsonImporter(),
        new BMS_WordPressWxrImporter(),
        new BMS_BonumarkExportImporter(),
        new BMS_BlueskyArchiveImporter(),
        new BMS_TwitterArchiveImporter(),
    ];
}

/** @param array<string,mixed> $file */
function bms_import_detect_importer(array $file): ?BMS_ImporterInterface
{
    foreach (bms_importers() as $importer) {
        if ($importer->canImport($file)) {
            return $importer;
        }
    }
    return null;
}

function bms_import_normalize_date(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return date('Y-m-d');
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
        return $value;
    }
    $time = strtotime($value);
    return $time ? date('Y-m-d', $time) : date('Y-m-d');
}

function bms_import_normalize_datetime(string $value): string
{
    $value = trim($value);
    $time = $value !== '' ? strtotime($value) : false;
    return $time ? date('Y-m-d H:i:s', $time) : date('Y-m-d H:i:s');
}

/**
 * The instant a source date names, as a UTC 'Y-m-d H:i:s' value, or '' when
 * it names none. A value with an offset or zone keeps it, as ISO 8601,
 * RFC 2822, and the Twitter/X archive format do. A value without one, such as
 * a date alone, is read in $zone, this site's timezone unless given. Nine to
 * eleven digits are a Unix timestamp. A date that does not exist, such as
 * February 30, names nothing.
 */
function bms_import_utc_instant(string $value, ?DateTimeZone $zone = null): string
{
    $value = trim($value);
    if ($value === '' || str_starts_with($value, '0000-00-00')) {
        return '';
    }
    if (preg_match('/^\d{9,11}$/', $value) === 1) {
        $value = '@' . $value;
    } elseif (preg_match('/\d{4}|\d{1,2}[\/.-]\d{1,2}[\/.-]\d{2}/', $value) !== 1) {
        // Relative phrases such as "now" or "next week" are not dates.
        return '';
    }
    try {
        $date = new DateTimeImmutable($value, $zone ?? bms_site_timezone());
    } catch (Throwable $e) {
        return '';
    }
    $problems = DateTimeImmutable::getLastErrors();
    if (is_array($problems) && ((int)$problems['warning_count'] > 0 || (int)$problems['error_count'] > 0)) {
        return '';
    }
    $year = (int)$date->format('Y');
    if ($year < 1970 || $year > 9999) {
        return '';
    }
    return $date->setTimezone(bms_utc_timezone())->format('Y-m-d H:i:s');
}

/**
 * The date fields of an imported item that names the UTC instant $utc: the
 * date and creation time on this site's clock, and the instant itself, which
 * a preserved-dates import stores as the publication time. Without an
 * instant, the date and creation time are read from $raw as before and there
 * is no publication time.
 *
 * @return array{date:string,created_at:string,published_at:string}
 */
function bms_import_date_fields(string $utc, string $raw = ''): array
{
    if ($utc === '') {
        return ['date' => bms_import_normalize_date($raw), 'created_at' => bms_import_normalize_datetime($raw), 'published_at' => ''];
    }
    $local = (new DateTimeImmutable($utc, bms_utc_timezone()))->setTimezone(bms_site_timezone());
    return ['date' => $local->format('Y-m-d'), 'created_at' => $local->format('Y-m-d H:i:s'), 'published_at' => $utc];
}

/** The creation time a parsed Markdown file names, or its date when it names none. */
function bms_import_markdown_created_raw(array $parsed): string
{
    $created = $parsed['stream_created_at'] ?? '';
    $created = is_scalar($created) ? trim((string)$created) : '';
    if ($created !== '') {
        return $created;
    }
    $frontMatter = is_array($parsed['front_matter'] ?? null) ? $parsed['front_matter'] : [];
    $date = $frontMatter['date'] ?? '';
    return is_scalar($date) ? trim((string)$date) : '';
}

/**
 * The publication time a parsed Markdown file names, as a UTC 'Y-m-d H:i:s'
 * value, or '' when it names none. A Bonumark document names it in UTC as
 * published_at. Without one, the file's creation time, or its date when it
 * names none, is read on this site's clock unless it names an offset. An
 * uploaded Markdown file and Markdown Folders read the same time.
 */
function bms_import_markdown_published_instant(array $parsed): string
{
    $frontMatter = is_array($parsed['front_matter'] ?? null) ? $parsed['front_matter'] : [];
    $published = $frontMatter['published_at'] ?? '';
    $publishedAt = is_scalar($published) ? bms_import_utc_instant((string)$published, bms_utc_timezone()) : '';
    return $publishedAt !== '' ? $publishedAt : bms_import_utc_instant(bms_import_markdown_created_raw($parsed));
}

function bms_import_normalize_status(string $value): string
{
    $value = strtolower(trim($value));
    if (in_array($value, ['published', 'publish', 'public', 'live'], true)) { return 'published'; }
    if (in_array($value, ['scheduled', 'schedule'], true)) { return 'scheduled'; }
    return 'draft';
}

/** @param array<string,mixed> $data */
function bms_import_normalize_content_type(string $value): string
{
    $value = strtolower(trim($value));
    return in_array($value, ['page', 'pages'], true) ? 'page' : 'stream';
}

function bms_import_make_item(array $data): BMS_ImportItem
{
    $body = str_replace(["\r\n", "\r"], "\n", (string)($data['body'] ?? ''));
    $date = bms_import_normalize_date((string)($data['date'] ?? ''));
    $meta = BMS_ImportItem::cleanMeta($data['meta'] ?? []);
    // A Bonumark export carries finished metadata. Keep it exactly instead of
    // generating titles, slugs, or SEO titles again.
    $exact = ($meta['exact'] ?? '') === '1';
    $rawCreatedAt = trim((string)($data['created_at'] ?? ''));
    $createdAt = $exact && (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $rawCreatedAt) === 1 || $rawCreatedAt === '')
        ? $rawCreatedAt
        : bms_import_normalize_datetime((string)($data['created_at'] ?? $date));
    $title = trim((string)($data['title'] ?? ''));
    $slug = trim((string)($data['slug'] ?? ''));
    $description = trim((string)($data['description'] ?? ''));
    $featuredMedia = trim((string)($data['featured_media'] ?? ''));
    $mediaGallery = bms_normalize_media_gallery($data['media_gallery'] ?? [], $featuredMedia);
    if ($mediaGallery) {
        $featuredMedia = (string)$mediaGallery[0];
    }
    $tags = bms_normalize_terms($data['tags'] ?? []);
    $status = bms_import_normalize_status((string)($data['status'] ?? 'draft'));
    $source = trim((string)($data['source'] ?? ''));
    $contentType = bms_import_normalize_content_type((string)($data['content_type'] ?? $data['post_type'] ?? 'stream'));
    $rawWarnings = $data['warnings'] ?? [];
    $warnings = is_array($rawWarnings) ? array_values(array_filter(array_map('strval', $rawWarnings))) : [];

    // Without a slug from the source, one is made from the item's title or
    // text. Text with no Latin letter or digit makes none, and every such item
    // would get the same generic slug, so it is named for its date instead.
    $slugGenerated = !$exact && ($contentType === 'page' ? bms_page_slug_needs_generation($slug) : bms_stream_slug_needs_generation($slug));
    if ($slugGenerated) {
        if ($contentType === 'page') {
            $pageTitle = $title !== '' ? $title : (bms_first_heading($body) ?: 'Untitled Page');
            if (bms_page_clean_slug_candidate($pageTitle) === '') {
                $slug = bms_page_unique_slug('page-' . $date);
            }
        } elseif (bms_stream_slug_text_candidate($body, bms_stream_media_context_from_path($featuredMedia), $title) === '') {
            $slug = bms_stream_unique_slug('post-' . $date);
        }
    }

    if ($contentType === 'page') {
        $fields = [
            'title' => $title,
            'slug' => $slug,
            'status' => $status,
            'date' => $date,
            'content_type' => 'page',
            'description' => $description,
            'featured_media' => $featuredMedia,
            'media_gallery' => $mediaGallery,
            'stream_created_at' => $createdAt,
            'seo_title' => $exact ? (string)($meta['seo_title'] ?? '') : '',
            'robots' => $exact ? (string)($meta['robots'] ?? '') : '',
            'show_in_menu' => (string)($data['show_in_menu'] ?? '0'),
            'menu_label' => (string)($data['menu_label'] ?? ''),
            'menu_order' => (string)($data['menu_order'] ?? '100'),
        ];
        $prepared = bms_page_prepare_metadata_fields($fields, $body, '');
    } else {
        $fields = [
            'title' => $title,
            'slug' => $slug,
            'status' => $status,
            'date' => $date,
            'content_type' => 'stream',
            'description' => $description,
            'category' => 'Stream',
            'tags' => $tags,
            'featured_media' => $featuredMedia,
            'media_gallery' => $mediaGallery,
            'stream_created_at' => $createdAt,
            'seo_title' => $exact ? (string)($meta['seo_title'] ?? '') : '',
            'robots' => $exact ? (string)($meta['robots'] ?? '') : '',
        ];
        $prepared = bms_stream_prepare_metadata_fields($fields, $body, '');
    }
    $itemTitle = $exact && $title !== '' ? $title : (string)$prepared['title'];
    $itemSlug = $exact && bms_slugify($slug) !== '' ? $slug : (string)$prepared['slug'];

    $item = new BMS_ImportItem(
        $itemTitle,
        $itemSlug,
        $body,
        $date,
        $createdAt,
        $description,
        $status,
        $source,
        $featuredMedia,
        $contentType === 'page' ? [] : $tags,
        $warnings,
        $contentType,
        $mediaGallery,
        $meta
    );
    $item->slugGenerated = $slugGenerated;
    return $item;
}

/**
 * $slug, or the first of $slug-2, $slug-3, ... that is neither taken by an
 * earlier item of the import nor used by content on this site. A Page slug
 * must also differ from every Stream Post slug. $taken lists the earlier
 * items' slugs, or answers for one slug whether an earlier item has it.
 *
 * @param array<string,true>|Closure(string):bool $taken
 */
function bms_import_unique_generated_slug(string $slug, string $contentType, array|Closure $taken): string
{
    $isTaken = $taken instanceof Closure ? $taken : static fn(string $candidate): bool => isset($taken[$candidate]);
    if (!$isTaken($slug)) {
        return $slug;
    }
    for ($counter = 2; ; $counter++) {
        $candidate = $slug . '-' . $counter;
        if ($isTaken($candidate)) {
            continue;
        }
        $used = $contentType === 'page'
            ? bms_database_slug_exists($candidate, '', 'page') || bms_database_slug_exists($candidate, '', 'stream')
            : bms_database_slug_exists($candidate, '', 'stream');
        if (!$used) {
            return $candidate;
        }
    }
}


function bms_import_preview_is_bonumark_export(array $preview): bool
{
    return hash_equals((new BMS_BonumarkExportImporter())->label(), (string)($preview['importer'] ?? ''));
}

/**
 * The import options preselected for a preview. A Bonumark export keeps its
 * detected status and dates; every other format imports as drafts. Sending
 * the imported posts to ActivityPub followers is off for every format.
 * Choices the owner made for an earlier step of the same preview are kept,
 * and the owner can change any option before importing.
 *
 * @return array{target_status:string,preserve_dates:bool,federate:bool}
 */
function bms_import_default_options(array $preview): array
{
    $progress = is_array($preview['progress'] ?? null) ? $preview['progress'] : [];
    $formatDefault = bms_import_preview_is_bonumark_export($preview) ? 'original' : 'draft';
    $status = (string)($progress['last_target_status'] ?? $formatDefault);
    return [
        'target_status' => in_array($status, ['draft', 'published', 'original'], true) ? $status : $formatDefault,
        'preserve_dates' => !isset($progress['last_preserve_dates']) || (int)$progress['last_preserve_dates'] === 1,
        'federate' => (int)($progress['last_federate'] ?? 0) === 1,
    ];
}

/**
 * Work that runs for an import preview before its first item: restore the
 * media library a Bonumark export carries and keep Local Places references
 * safe. The result is stored with the preview, so later steps reuse it
 * instead of repeating the work.
 *
 * A large media library is restored over several requests: with $deadline
 * (a microtime), the restore stops once it passes and 'prepared' stays false;
 * the next call continues with the next file. The media choice made when the
 * restore started is kept until it finishes.
 *
 * @return array<string,mixed>
 */
function bms_import_prepare_restore(array $preview, string $mediaPolicy, ?float $deadline = null): array
{
    $restore = is_array($preview['restore'] ?? null) ? $preview['restore'] : [];
    if (!empty($restore['prepared'])) {
        return $restore;
    }

    if (!isset($restore['media_next'])) {
        $restore = [
            'prepared' => false,
            'media_policy' => $mediaPolicy,
            'media_next' => 0,
            'media_total' => 0,
            'media_removed' => 0,
            'place_map' => [],
            'media_restored' => 0,
            'media_reused' => 0,
            'media_missing' => 0,
            'media_failed' => 0,
            'media_warnings' => [],
        ];
    }
    $mediaPolicy = (string)($restore['media_policy'] ?? $mediaPolicy);
    $previewId = (int)($preview['id'] ?? 0);
    $total = (int)($preview['media_count'] ?? 0);
    $restore['media_total'] = $total;
    if ($total > 0 && (int)$restore['media_next'] < $total) {
        if ($mediaPolicy === 'skip') {
            // Every file is left out, and references to them are removed.
            bms_db()->prepare('UPDATE ' . bms_table('import_preview_media') . " SET status = 'removed', restored_path = NULL WHERE preview_id = ?")->execute([$previewId]);
            $restore['media_removed'] = $total;
            $restore['media_next'] = $total;
        } else {
            $restore = bms_import_restore_media_library_step($preview, $restore, $deadline);
        }
    }
    if ((int)$restore['media_next'] < $total) {
        return $restore;
    }

    $references = [];
    foreach (is_array($preview['details']['place_references'] ?? null) ? $preview['details']['place_references'] : [] as $placeId => $snapshot) {
        if ((int)$placeId > 0 && is_array($snapshot)) {
            $references[(int)$placeId] = ['name' => (string)($snapshot['name'] ?? ''), 'locality' => (string)($snapshot['locality'] ?? '')];
        }
    }
    foreach (bms_portability_prepare_place_references($references) as $from => $to) {
        $restore['place_map'][(string)$from] = (int)$to;
    }

    $restore['prepared'] = true;
    return $restore;
}

/**
 * Remove Markdown links and images that point at any of the given media
 * paths. An image inside a link is removed as any image is, and the link
 * stays; a link that is removed keeps the images in its label
 * (bms_markdown_rewrite_references()).
 */
function bms_import_remove_media_references(string $body, array $paths): string
{
    if ($body === '' || $paths === []) {
        return $body;
    }
    $paths = array_fill_keys($paths, true);
    $body = bms_markdown_rewrite_references($body, static function (array $reference) use ($paths): ?string {
        $path = bms_portability_media_path_from_url($reference['url']);
        if ($path === '' || !isset($paths[$path])) {
            return null;
        }
        return $reference['image'] ? '' : implode(' ', $reference['images']);
    });
    return trim(preg_replace('/\n{3,}/', "\n\n", $body) ?? $body);
}

/**
 * What an import writes for every item, and what its items share in one
 * request: the owner's choices, the media library restore, and the media
 * already copied in this request.
 *
 * @param array<string,mixed> $restore the result of bms_import_prepare_restore()
 * @param list<string> $instants the publication times of the items, as UTC values
 * @return array<string,mixed>
 */
function bms_import_commit_context(string $targetStatus, bool $preserveDates, string $duplicatePolicy, string $mediaPolicy = 'remote', array $restore = [], bool $federate = false, array $instants = [], int $previewId = 0): array
{
    // Publication times are restored as exact instants. Let this site read
    // them as UTC first; see bms_portability_prepare_publication_cutover().
    $cutover = '';
    $instants = array_values(array_filter(array_map('strval', $instants), static fn(string $instant): bool => $instant !== ''));
    if ($preserveDates && $instants !== []) {
        $cutover = bms_portability_prepare_publication_cutover($instants);
    }
    return [
        'target_status' => in_array($targetStatus, ['draft', 'published', 'scheduled', 'original'], true) ? $targetStatus : 'draft',
        'preserve_dates' => $preserveDates,
        'duplicate_policy' => in_array($duplicatePolicy, ['skip', 'rename'], true) ? $duplicatePolicy : 'skip',
        'media_policy' => in_array($mediaPolicy, ['remote', 'import', 'skip'], true) ? $mediaPolicy : 'remote',
        'federate' => $federate,
        'cutover' => $cutover,
        'preview_id' => $previewId,
        'media_map' => is_array($restore['media_map'] ?? null) ? array_map('strval', $restore['media_map']) : [],
        'media_removed' => is_array($restore['media_removed'] ?? null) ? array_values(array_map('strval', $restore['media_removed'])) : [],
        'place_map' => is_array($restore['place_map'] ?? null) ? $restore['place_map'] : [],
        'media_cache' => [],
        'author_id' => bms_current_user_id(),
    ];
}

/** An empty import summary, as each import step returns it. */
function bms_import_empty_summary(): array
{
    return ['imported' => 0, 'skipped' => 0, 'failed' => 0, 'published' => 0, 'drafted' => 0, 'media_imported' => 0, 'media_removed' => 0, 'media_failed' => 0, 'pinned' => 0, 'scheduled_as_draft' => [], 'protected_as_draft' => [], 'not_public_as_draft' => [], 'times_approximate' => 0, 'details' => [], 'failures' => []];
}

/** Add one item's summary to the summary of its step. */
function bms_import_merge_summary(array $summary, array $item): array
{
    foreach ($item as $key => $value) {
        if (is_int($value)) {
            $summary[$key] = (int)($summary[$key] ?? 0) + $value;
        } elseif (is_array($value)) {
            $summary[$key] = array_merge(is_array($summary[$key] ?? null) ? $summary[$key] : [], $value);
        }
    }
    return $summary;
}

/**
 * Where the media library restore put the files an item uses: restored
 * files by their exported path, and the paths left out, as chosen.
 *
 * @return array{map:array<string,string>,removed:list<string>}
 */
function bms_import_item_media_changes(array $context, string $body, array $gallery): array
{
    $previewId = (int)($context['preview_id'] ?? 0);
    if ($previewId < 1) {
        return ['map' => $context['media_map'], 'removed' => $context['media_removed']];
    }
    $paths = array_keys(bms_portability_referenced_media($body, $gallery));
    if ($paths === []) {
        return ['map' => [], 'removed' => []];
    }
    $map = [];
    $removed = [];
    foreach (array_chunk($paths, 200) as $chunk) {
        $statement = bms_db()->prepare('SELECT public_path, status, restored_path FROM ' . bms_table('import_preview_media') . ' WHERE preview_id = ? AND public_path IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')');
        $statement->execute(array_merge([$previewId], $chunk));
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ((string)$row['status'] === 'removed') {
                $removed[] = (string)$row['public_path'];
            } elseif ((string)($row['restored_path'] ?? '') !== '') {
                $map[(string)$row['public_path']] = (string)$row['restored_path'];
            }
        }
    }
    return ['map' => $map, 'removed' => $removed];
}

/**
 * Write one prepared item. Stream Posts this import publishes reach
 * ActivityPub followers only when the context's federate choice is true:
 * see bms_publication_import(). Without it, no Create, Update, or Delete is
 * recorded for them now or when they are later edited, unpublished,
 * republished, or trashed. Imported drafts and scheduled posts federate
 * when they are published, as native posts do.
 *
 * An item with a password in its source, such as a password-protected
 * WordPress post, is always written as a draft: Bonumark has no post
 * passwords, so publishing it would show it to everyone. So is an item its
 * source does not show to everyone, such as a private, draft, pending, or
 * scheduled WordPress post, whatever the target status asks for.
 *
 * Returns what happened, 'imported' or 'skipped' with the post written and a
 * note, and adds to $summary. Throws when the item cannot be written; the
 * caller rolls back what it wrote.
 *
 * @return array{status:string,post_id:int,message:string}
 */
function bms_import_commit_item(BMS_ImportItem $item, array &$context, array &$summary): array
{
    $targetStatus = (string)$context['target_status'];
    $preserveDates = (bool)$context['preserve_dates'];
    $duplicatePolicy = (string)$context['duplicate_policy'];
    $mediaPolicy = (string)$context['media_policy'];
    $exact = $item->metaValue('exact') === '1';
    $contentType = bms_import_normalize_content_type($item->contentType);
    $label = $item->title !== '' ? $item->title : $item->slug;
    $status = $targetStatus === 'original' ? bms_import_normalize_status($item->status) : $targetStatus;
    if ($item->metaValue('password_protected') === '1') {
        if ($status !== 'draft') {
            $summary['protected_as_draft'][] = $label;
        }
        $status = 'draft';
    } elseif ($item->metaValue('source_not_public') === '1') {
        if ($status !== 'draft') {
            $summary['not_public_as_draft'][] = $label;
        }
        $status = 'draft';
    }
    $scheduledAt = '';
    if ($status === 'scheduled' && $contentType === 'stream') {
        // A scheduled post needs a time still ahead. Without one it
        // would never publish, or publish at once, so it waits as a draft.
        $scheduledAt = bms_portability_utc_from_value($item->metaValue('scheduled_at'));
        $due = $scheduledAt !== '' ? (new DateTimeImmutable($scheduledAt, bms_utc_timezone()))->getTimestamp() : 0;
        if ($scheduledAt === '' || $due <= time()) {
            $summary['scheduled_as_draft'][] = $label;
            $summary['details'][] = 'Imported “' . $label . '” as a draft because its scheduled time ' . ($scheduledAt === '' ? 'is missing.' : 'has already passed.');
            $status = 'draft';
            $scheduledAt = '';
        }
    }
    $section = $status === 'published' ? 'published' : ($status === 'scheduled' ? 'scheduled' : 'drafts');
    if ($contentType === 'page' && $section === 'scheduled') {
        $section = 'drafts';
        $status = 'draft';
    }
    $databaseSection = $contentType === 'page' ? 'pages/' . $section : $section;
    $date = $preserveDates ? bms_import_normalize_date($item->date) : date('Y-m-d');
    $createdAt = date('Y-m-d H:i:s');
    if ($preserveDates) {
        $createdAt = $exact && (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $item->createdAt) === 1 || $item->createdAt === '')
            ? $item->createdAt
            : bms_import_normalize_datetime($item->createdAt);
    }
    $slug = $contentType === 'page' ? bms_page_clean_slug_candidate($item->slug) : bms_slugify($item->slug);
    if ($slug === '') {
        $slug = $contentType === 'page'
            ? bms_page_unique_slug($item->title !== '' ? $item->title : 'Imported Page')
            : bms_stream_unique_slug(bms_stream_slug_base($item->body, $createdAt, bms_stream_media_context_from_path($item->featuredMedia)));
    }

    $duplicateExists = bms_find_database_content_by_slug_status($slug, 'published', $contentType) || bms_find_database_content_by_slug_status($slug, 'draft', $contentType) || bms_find_database_content_by_slug_status($slug, 'scheduled', $contentType);
    if (!$duplicateExists) {
        // A file waiting in a Markdown Folders folder holds the slug too:
        // its import replaces a post with the same slug and status.
        if ($contentType === 'page') {
            $publishedPath = bms_content_path('pages/published/' . $slug . '.md');
            $draftPath = bms_content_path('pages/drafts/' . $slug . '.md');
        } else {
            $publishedPath = bms_content_path('published/' . $slug . '.md');
            $draftPath = bms_content_path('drafts/' . $slug . '.md');
        }
        $duplicateExists = is_file($publishedPath) || is_file($draftPath);
    }
    if ($duplicateExists) {
        if ($duplicatePolicy === 'skip') {
            $summary['skipped']++;
            $summary['details'][] = 'Skipped duplicate slug: ' . $slug;
            return ['status' => 'skipped', 'post_id' => 0, 'message' => 'Skipped: a post with the slug ' . $slug . ' already exists.'];
        }
        $slug = $contentType === 'page' ? bms_page_unique_slug($slug) : bms_stream_unique_slug($slug);
        if (strlen($slug) > 190) {
            throw new RuntimeException('Renaming its duplicate slug would make the slug longer than the 190 characters Bonumark Stream stores.');
        }
    }

    $body = $item->body;
    $featuredMedia = $item->featuredMedia;
    $mediaGallery = bms_normalize_media_gallery($item->mediaGallery, $featuredMedia);
    if ($mediaGallery) {
        $featuredMedia = (string)$mediaGallery[0];
    }

    if ($exact) {
        // A Bonumark export restores its own media library. Its posts keep
        // their bodies; only references to restored or removed library
        // files change. Remote images stay remote unless media is skipped.
        $changes = bms_import_item_media_changes($context, $body, $mediaGallery);
        if ($changes['removed'] !== []) {
            $body = bms_import_remove_media_references($body, $changes['removed']);
            $removedLookup = array_fill_keys($changes['removed'], true);
            $mediaGallery = array_values(array_filter($mediaGallery, static fn($media): bool => !isset($removedLookup[bms_portability_media_path_from_url((string)$media)])));
        }
        $body = bms_portability_rewrite_media_references($body, $changes['map']);
        $mediaGallery = array_map(static fn($media): string => bms_portability_rewrite_media_value((string)$media, $changes['map']), $mediaGallery);
    }

    $hasStagedMedia = count(bms_import_extract_staged_media_urls($body)) > 0;
    if (($mediaPolicy !== 'remote' && (!$exact || $mediaPolicy === 'skip')) || $hasStagedMedia) {
        $mediaResult = bms_import_apply_media_policy_to_body($body, $mediaPolicy, $context['media_cache']);
        $body = $mediaResult['body'];
        $summary['media_imported'] += (int)$mediaResult['imported'];
        $summary['media_removed'] += (int)$mediaResult['removed'];
        $summary['media_failed'] += (int)$mediaResult['failed'];
        foreach ($mediaResult['warnings'] as $warning) {
            $summary['details'][] = $warning;
        }
    }

    $galleryCandidates = $mediaGallery ?: ($featuredMedia !== '' ? [$featuredMedia] : []);
    $processedGallery = [];
    foreach ($galleryCandidates as $galleryIndex => $galleryMedia) {
        $galleryMedia = trim((string)$galleryMedia);
        if ($galleryMedia === '') {
            continue;
        }
        $isStaged = bms_import_is_staged_media_url($galleryMedia);
        $isRemote = bms_import_is_remote_http_url($galleryMedia);
        $mediaNeedsProcessing = $isStaged
            || ($mediaPolicy === 'import' && $isRemote && !$exact)
            || ($mediaPolicy === 'skip' && ($isStaged || $isRemote));
        if ($mediaNeedsProcessing) {
            $mediaProbe = '![Gallery photo ' . ($galleryIndex + 1) . '](' . $galleryMedia . ')';
            $mediaResult = bms_import_apply_media_policy_to_body($mediaProbe, $mediaPolicy, $context['media_cache']);
            $summary['media_imported'] += (int)$mediaResult['imported'];
            $summary['media_removed'] += (int)$mediaResult['removed'];
            $summary['media_failed'] += (int)$mediaResult['failed'];
            foreach ($mediaResult['warnings'] as $warning) {
                $summary['details'][] = $warning;
            }
            if (preg_match('/!\[[^\]]*\]\((' . bms_markdown_address_pattern() . '|[^)\s]+)(?:\s+"[^"]*")?\)/', (string)$mediaResult['body'], $mediaMatch) === 1) {
                $mediaPath = bms_import_local_url_to_media_path((string)$mediaMatch[1]);
                $galleryMedia = $mediaPath !== '' ? $mediaPath : (string)$mediaMatch[1];
            } elseif ($mediaPolicy === 'skip') {
                $galleryMedia = '';
            }
        }
        if ($galleryMedia !== '') {
            $processedGallery[] = $galleryMedia;
        }
    }
    $mediaGallery = bms_normalize_media_gallery($processedGallery);
    $featuredMedia = $mediaGallery[0] ?? '';

    // Fields carried by the importer: SEO, link preview, location, and the
    // schedule. Importers that read none of them leave these empty.
    $carried = [
        'seo_title' => $item->metaValue('seo_title'),
        'robots' => $item->metaValue('robots'),
    ];
    foreach (bms_portability_link_preview_keys() as $key) {
        $carried[$key] = $item->metaValue($key);
    }
    foreach (bms_portability_location_keys() as $key) {
        $carried[$key] = $item->metaValue($key);
    }
    $placeId = (int)$carried['location_place_id'];
    if ($placeId > 0 && isset($context['place_map'][(string)$placeId])) {
        $carried['location_place_id'] = (string)(int)$context['place_map'][(string)$placeId];
    }
    $exportedScheduledAt = bms_portability_utc_from_value($item->metaValue('scheduled_at'));
    $publishedScheduledAt = $status === 'published' && $contentType === 'stream' && $preserveDates ? $exportedScheduledAt : '';
    $carried['scheduled_at'] = $status === 'scheduled' ? $scheduledAt : $publishedScheduledAt;

    if ($contentType === 'page') {
        $fields = array_merge([
            'title' => $item->title,
            'slug' => $slug,
            'status' => $status,
            'date' => $date,
            'content_type' => 'page',
            'description' => $item->description,
            'featured_media' => $featuredMedia,
            'media_gallery' => $mediaGallery,
            'stream_created_at' => $createdAt,
        ], $carried);
        $fields = bms_page_prepare_metadata_fields($fields, $body, '');
        $fields['slug'] = $slug;
        $fields['status'] = $status;
        $fields['date'] = $date;
    } else {
        $fields = array_merge([
            'title' => $item->title,
            'slug' => $slug,
            'status' => $status,
            'date' => $date,
            'content_type' => 'stream',
            'description' => $item->description,
            'category' => 'Stream',
            'tags' => $item->tags,
            'featured_media' => $featuredMedia,
            'media_gallery' => $mediaGallery,
            'stream_created_at' => $createdAt,
        ], $carried);
        $fields = bms_stream_prepare_metadata_fields($fields, $body, '');
        $fields['slug'] = $slug;
        $fields['status'] = $status;
        $fields['date'] = $date;
        $fields['stream_created_at'] = $createdAt;
    }
    if ($exact) {
        // Keep the exported values, empty ones included, instead of the
        // titles and descriptions the editor would generate.
        if (trim($item->title) !== '') {
            $fields['title'] = $item->title;
        }
        $fields['description'] = $item->description;
        $fields['seo_title'] = $carried['seo_title'];
    }

    $raw = bms_build_markdown_document($fields, $body);
    $page = bms_parse_markdown_string($raw);
    $page['content_type'] = $contentType;
    $page['post_type'] = $contentType;
    if ($carried['scheduled_at'] !== '') {
        $page['scheduled_at'] = $carried['scheduled_at'];
    }
    $filename = $page['slug'] . '.md';
    if (bms_find_database_content_by_slug_status((string)$page['slug'], $status, $contentType)) {
        $summary['skipped']++;
        $summary['details'][] = 'Skipped duplicate content record: ' . $filename;
        return ['status' => 'skipped', 'post_id' => 0, 'message' => 'Skipped: a post with the slug ' . $page['slug'] . ' already exists.'];
    }

    // The record is written inside the import's federation choice.
    $authorId = $context['author_id'];
    bms_publication_import((bool)$context['federate'], static function () use ($contentType, $page, $databaseSection, $filename, $authorId): void {
        if ($contentType === 'page') {
            bms_sync_page_metadata($page, $databaseSection, $filename, $authorId);
        } else {
            bms_sync_stream_metadata($page, $databaseSection, $filename, $authorId);
        }
    });

    // Columns the content record does not carry: the publication time, the
    // time a published post was scheduled for, and the pin state.
    $post = bms_find_post_by_slug_status((string)$page['slug'], $status, $contentType);
    $postId = is_array($post) ? (int)($post['id'] ?? 0) : 0;
    if ($postId < 1) {
        throw new RuntimeException('The post was not found after it was written.');
    }
    $updates = [];
    $publishedAt = $preserveDates && $status !== 'scheduled' ? bms_portability_utc_from_value($item->metaValue('published_at')) : '';
    if ($publishedAt !== '') {
        $cutover = (string)$context['cutover'];
        $storage = bms_portability_published_at_storage($publishedAt, $cutover !== '' ? $cutover : bms_portability_current_cutover());
        $updates['published_at'] = $storage['value'];
        if (!$storage['exact']) {
            $summary['times_approximate']++;
            $summary['details'][] = 'The publication time of “' . $item->title . '” could not be stored exactly on this site because of its pre-0.5.23 timestamp history.';
        }
    }
    if ($publishedScheduledAt !== '') {
        $updates['scheduled_at'] = $publishedScheduledAt;
    }
    if ($status === 'published' && $contentType === 'stream' && $item->metaValue('is_pinned') === '1') {
        $pinnedAt = $preserveDates ? bms_portability_utc_from_value($item->metaValue('pinned_at')) : '';
        $updates['is_pinned'] = 1;
        $updates['pinned_at'] = $pinnedAt !== '' ? $pinnedAt : gmdate('Y-m-d H:i:s');
        $summary['pinned']++;
    }
    if ($updates !== []) {
        $assignments = implode(', ', array_map(static fn(string $column): string => $column . ' = :' . $column, array_keys($updates)));
        $stmt = bms_db()->prepare('UPDATE ' . bms_table('posts') . ' SET ' . $assignments . ' WHERE id = :id');
        $stmt->execute($updates + ['id' => $postId]);
        bms_stream_sort_key_refresh($postId);
    }

    if ($status === 'published') {
        $summary['published']++;
    } else {
        $summary['drafted']++;
    }
    $summary['imported']++;
    $sourceSlug = bms_import_slug_key($item->slug);
    $renamed = $sourceSlug !== '' && $slug !== $sourceSlug;
    return ['status' => 'imported', 'post_id' => $postId, 'message' => $renamed ? 'Imported with the slug ' . $slug . '.' : ''];
}

/**
 * Why an item could not be written, for the owner. Bonumark's own messages
 * are shown as they are; a database error is named by what it means, never
 * by its internal detail, which the error log keeps.
 */
function bms_import_failure_reason(Throwable $e): string
{
    if ($e instanceof PDOException) {
        $message = $e->getMessage();
        $state = (string)$e->getCode();
        if (preg_match("/Data too long for column '([a-z_]+)'/i", $message, $match) === 1) {
            return 'Its ' . str_replace('_', ' ', $match[1]) . ' is longer than the database stores.';
        }
        if (str_contains($message, '1062') || str_contains($message, 'Duplicate entry')) {
            return 'Another post already uses its slug.';
        }
        if ($state === '22007' || $state === '22008' || str_contains($message, 'Incorrect datetime') || str_contains($message, 'Incorrect date')) {
            return 'One of its dates is not one the database can store.';
        }
        if (str_contains($message, 'Incorrect string value')) {
            return 'Its text has characters the database cannot store.';
        }
        if (str_contains($message, 'max_allowed_packet') || str_contains($message, 'gone away')) {
            return 'It is larger than this database server accepts in one statement. Ask your host to raise max_allowed_packet.';
        }
        return 'The database did not accept it (error ' . preg_replace('/[^A-Z0-9]/', '', $state) . ').';
    }
    return bms_admin_exception_message($e, 'It could not be written.');
}

/**
 * Forget the media an item copied before it failed: their records were
 * rolled back with the item, and a later item must not reuse them. A file
 * the item wrote straight into media/, outside a hold, is removed; a held
 * file never reached media/ and was removed with its hold.
 *
 * @param list<string> $before the media cache's keys before the item
 */
function bms_import_forget_item_media(array &$context, array $before): void
{
    $kept = array_fill_keys($before, true);
    foreach ($context['media_cache'] as $url => $localUrl) {
        if (isset($kept[$url])) {
            continue;
        }
        unset($context['media_cache'][$url]);
        $path = bms_import_local_url_to_media_path((string)$localUrl);
        if ($path !== '' && bms_portability_clean_media_path($path) !== '' && bms_media_find_by_public_path($path) === null) {
            $file = bms_public_path($path);
            if (is_file($file) && !is_link($file)) {
                @unlink($file);
            }
        }
    }
}

/**
 * Write one item of a preview, and record what happened to it, in one
 * transaction: a request stopped at any point leaves the item either
 * written and recorded or neither, so continuing never writes it twice. An
 * item that cannot be written is rolled back and recorded as failed, with
 * the reason, and the import goes on.
 *
 * @param array<string,mixed> $row a row of import_preview_items
 */
function bms_import_commit_preview_item(int $previewId, array $row, array &$context, array &$summary): void
{
    $pdo = bms_db();
    $position = (int)$row['position'];
    $label = (string)($row['label'] ?? ('Item ' . $position));
    $items = bms_table('import_preview_items');
    $record = $pdo->prepare('UPDATE ' . $items . ' SET status = ?, post_id = ?, result = ? WHERE preview_id = ? AND position = ?');
    $advance = $pdo->prepare('UPDATE ' . bms_table('import_previews') . ' SET next_position = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?');
    $fail = static function (string $reason) use ($pdo, $record, $advance, $previewId, $position, $label, &$summary): void {
        $owns = !$pdo->inTransaction();
        if ($owns) {
            $pdo->beginTransaction();
        }
        $record->execute(['failed', null, $reason, $previewId, $position]);
        $advance->execute([$position + 1, $previewId]);
        if ($owns) {
            $pdo->commit();
        }
        $summary['failed']++;
        $summary['failures'][] = ['position' => $position, 'label' => $label, 'reason' => $reason];
    };

    $problems = json_decode((string)($row['problems'] ?? ''), true);
    if (is_array($problems) && $problems !== []) {
        $fail(implode(' ', array_map('strval', $problems)));
        return;
    }
    $data = json_decode((string)($row['item_json'] ?? ''), true);
    if (!is_array($data)) {
        $fail('Its prepared copy could not be read. Create the preview again.');
        return;
    }
    $item = BMS_ImportItem::fromArray($data);
    $itemSummary = bms_import_empty_summary();
    $cacheBefore = array_keys($context['media_cache']);
    try {
        // The media files the item copies are held until it is saved, so a
        // request stopped before then leaves none in media/.
        $written = bms_media_hold(static function () use ($pdo, $items, $previewId, $position, $item, $record, $advance, &$context, &$itemSummary): bool {
            $pdo->beginTransaction();
            // The row is locked, so two requests never write the same item.
            $lock = $pdo->prepare('SELECT status FROM ' . $items . ' WHERE preview_id = ? AND position = ? FOR UPDATE');
            $lock->execute([$previewId, $position]);
            $current = $lock->fetchColumn();
            if (in_array($current, ['imported', 'skipped'], true)) {
                $pdo->commit();
                return false;
            }
            $outcome = bms_import_commit_item($item, $context, $itemSummary);
            $record->execute([$outcome['status'], $outcome['post_id'] > 0 ? $outcome['post_id'] : null, $outcome['message'], $previewId, $position]);
            $advance->execute([$position + 1, $previewId]);
            $pdo->commit();
            return true;
        });
        if ($written) {
            $summary = bms_import_merge_summary($summary, $itemSummary);
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        bms_import_forget_item_media($context, $cacheBefore);
        bms_log_admin_exception('import-item', $e);
        $fail(bms_import_failure_reason($e));
    }
}

/**
 * One step of a preview's import: write the items from position $start
 * onward, in order, until $limit items have been attempted (0 for no limit),
 * $deadline (a microtime) passes, or none are left. An item already
 * imported or skipped is never written again. At least one item is
 * attempted, so every step makes progress. Only one step of a preview runs
 * at a time.
 *
 * @param array<string,mixed> $context from bms_import_commit_context()
 * @return array{summary:array<string,mixed>,first:int,last:int,attempted:int,next:int}
 */
function bms_import_commit_step(array $preview, array $context, int $start, int $limit, float $deadline): array
{
    $previewId = (int)$preview['id'];
    $pdo = bms_db();
    $lock = $pdo->quote(bms_import_preview_lock_name($preview));
    if ((int)$pdo->query('SELECT GET_LOCK(' . $lock . ', 0)')->fetchColumn() !== 1) {
        throw new RuntimeException('This import is already running in another window or tab. Wait for it to finish, then reload this page.');
    }
    $summary = bms_import_empty_summary();
    $attempted = 0;
    $first = 0;
    $last = $start - 1;
    $cursor = max(1, $start);
    try {
        $select = $pdo->prepare('SELECT position, label, item_json, problems, status FROM ' . bms_table('import_preview_items') . ' WHERE preview_id = ? AND position >= ? ORDER BY position LIMIT 50');
        while (true) {
            $select->execute([$previewId, $cursor]);
            $rows = $select->fetchAll(PDO::FETCH_ASSOC);
            if ($rows === []) {
                break;
            }
            foreach ($rows as $row) {
                if (($limit > 0 && $attempted >= $limit) || ($attempted > 0 && microtime(true) >= $deadline)) {
                    break 2;
                }
                $cursor = (int)$row['position'] + 1;
                if (in_array($row['status'], ['imported', 'skipped'], true)) {
                    continue;
                }
                $attempted++;
                $first = $first ?: (int)$row['position'];
                $last = (int)$row['position'];
                bms_import_commit_preview_item($previewId, $row, $context, $summary);
            }
        }
        // Items passed over because they were done before count as processed.
        $pdo->prepare('UPDATE ' . bms_table('import_previews') . ' SET next_position = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$cursor, $previewId]);
    } finally {
        $pdo->query('SELECT RELEASE_LOCK(' . $lock . ')')->fetchAll();
    }
    return ['summary' => $summary, 'first' => $first, 'last' => $last, 'attempted' => $attempted, 'next' => $cursor];
}
