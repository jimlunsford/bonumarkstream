<?php

/**
 * Where an import comes from: an uploaded file and the upload limits, and
 * the import folder and its files. importers.php loads this file.
 */

require_once __DIR__ . '/importers.php';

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
