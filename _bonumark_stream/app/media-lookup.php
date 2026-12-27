<?php

/**
 * Finding a Media Library file from an address or a file name.
 * media.php loads this file.
 */

require_once __DIR__ . '/media.php';

/**
 * The rule names find a Media Library file by in text, set while text is
 * shown or checked:
 * - 'library', the default, for the owner's own content and imports: a
 *   file's stored name and its /media/ address, and the name a file was
 *   uploaded with when no Remote API token stored the file
 *   (media.api_token_id is empty); names as written or as their lookup key
 *   (bms_media_filename_lookup_key()). A file a token stored is found by
 *   its stored name and its /media/ address only, so a token's upload never
 *   takes over a name the owner's posts use;
 * - 'stored', for text a Commenter writes, content sent through the Remote
 *   API, and a post the Remote API created, wherever it is shown
 *   (bms_content_with_media_names()): only a file's stored name, as
 *   written, and its /media/ address;
 * - 'every', only for the Remote API's check of the names in a post it is
 *   sent (bms_api_check_media_names()): the 'library' rule, with the name
 *   every file was uploaded with, a token's files included.
 * A name is always matched whole. With $rule, sets it; returns the rule
 * that was in place.
 */
function bms_media_name_rule(?string $rule = null): string
{
    static $current = 'library';
    $previous = $current;
    if ($rule !== null) {
        $current = in_array($rule, ['stored', 'every'], true) ? $rule : 'library';
    }
    return $previous;
}

/**
 * What $callback returns, with $rule of bms_media_name_rule() in place
 * while it runs.
 */
function bms_media_with_name_rule(string $rule, callable $callback): mixed
{
    $previous = bms_media_name_rule($rule);
    try {
        return $callback();
    } finally {
        bms_media_name_rule($previous);
    }
}

/**
 * What $callback returns, with the 'stored' rule of bms_media_name_rule()
 * in place while it runs.
 */
function bms_media_with_stored_names(callable $callback): mixed
{
    return bms_media_with_name_rule('stored', $callback);
}

/**
 * What $callback returns, with each file name in it looked up in the Media
 * Library once, and at most $limit names in all: a lookup reads the whole
 * table (bms_media_find_existing_public_path_by_filename()). A name past
 * them, like one the library doesn't have, finds no file, and shows as a
 * picture that isn't there. A file named by its /media/ address needs no
 * lookup. Inside another call, $callback shares its lookups.
 */
function bms_media_with_lookup_limit(int $limit, callable $callback): mixed
{
    if (isset($GLOBALS['bms_media_lookups'])) {
        return $callback();
    }
    $GLOBALS['bms_media_lookups'] = ['left' => max(0, $limit), 'found' => []];
    try {
        return $callback();
    } finally {
        unset($GLOBALS['bms_media_lookups']);
    }
}

/**
 * True once migration 0043 has added media.api_token_id, which records the
 * Remote API token that stored a file. Only a found column is cached, so a
 * site part way through its upgrade sees the column as soon as the
 * migration adds it.
 */
function bms_media_api_token_ready(): bool
{
    static $ready = false;
    if ($ready) {
        return true;
    }
    if (!bms_is_installed() || !bms_has_database_config()) {
        return false;
    }
    try {
        $stmt = bms_db()->query('SHOW COLUMNS FROM ' . bms_table('media') . " LIKE 'api_token_id'");
        $ready = $stmt !== false && (bool)$stmt->fetch();
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_media_api_token_ready', $e, true);
        return false;
    }
    return $ready;
}

/**
 * What $render returns, made with the rule $page's images and links find
 * Media Library files by: for a post the Remote API created
 * (bms_content_is_remote_api_post()), the 'stored' rule, wherever the post
 * is shown and for as long as it exists, so a file uploaded later never
 * shows in it whatever its upload name; for any other post, the rule in
 * place.
 */
function bms_content_with_media_names(array $page, callable $render): mixed
{
    return bms_content_is_remote_api_post($page) ? bms_media_with_stored_names($render) : $render();
}

