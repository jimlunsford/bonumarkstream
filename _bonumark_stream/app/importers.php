<?php
require_once __DIR__ . '/renderer.php';
require_once __DIR__ . '/pages.php';
require_once __DIR__ . '/import-media.php';
require_once __DIR__ . '/portability.php';
require_once __DIR__ . '/importers/ImportItem.php';
require_once __DIR__ . '/importers/ImportResult.php';
require_once __DIR__ . '/importers/ImporterInterface.php';
require_once __DIR__ . '/importers/MarkdownImporter.php';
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
 * The largest file Import reads in one piece. It applies to every format
 * except a Bonumark export, whose media Import reads from the archive one
 * file at a time.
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
 * memory, and return its staged name.
 */
function bms_import_extract_archive_entry(ZipArchive $zip, string $entry, string $token, int $maxBytes): string
{
    $entry = ltrim(str_replace('\\', '/', $entry), '/');
    if ($entry === '' || !str_starts_with($entry, 'media/') || str_contains($entry, "\0") || preg_match('#(^|/)\.\.(/|$)#', $entry) === 1) {
        throw new RuntimeException('The export names a media file outside its media folder.');
    }
    $stat = $zip->statName($entry);
    $size = is_array($stat) ? (int)($stat['size'] ?? 0) : -1;
    if ($size < 1 || $size > $maxBytes) {
        throw new RuntimeException('The export does not include a readable copy of ' . basename($entry) . '.');
    }
    $staged = substr(sha1($entry), 0, 12) . '-' . preg_replace('/[^a-z0-9._-]/i', '-', basename($entry));
    $destination = bms_import_staging_path($token, $staged);
    $directory = dirname($destination);
    if (!is_dir($directory) && !mkdir($directory, 0755, true)) {
        throw new RuntimeException('Could not create the private import staging folder.');
    }
    $input = $zip->getStream($entry);
    $output = $input ? fopen($destination, 'wb') : false;
    if (!$input || !$output) {
        if ($input) {
            fclose($input);
        }
        throw new RuntimeException('Could not read ' . basename($entry) . ' from the export.');
    }
    try {
        $copied = stream_copy_to_stream($input, $output, $maxBytes + 1);
    } finally {
        fclose($input);
        fclose($output);
    }
    if ($copied !== $size) {
        @unlink($destination);
        throw new RuntimeException('Could not read ' . basename($entry) . ' from the export.');
    }
    @chmod($destination, 0600);
    return $staged;
}

/**
 * Restore one media library file from the export: it and its derivatives are
 * copied into staging, restored, and removed from staging again.
 *
 * @return array{status:string,path:string,message:string}
 */
function bms_import_restore_archived_media_item(array $item, ?ZipArchive $zip, string $token): array
{
    $staged = [];
    try {
        $limit = bms_current_media_upload_limit_bytes();
        $entry = (string)($item['entry'] ?? '');
        if ($zip !== null && $entry !== '') {
            $item['staged'] = $staged[] = bms_import_extract_archive_entry($zip, $entry, $token, $limit);
            $variants = [];
            foreach ((array)($item['variants'] ?? []) as $variant) {
                if (!is_array($variant)) {
                    continue;
                }
                $variantEntry = (string)($variant['entry'] ?? '');
                if ($variantEntry !== '') {
                    try {
                        $variant['staged'] = $staged[] = bms_import_extract_archive_entry($zip, $variantEntry, $token, $limit);
                    } catch (Throwable $e) {
                        // A derivative that cannot be read is left out; Media → Regenerate can create it again.
                        continue;
                    }
                }
                $variants[] = $variant;
            }
            $item['variants'] = $variants;
        }
        return bms_portability_restore_media_item($item, $token);
    } finally {
        foreach ($staged as $name) {
            @unlink(bms_import_staging_path($token, $name));
        }
    }
}

/**
 * Restore the media library of a Bonumark export, starting with the item at
 * $restore['media_next'], until every item is done or $deadline (a
 * microtime) passes. Files return to their exported paths; the map lists each
 * restored file by its exported path. Each file is read from the export one
 * at a time, so memory use does not grow with the size of the export.
 * Restoring an item again is safe: a file already in place with the same
 * bytes keeps its record.
 *
 * @param array<string,mixed> $restore
 * @return array<string,mixed> $restore with its media counts and next item updated
 */