function bms_media_filename_lookup_key(string $filename): string
{
    $filename = basename(rawurldecode(str_replace('\\', '/', html_entity_decode(trim($filename), ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
    if ($filename === '') {
        return '';
    }

    $extension = strtolower((string)pathinfo($filename, PATHINFO_EXTENSION));
    $name = (string)pathinfo($filename, PATHINFO_FILENAME);
    $slug = bms_slugify($name);
    $slug = trim($slug, '-');
    if ($slug === '') {
        return '';
    }

    return $slug . ($extension !== '' ? '.' . $extension : '');
}

function bms_media_candidate_public_paths_from_url(string $url): array
{
    $url = trim(str_replace('\\', '/', html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    if ($url === '' || str_contains($url, "\0")) {
        return [];
    }

    $candidates = [];
    $path = (string)(parse_url($url, PHP_URL_PATH) ?: $url);
    $path = rawurldecode(str_replace('\\', '/', $path));
    $path = ltrim($path, '/');
    $basePath = trim(bms_base_path(), '/');
    if ($basePath !== '' && str_starts_with($path, $basePath . '/')) {
        $path = substr($path, strlen($basePath) + 1);
    }

    if (str_starts_with($path, 'media/')) {
        $candidates[] = trim($path, '/');
    }

    $position = strpos('/' . $path, '/media/');
    if ($position !== false) {
        $candidates[] = trim(substr('/' . $path, $position + 1), '/');
    }

    $basename = basename($path);
    if ($basename !== '') {
        // By the 'stored' rule, a name finds a file only as written.
        $storedRule = bms_media_name_rule() === 'stored';
        $normalized = !$storedRule ? bms_media_filename_lookup_key($basename) : '';
        if (preg_match('#(?:^|/)(\d{4})/(\d{2})/#', $path, $match) === 1) {
            $folder = $match[1] . '/' . $match[2] . '/';
            $candidates[] = 'media/' . $folder . $basename;
            if ($normalized !== '') {
                $candidates[] = 'media/' . $folder . $normalized;
            }
        }

        $candidates[] = 'media/' . (!$storedRule ? $normalized : $basename);
    }

    $safe = [];
    foreach (array_unique($candidates) as $candidate) {
        $candidate = trim(str_replace('\\', '/', $candidate), '/');
        if ($candidate === '' || $candidate === 'media' || !str_starts_with($candidate, 'media/') || str_starts_with($candidate, 'media/_generated/')) {
            continue;
        }
        if (preg_match('#(^|/)\.\.(/|$)#', $candidate) === 1 || preg_match('/[\r\n]/', $candidate) === 1) {
            continue;
        }
        $safe[] = $candidate;
    }
    return array_values(array_unique($safe));
}

/**
 * The /media/ path of the Media Library file named $filename, or ''. Only a
 * file the library records, and that exists, is found, by the names the
 * rule in place takes (bms_media_name_rule()), each matched whole: % and _
 * in a name are those characters, never a wildcard. When several files
 * match, the newest wins. Under bms_media_with_lookup_limit(), a name is
 * looked up once, and one past the limit is not.
 */
function bms_media_find_existing_public_path_by_filename(string $filename): string
{
    $filename = basename(rawurldecode(str_replace('\\', '/', html_entity_decode(trim($filename), ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
    if ($filename === '' || !bms_is_installed()) {
        return '';
    }

    $rule = bms_media_name_rule();
    if (isset($GLOBALS['bms_media_lookups'])) {
        $known = $GLOBALS['bms_media_lookups']['found'][$rule . ' ' . $filename] ?? null;
        if ($known !== null || $GLOBALS['bms_media_lookups']['left'] < 1) {
            return $known ?? '';
        }
        $GLOBALS['bms_media_lookups']['left']--;
        return $GLOBALS['bms_media_lookups']['found'][$rule . ' ' . $filename] = bms_media_look_up_filename($filename, $rule);
    }
    return bms_media_look_up_filename($filename, $rule);
}

/** The lookup of bms_media_find_existing_public_path_by_filename(), by $rule. */
function bms_media_look_up_filename(string $filename, string $rule): string
{
    $uploadNames = $rule !== 'stored';
    // By the 'library' rule, the name a file was uploaded with finds it only
    // when no Remote API token stored it. Before migration 0043 no file
    // records a token, so every file is found by it.
    $tokenFiles = $rule === 'every' || !bms_media_api_token_ready();
    $names = array_values(array_unique(array_filter([$filename, $uploadNames ? bms_media_filename_lookup_key($filename) : ''])));
    try {
        $conditions = [];
        $params = [];
        // Each placeholder is named once: the database refuses a name
        // used twice, as it reads prepared statements.
        foreach ($names as $index => $name) {
            $conditions[] = 'filename = :name' . $index;
            $conditions[] = 'public_path LIKE :path' . $index . " ESCAPE '!'";
            $params['name' . $index] = $name;
            $params['path' . $index] = '%/' . strtr($name, ['!' => '!!', '%' => '!%', '_' => '!_']);
            if ($uploadNames) {
                $conditions[] = '(original_filename = :original' . $index . ($tokenFiles ? '' : ' AND api_token_id IS NULL') . ')';
                $params['original' . $index] = $name;
            }
        }

        $stmt = bms_db()->prepare('SELECT public_path FROM ' . bms_table('media') . ' WHERE ' . implode(' OR ', $conditions) . ' ORDER BY id DESC LIMIT 50');
        $stmt->execute($params);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $publicPath) {
            $publicPath = trim((string)$publicPath);
            if ($publicPath !== '' && str_starts_with($publicPath, 'media/') && bms_media_file_exists($publicPath)) {
                return $publicPath;
            }
        }
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_media_find_existing_public_path_by_filename', $e, true);
    }

    return '';
}

function bms_media_resolve_existing_public_relative_from_url(string $url): string
{
    $candidates = bms_media_candidate_public_paths_from_url($url);
    foreach ($candidates as $candidate) {
        if (bms_media_file_exists($candidate)) {
            return $candidate;
        }
    }

    $path = (string)(parse_url($url, PHP_URL_PATH) ?: $url);
    $basename = basename(rawurldecode(str_replace('\\', '/', $path)));
    if ($basename === '') {
        return '';
    }

    return bms_media_find_existing_public_path_by_filename($basename);
}

function bms_media_public_relative_from_url(string $url): string
{
    $url = trim(str_replace('\\', '/', html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    if ($url === '' || str_contains($url, "\0")) {
        return '';
    }

    $path = $url;
    // An address on another host, or one written as //host/ without a
    // scheme, maps to this site's /media/ path only when the file exists.
    // One of this site is its own whichever of http and https it says.
    $externalHost = str_starts_with($url, '//');
    if (preg_match('#^https?://#i', $url) === 1) {
        $externalHost = !bms_is_site_address($url, true);
        $pathOnly = parse_url($url, PHP_URL_PATH);
        $path = is_string($pathOnly) ? $pathOnly : '';
        if (!$externalHost) {
            $path = ltrim($path, '/');
        }
    }

    $pathOnly = parse_url($path, PHP_URL_PATH);
    $path = is_string($pathOnly) ? $pathOnly : $path;
    $basePath = trim(bms_base_path(), '/');
    $path = ltrim(rawurldecode($path), '/');
    if ($basePath !== '' && str_starts_with($path, $basePath . '/')) {
        $path = substr($path, strlen($basePath) + 1);
    }

    $path = trim($path, '/');
    if (!str_starts_with($path, 'media/')) {
        $position = strpos('/' . $path, '/media/');
        if ($position !== false) {
            $path = substr('/' . $path, $position + 1);
        }
    }

    if (!str_starts_with($path, 'media/') || str_starts_with($path, 'media/_generated/')) {
        return '';
    }
    if (preg_match('#(^|/)\.\.(/|$)#', $path) === 1 || preg_match('/[\r\n]/', $path) === 1) {
        return '';
    }

    if ($externalHost && !bms_media_file_exists($path)) {
        return '';
    }

    return $path;
}