function bms_import_restore_media_library_step(array $library, array $restore, ?float $deadline = null): array
{
    $token = (string)($library['token'] ?? '');
    $items = array_values(is_array($library['items'] ?? null) ? $library['items'] : []);
    $zip = bms_import_open_media_archive($library);
    try {
        for ($index = max(0, (int)($restore['media_next'] ?? 0)); $index < count($items); $index++) {
            $item = $items[$index];
            if (is_array($item)) {
                $original = bms_portability_clean_media_path((string)($item['public_path'] ?? ''));
                try {
                    $result = bms_import_restore_archived_media_item($item, $zip, $token);
                } catch (Throwable $e) {
                    $result = ['status' => 'failed', 'path' => '', 'message' => 'Could not restore media ' . basename($original) . ': ' . $e->getMessage()];
                }
                $key = 'media_' . $result['status'];
                $restore[$key] = (int)($restore[$key] ?? 0) + 1;
                $warnings = is_array($restore['media_warnings'] ?? null) ? $restore['media_warnings'] : [];
                if ($result['path'] !== '' && $original !== '') {
                    $restore['media_map'][$original] = $result['path'];
                    if ($result['path'] !== $original) {
                        $warnings[] = 'Restored media ' . basename($original) . ' as ' . basename($result['path']) . ' because a different file already uses its name.';
                    }
                }
                if ($result['message'] !== '') {
                    $warnings[] = $result['message'];
                }
                $restore['media_warnings'] = array_slice($warnings, 0, 50);
            }
            $restore['media_next'] = $index + 1;
            if ($deadline !== null && microtime(true) >= $deadline) {
                break;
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
        $prepared = function_exists('bms_page_prepare_metadata_fields') ? bms_page_prepare_metadata_fields($fields, $body, '') : bms_stream_prepare_metadata_fields($fields, $body, '');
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
 * $slug, or the first of $slug-2, $slug-3, ... that is neither in $taken nor
 * used by content on this site. A Page slug must also differ from every
 * Stream Post slug.
 *
 * @param array<string,true> $taken
 */
function bms_import_unique_generated_slug(string $slug, string $contentType, array $taken): string
{
    if (!isset($taken[$slug])) {
        return $slug;
    }
    for ($counter = 2; ; $counter++) {
        $candidate = $slug . '-' . $counter;
        if (isset($taken[$candidate])) {
            continue;
        }
        $used = function_exists('bms_database_slug_exists')
            && ($contentType === 'page'
                ? bms_database_slug_exists($candidate, '', 'page') || bms_database_slug_exists($candidate, '', 'stream')
                : bms_database_slug_exists($candidate, '', 'stream'));
        if (!$used) {
            return $candidate;
        }
    }
}

function bms_import_preview_session_key(): string
{
    return 'bms_import_preview';
}

function bms_import_preview_storage_root(): string
{
    return bms_import_staging_root('') . '/previews';
}

function bms_import_preview_storage_path(string $token): string
{
    $token = preg_replace('/[^a-f0-9]/i', '', $token) ?? '';
    return bms_import_preview_storage_root() . '/' . $token . '.json';
}

function bms_import_delete_preview_file(?array $preview): void
{
    if (!is_array($preview)) {
        return;
    }
    $path = (string)($preview['preview_file'] ?? '');
    if ($path === '') {
        $token = (string)($preview['token'] ?? '');
        $path = $token !== '' ? bms_import_preview_storage_path($token) : '';
    }
    if ($path !== '' && is_file($path)) {
        @unlink($path);
    }
}

function bms_import_store_preview(BMS_ImportResult $result, string $filename): string
{
    $existingPreview = bms_import_get_preview();
    foreach (bms_import_extract_staging_tokens_from_preview($existingPreview) as $oldToken) {
        bms_import_cleanup_staging_token($oldToken);
    }
    bms_import_delete_preview_file($existingPreview);

    $token = bin2hex(random_bytes(16));
    $items = array_map(static fn(BMS_ImportItem $item): array => $item->toArray(), $result->items);
    $payload = [
        'token' => $token,
        'filename' => $filename,
        'importer' => $result->importerName,
        'created_at' => time(),
        'items' => $items,
        'warnings' => $result->warnings,
        'errors' => $result->errors,
        'media_library' => $result->mediaLibrary,
    ];

    $storageRoot = bms_import_preview_storage_root();
    if (!is_dir($storageRoot) && !mkdir($storageRoot, 0755, true)) {
        throw new RuntimeException('Could not create the private import preview staging folder.');
    }
    $previewFile = bms_import_preview_storage_path($token);
    $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($encoded) || file_put_contents($previewFile, $encoded) === false) {
        throw new RuntimeException('Could not write the private import preview file.');
    }
    @chmod($previewFile, 0600);

    $_SESSION[bms_import_preview_session_key()] = [
        'token' => $token,
        'filename' => $filename,
        'importer' => $result->importerName,
        'created_at' => time(),
        'preview_file' => $previewFile,
        'item_count' => count($items),
        'warning_count' => count($result->warnings),
        'error_count' => count($result->errors),
    ];
    return $token;
}

/** @return array<string,mixed>|null */
function bms_import_get_preview(): ?array
{
    $preview = $_SESSION[bms_import_preview_session_key()] ?? null;
    if (!is_array($preview)) {
        return null;
    }
    if ((int)($preview['created_at'] ?? 0) < time() - 3600) {
        $loaded = bms_import_load_preview_payload($preview);
        foreach (bms_import_extract_staging_tokens_from_preview($loaded) as $token) {
            bms_import_cleanup_staging_token($token);
        }
        bms_import_delete_preview_file($preview);
        unset($_SESSION[bms_import_preview_session_key()]);
        return null;
    }
    return bms_import_load_preview_payload($preview);
}

/** @return array<string,mixed>|null */
function bms_import_load_preview_payload(array $preview): ?array
{
    $file = (string)($preview['preview_file'] ?? '');
    if ($file !== '' && is_file($file)) {
        $raw = file_get_contents($file);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($decoded)) {
            $decoded['preview_file'] = $file;
            return $decoded;
        }
    }
    if (isset($preview['items']) && is_array($preview['items'])) {
        return $preview;
    }
    return null;
}

function bms_import_save_preview_payload(array $preview): void
{
    $token = (string)($preview['token'] ?? '');
    $file = (string)($preview['preview_file'] ?? '');
    if ($file === '' && $token !== '') {
        $file = bms_import_preview_storage_path($token);
    }
    if ($token === '' || $file === '') {
        throw new RuntimeException('Import preview could not be updated because the preview token was missing.');
    }

    $payload = $preview;
    unset($payload['preview_file']);
    $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($encoded) || file_put_contents($file, $encoded) === false) {
        throw new RuntimeException('Import preview progress could not be saved.');
    }
    @chmod($file, 0600);

    if (isset($_SESSION[bms_import_preview_session_key()]) && is_array($_SESSION[bms_import_preview_session_key()])) {
        // A preview in use stays available for another hour.
        $_SESSION[bms_import_preview_session_key()]['created_at'] = time();
        $_SESSION[bms_import_preview_session_key()]['preview_file'] = $file;
        $_SESSION[bms_import_preview_session_key()]['item_count'] = is_array($preview['items'] ?? null) ? count($preview['items']) : 0;
        $_SESSION[bms_import_preview_session_key()]['warning_count'] = is_array($preview['warnings'] ?? null) ? count($preview['warnings']) : 0;
        $_SESSION[bms_import_preview_session_key()]['error_count'] = is_array($preview['errors'] ?? null) ? count($preview['errors']) : 0;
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
 * Choices the owner made for an earlier batch of the same preview are kept,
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

function bms_import_update_preview_progress(array $preview, array $progress): void
{
    $existing = is_array($preview['progress'] ?? null) ? $preview['progress'] : [];
    $preview['progress'] = array_merge($existing, $progress);
    bms_import_save_preview_payload($preview);
}

function bms_import_clear_preview(): void
{
    $sessionPreview = $_SESSION[bms_import_preview_session_key()] ?? null;
    $preview = bms_import_get_preview();
    foreach (bms_import_extract_staging_tokens_from_preview($preview) as $token) {
        bms_import_cleanup_staging_token($token);
    }
    if (is_array($sessionPreview)) {
        bms_import_delete_preview_file($sessionPreview);
    } else {
        bms_import_delete_preview_file($preview);
    }
    unset($_SESSION[bms_import_preview_session_key()]);
}

/**
 * @param list<array<string,mixed>> $items
 * @return list<array<string,mixed>>
 */
function bms_import_select_items(array $items, int $start, int $limit): array
{
    $start = max(1, $start);
    $offset = $start - 1;
    if ($limit > 0) {
        return array_slice($items, $offset, $limit);
    }
    return array_slice($items, $offset);
}

/**
 * Work that runs for an import preview before its first batch: restore the
 * media library a Bonumark export carries and keep Local Places references
 * safe. The result is stored with the preview, so later batches reuse it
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
            'media_map' => [],
            'media_removed' => [],
            'place_map' => [],
            'media_restored' => 0,
            'media_reused' => 0,
            'media_missing' => 0,
            'media_failed' => 0,
            'media_warnings' => [],
        ];
    }
    $mediaPolicy = (string)($restore['media_policy'] ?? $mediaPolicy);

    $library = is_array($preview['media_library'] ?? null) ? $preview['media_library'] : [];
    $libraryItems = array_values(is_array($library['items'] ?? null) ? $library['items'] : []);
    $restore['media_total'] = count($libraryItems);
    if ($libraryItems !== [] && (int)$restore['media_next'] < count($libraryItems)) {
        if ($mediaPolicy === 'skip') {
            foreach ($libraryItems as $libraryItem) {
                $path = is_array($libraryItem) ? bms_portability_clean_media_path((string)($libraryItem['public_path'] ?? '')) : '';
                if ($path !== '') {
                    $restore['media_removed'][] = $path;
                }
            }
            $restore['media_next'] = count($libraryItems);
        } else {
            $restore = bms_import_restore_media_library_step($library, $restore, $deadline);
        }
    }
    if ((int)$restore['media_next'] < count($libraryItems)) {
        return $restore;
    }

    $references = [];
    foreach (is_array($preview['items'] ?? null) ? $preview['items'] : [] as $rawItem) {
        if (!is_array($rawItem)) {
            continue;
        }
        $meta = BMS_ImportItem::cleanMeta($rawItem['meta'] ?? []);
        $placeId = (int)($meta['location_place_id'] ?? 0);
        if (($meta['exact'] ?? '') === '1' && $placeId > 0 && !isset($references[$placeId])) {
            $references[$placeId] = ['name' => (string)($meta['location_name'] ?? ''), 'locality' => (string)($meta['location_locality'] ?? '')];
        }
    }
    foreach (bms_portability_prepare_place_references($references) as $from => $to) {
        $restore['place_map'][(string)$from] = (int)$to;
    }

    $restore['prepared'] = true;
    return $restore;
}

/** Remove Markdown links and images that point at any of the given media paths. */
function bms_import_remove_media_references(string $body, array $paths): string
{
    if ($body === '' || $paths === []) {
        return $body;
    }
    $paths = array_fill_keys($paths, true);
    $body = preg_replace_callback('/!?\[[^\]]*\]\(([^)\s]+)(?:\s+"[^"]*")?\)/', static function (array $match) use ($paths): string {
        $path = bms_portability_media_path_from_url((string)$match[1]);
        return $path !== '' && isset($paths[$path]) ? '' : (string)$match[0];
    }, $body) ?? $body;
    return trim(preg_replace('/\n{3,}/', "\n\n", $body) ?? $body);
}

/**
 * Stream Posts this import publishes reach ActivityPub followers only when
 * $federate is true: see bms_publication_import(). Without it, no Create,
 * Update, or Delete is recorded for them now or when they are later edited,
 * unpublished, republished, or trashed. Imported drafts and scheduled posts
 * federate when they are published, as native posts do.
 *
 * @param list<array<string,mixed>> $items
 * @param array<string,mixed> $restore the result of bms_import_prepare_restore()
 * An item with a password in its source, such as a password-protected
 * WordPress post, is always written as a draft: Bonumark has no post
 * passwords, so publishing it would show it to everyone. So is an item its
 * source does not show to everyone, such as a private, draft, pending, or
 * scheduled WordPress post, whatever $targetStatus asks for.
 *
 * @return array{imported:int,skipped:int,published:int,drafted:int,media_imported:int,media_removed:int,media_failed:int,pinned:int,scheduled_as_draft:list<string>,protected_as_draft:list<string>,not_public_as_draft:list<string>,times_approximate:int,details:list<string>}
 */
function bms_import_commit_items(array $items, string $targetStatus, bool $preserveDates, string $duplicatePolicy, string $mediaPolicy = 'remote', array $restore = [], bool $federate = false): array
{
    $targetStatus = in_array($targetStatus, ['draft', 'published', 'scheduled', 'original'], true) ? $targetStatus : 'draft';
    $duplicatePolicy = in_array($duplicatePolicy, ['skip', 'rename'], true) ? $duplicatePolicy : 'skip';
    $mediaPolicy = in_array($mediaPolicy, ['remote', 'import', 'skip'], true) ? $mediaPolicy : 'remote';
    $summary = ['imported' => 0, 'skipped' => 0, 'published' => 0, 'drafted' => 0, 'media_imported' => 0, 'media_removed' => 0, 'media_failed' => 0, 'pinned' => 0, 'scheduled_as_draft' => [], 'protected_as_draft' => [], 'not_public_as_draft' => [], 'times_approximate' => 0, 'details' => []];
    $mediaCache = [];
    $authorId = function_exists('bms_current_user_id') ? bms_current_user_id() : null;
    $mediaMap = is_array($restore['media_map'] ?? null) ? array_map('strval', $restore['media_map']) : [];
    $mediaRemoved = is_array($restore['media_removed'] ?? null) ? array_values(array_map('strval', $restore['media_removed'])) : [];
    $placeMap = is_array($restore['place_map'] ?? null) ? $restore['place_map'] : [];

    // Publication times are restored as exact instants. Let this site read
    // them as UTC first; see bms_portability_prepare_publication_cutover().
    $cutover = '';
    if ($preserveDates) {
        $instants = [];
        foreach ($items as $rawItem) {
            $meta = is_array($rawItem) ? BMS_ImportItem::cleanMeta($rawItem['meta'] ?? []) : [];
            if (($meta['published_at'] ?? '') !== '') {
                $instants[] = (string)$meta['published_at'];
            }
        }
        if ($instants !== []) {
            $cutover = bms_portability_prepare_publication_cutover($instants);
        }
    }

    foreach ($items as $rawItem) {
        $item = BMS_ImportItem::fromArray($rawItem);
        $exact = $item->metaValue('exact') === '1';
        $contentType = bms_import_normalize_content_type($item->contentType);
        $status = $targetStatus === 'original' ? bms_import_normalize_status($item->status) : $targetStatus;
        if ($item->metaValue('password_protected') === '1') {
            if ($status !== 'draft') {
                $summary['protected_as_draft'][] = $item->title !== '' ? $item->title : $item->slug;
            }
            $status = 'draft';
        } elseif ($item->metaValue('source_not_public') === '1') {
            if ($status !== 'draft') {
                $summary['not_public_as_draft'][] = $item->title !== '' ? $item->title : $item->slug;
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
                $label = $item->title !== '' ? $item->title : $item->slug;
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

        $duplicateExists = function_exists('bms_find_database_content_by_slug_status')
            && (bms_find_database_content_by_slug_status($slug, 'published', $contentType) || bms_find_database_content_by_slug_status($slug, 'draft', $contentType) || bms_find_database_content_by_slug_status($slug, 'scheduled', $contentType));
        if (!$duplicateExists) {
            if ($contentType === 'page') {
                $publishedPath = bms_content_path('pages/published/' . $slug . '.md');
                $draftPath = bms_content_path('pages/drafts/' . $slug . '.md');
            } else {
                $publishedPath = bms_content_path('published/' . $slug . '.md');
                $draftPath = bms_content_path('drafts/' . $slug . '.md');
                $scheduledPath = bms_content_path('scheduled/' . $slug . '.md');
            }
            $duplicateExists = is_file($publishedPath) || is_file($draftPath) || (!empty($scheduledPath) && is_file($scheduledPath));
        }
        if ($duplicateExists) {
            if ($duplicatePolicy === 'skip') {
                $summary['skipped']++;
                $summary['details'][] = 'Skipped duplicate slug: ' . $slug;
                continue;
            }
            $slug = $contentType === 'page' ? bms_page_unique_slug($slug) : bms_stream_unique_slug($slug);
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
            if ($mediaRemoved !== []) {
                $body = bms_import_remove_media_references($body, $mediaRemoved);
                $removedLookup = array_fill_keys($mediaRemoved, true);
                $mediaGallery = array_values(array_filter($mediaGallery, static fn($media): bool => !isset($removedLookup[bms_portability_media_path_from_url((string)$media)])));
            }
            $body = bms_portability_rewrite_media_references($body, $mediaMap);
            $mediaGallery = array_map(static fn($media): string => bms_portability_rewrite_media_value((string)$media, $mediaMap), $mediaGallery);
        }

        $hasStagedMedia = function_exists('bms_import_extract_staged_media_urls') && count(bms_import_extract_staged_media_urls($body)) > 0;
        if (($mediaPolicy !== 'remote' && (!$exact || $mediaPolicy === 'skip')) || $hasStagedMedia) {
            $mediaResult = bms_import_apply_media_policy_to_body($body, $mediaPolicy, $mediaCache);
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
            $isStaged = function_exists('bms_import_is_staged_media_url') && bms_import_is_staged_media_url($galleryMedia);
            $isRemote = function_exists('bms_import_is_remote_http_url') && bms_import_is_remote_http_url($galleryMedia);
            $mediaNeedsProcessing = $isStaged
                || ($mediaPolicy === 'import' && $isRemote && !$exact)
                || ($mediaPolicy === 'skip' && ($isStaged || $isRemote));
            if ($mediaNeedsProcessing) {
                $mediaProbe = '![Gallery photo ' . ($galleryIndex + 1) . '](' . $galleryMedia . ')';
                $mediaResult = bms_import_apply_media_policy_to_body($mediaProbe, $mediaPolicy, $mediaCache);
                $summary['media_imported'] += (int)$mediaResult['imported'];
                $summary['media_removed'] += (int)$mediaResult['removed'];
                $summary['media_failed'] += (int)$mediaResult['failed'];
                foreach ($mediaResult['warnings'] as $warning) {
                    $summary['details'][] = $warning;
                }
                if (preg_match('/!\[[^\]]*\]\(([^)\s]+)(?:\s+"[^"]*")?\)/', (string)$mediaResult['body'], $mediaMatch) === 1) {
                    $mediaPath = function_exists('bms_import_local_url_to_media_path') ? bms_import_local_url_to_media_path((string)$mediaMatch[1]) : '';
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
        if ($placeId > 0 && isset($placeMap[(string)$placeId])) {
            $carried['location_place_id'] = (string)(int)$placeMap[(string)$placeId];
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
        if (function_exists('bms_find_database_content_by_slug_status') && bms_find_database_content_by_slug_status((string)$page['slug'], $status, $contentType)) {
            $summary['skipped']++;
            $summary['details'][] = 'Skipped duplicate content record: ' . $filename;
            continue;
        }

        // The record is written inside the import's federation choice.
        bms_publication_import($federate, static function () use ($contentType, $page, $databaseSection, $filename, $authorId): void {
            if ($contentType === 'page') {
                if (function_exists('bms_sync_page_metadata')) {
                    bms_sync_page_metadata($page, $databaseSection, $filename, $authorId);
                }
            } elseif (function_exists('bms_sync_stream_metadata')) {
                bms_sync_stream_metadata($page, $databaseSection, $filename, $authorId);
            }
        });

        // Columns the content record does not carry: the publication time, the
        // time a published post was scheduled for, and the pin state.
        $post = function_exists('bms_find_post_by_slug_status') ? bms_find_post_by_slug_status((string)$page['slug'], $status, $contentType) : null;
        $postId = is_array($post) ? (int)($post['id'] ?? 0) : 0;
        if ($postId > 0) {
            $updates = [];
            $publishedAt = $preserveDates && $status !== 'scheduled' ? bms_portability_utc_from_value($item->metaValue('published_at')) : '';
            if ($publishedAt !== '') {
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
        }

        if ($status === 'published') {
            $summary['published']++;
        } else {
            $summary['drafted']++;
        }
        $summary['imported']++;
    }

    return $summary;
}
