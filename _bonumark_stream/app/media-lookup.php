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
 * Library once, and at most $limit names in all, or any number without one:
 * a lookup reads the whole table
 * (bms_media_find_existing_public_path_by_filename()). A name past them,
 * like one the library doesn't have, finds no file, and shows as a picture
 * that isn't there. A file named by its /media/ address needs no lookup.
 * Inside another call, $callback shares its lookups.
 */
function bms_media_with_lookup_limit(?int $limit, callable $callback): mixed
{
    if (isset($GLOBALS['bms_media_lookups'])) {
        return $callback();
    }
    // left: how many names may still be looked up, or null for any number.
    // found: what each name found, by its key, its rule and the name.
    // gather: the names a first pass asks for, or null outside one. among:
    // for a name looked up with others, the only items that can have it.
    $GLOBALS['bms_media_lookups'] = ['left' => $limit !== null ? max(0, $limit) : null, 'found' => [], 'gather' => null, 'among' => []];
    try {
        return $callback();
    } finally {
        unset($GLOBALS['bms_media_lookups']);
    }
}

/**
 * What $render returns, the HTML of one text, with all the file names in it
 * looked up in the Media Library together, in one reading of the table,
 * however many pictures the text has. $render runs once with the names
 * gathered and none of them found. That is the HTML when the library has no
 * file by any of the names, as with pictures on other sites. When it has,
 * $render runs again and finds them. $render changes nothing but what it
 * returns.
 */
function bms_media_names_together(callable $render): mixed
{
    if (bms_media_names_are_gathered()) {
        return $render();
    }
    return bms_media_with_lookup_limit(null, static function () use ($render): mixed {
        // The first image a list makes takes its priority (bms_image_priority_take()),
        // and bms_media_shows_other_names() notes the addresses asked for.
        $priority = bms_image_priority_open();
        $addresses = $GLOBALS['bms_media_addresses'] ?? null;
        $GLOBALS['bms_media_lookups']['gather'] = [];
        try {
            $html = $render();
        } finally {
            $names = $GLOBALS['bms_media_lookups']['gather'];
            $GLOBALS['bms_media_lookups']['gather'] = null;
        }
        if ($names === [] || !bms_media_look_up_together($names)) {
            return $html;
        }
        bms_image_priority_open($priority);
        if ($addresses !== null) {
            $GLOBALS['bms_media_addresses'] = $addresses;
        }
        try {
            return $render();
        } finally {
            $GLOBALS['bms_media_lookups']['among'] = [];
        }
    });
}

/** Whether the names of a text are being gathered now: none is found (bms_media_names_together()). */
function bms_media_names_are_gathered(): bool
{
    return isset($GLOBALS['bms_media_lookups']['gather']);
}

/**
 * Look the file names $names up together, each by the rule it was asked by,
 * as many as may still be looked up. A name no library item has is settled
 * here: it finds nothing. Returns whether any is left, to be looked up as it
 * is asked for, among the few items that can have it.
 *
 * @param array<string,array{0:string,1:string}> $names a name and its rule, by key
 */
function bms_media_look_up_together(array $names): bool
{
    $lookups = &$GLOBALS['bms_media_lookups'];
    if ($lookups['left'] !== null) {
        $names = array_slice($names, 0, $lookups['left'], true);
    }
    $parts = [];
    foreach ($names as $key => $name) {
        $parts[$name[1]][$key] = $name[0];
    }
    $chunks = [];
    foreach ($parts as $rule => $part) {
        foreach (array_chunk($part, 500, true) as $chunk) {
            $chunks[] = [$rule, $chunk];
        }
    }
    $left = false;
    foreach ($chunks as [$rule, $chunk]) {
        $spellings = [];
        foreach ($chunk as $key => $filename) {
            foreach (bms_media_names_of_file($filename, $rule) as $name) {
                $spellings[$name][] = $key;
            }
        }
        $written = array_map('strval', array_keys($spellings));
        $ids = bms_media_items_with_names($written, $rule !== 'stored');
        $held = $ids === null || count($ids) > 500 ? null : bms_media_names_held($written, $ids, $rule !== 'stored');
        if ($held === null) {
            // Every name of these is looked up by itself, as it is asked for.
            $left = true;
            continue;
        }
        $held = array_merge([], ...array_map(static fn(int $index): array => $spellings[$written[$index]], $held));
        $lookups['among'] += array_fill_keys($held, $ids);
        foreach (array_diff_key($chunk, array_flip($held)) as $key => $name) {
            $lookups['found'][$key] = '';
            if ($lookups['left'] !== null) {
                $lookups['left']--;
            }
        }
        $left = $left || $held !== [];
    }
    return $left;
}

/**
 * The library items any of whose names, the name the file is stored under,
 * the end of its path and, with $uploadNames, the name it was uploaded with,
 * is one of $names, as the database compares them, or null when they can't
 * be read.
 *
 * @param list<string> $names
 * @return list<int>|null
 */
function bms_media_items_with_names(array $names, bool $uploadNames): ?array
{
    if ($names === []) {
        return [];
    }
    $marks = implode(',', array_fill(0, count($names), '?'));
    try {
        $stmt = bms_db()->prepare('SELECT id FROM ' . bms_table('media') . ' WHERE filename IN (' . $marks . ") OR SUBSTRING_INDEX(public_path, '/', -1) IN (" . $marks . ')' . ($uploadNames ? ' OR original_filename IN (' . $marks . ')' : ''));
        $stmt->execute([...$names, ...$names, ...($uploadNames ? $names : [])]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    } catch (Throwable $e) {
        // Each name is looked up by itself then, and the error log says why that found nothing.
        return null;
    }
}

/**
 * Which of $names, by their places in it, one of the library items $ids has
 * among the names bms_media_items_with_names() reads, or null when they
 * can't be read.
 *
 * @param list<string> $names
 * @param list<int> $ids
 * @return list<int>|null
 */
function bms_media_names_held(array $names, array $ids, bool $uploadNames): ?array
{
    if ($ids === []) {
        return [];
    }
    $rows = [];
    foreach (array_keys($names) as $index) {
        $rows[] = 'SELECT ' . $index . ' AS place, CAST(? AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci AS name';
    }
    try {
        $stmt = bms_db()->prepare('SELECT n.place FROM (' . implode(' UNION ALL ', $rows) . ') n WHERE EXISTS (SELECT 1 FROM ' . bms_table('media') . ' m WHERE m.id IN (' . implode(',', array_map('intval', $ids)) . ") AND (m.filename = n.name OR SUBSTRING_INDEX(m.public_path, '/', -1) = n.name" . ($uploadNames ? ' OR m.original_filename = n.name' : '') . '))');
        $stmt->execute($names);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    } catch (Throwable $e) {
        // Each name is looked up by itself then, and the error log says why that found nothing.
        return null;
    }
}

/**
 * The names a file named $filename can have in the library by $rule
 * (bms_media_name_rule()): the name itself, and its lookup key unless only
 * stored names count.
 *
 * @return list<string>
 */
function bms_media_names_of_file(string $filename, string $rule): array
{
    return array_values(array_unique(array_filter([$filename, $rule !== 'stored' ? bms_media_filename_lookup_key($filename) : ''])));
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
 * looked up once, and one past the limit is not; the names of one text are
 * looked up together (bms_media_names_together()).
 */
function bms_media_find_existing_public_path_by_filename(string $filename): string
{
    $filename = basename(rawurldecode(str_replace('\\', '/', html_entity_decode(trim($filename), ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
    if ($filename === '' || !bms_is_installed()) {
        return '';
    }

    $rule = bms_media_name_rule();
    if (!isset($GLOBALS['bms_media_lookups'])) {
        return bms_media_look_up_filename($filename, $rule);
    }
    $lookups = &$GLOBALS['bms_media_lookups'];
    $key = $rule . ' ' . $filename;
    if (isset($lookups['found'][$key])) {
        return $lookups['found'][$key];
    }
    if ($lookups['gather'] !== null) {
        $lookups['gather'][$key] = [$filename, $rule];
        return '';
    }
    if ($lookups['left'] !== null && --$lookups['left'] < 0) {
        return '';
    }
    return $lookups['found'][$key] = bms_media_look_up_filename($filename, $rule, $lookups['among'][$key] ?? null);
}

/**
 * The lookup of bms_media_find_existing_public_path_by_filename(), by $rule,
 * among the library items $ids when they are given.
 *
 * @param list<int>|null $ids
 */
function bms_media_look_up_filename(string $filename, string $rule, ?array $ids = null): string
{
    $uploadNames = $rule !== 'stored';
    // By the 'library' rule, the name a file was uploaded with finds it only
    // when no Remote API token stored it. Before migration 0043 no file
    // records a token, so every file is found by it.
    $tokenFiles = $rule === 'every' || !bms_media_api_token_ready();
    $names = bms_media_names_of_file($filename, $rule);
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

        $among = $ids !== null ? 'id IN (' . implode(',', array_map('intval', $ids ?: [0])) . ') AND ' : '';
        $stmt = bms_db()->prepare('SELECT public_path FROM ' . bms_table('media') . ' WHERE ' . $among . '(' . implode(' OR ', $conditions) . ') ORDER BY id DESC LIMIT 50');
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

/**
 * The /media/ path of the library file a picture at $url shows, or '': the
 * file at that path, or the one its file name finds
 * (bms_media_find_existing_public_path_by_filename()).
 */
function bms_media_resolve_existing_public_relative_from_url(string $url): string
{
    $relative = bms_media_file_at_or_named($url);
    if (isset($GLOBALS['bms_media_addresses'])) {
        $GLOBALS['bms_media_addresses'][$url] = $relative;
    }
    return $relative;
}

/**
 * Whether the text $render makes would show a library file by another name
 * than its stored name or its /media/ address: whether any picture in it
 * finds one thing by the 'stored' rule of bms_media_name_rule() and another
 * by the 'every' rule.
 */
function bms_media_shows_other_names(callable $render): bool
{
    $GLOBALS['bms_media_addresses'] = [];
    try {
        bms_media_with_stored_names($render);
    } finally {
        $addresses = $GLOBALS['bms_media_addresses'];
        unset($GLOBALS['bms_media_addresses']);
    }
    return (bool)bms_media_with_name_rule('every', static fn(): bool => bms_media_names_together(static function () use ($addresses): bool {
        $other = false;
        foreach ($addresses as $url => $stored) {
            $other = bms_media_resolve_existing_public_relative_from_url((string)$url) !== $stored || $other;
            if ($other && !bms_media_names_are_gathered()) {
                break;
            }
        }
        return $other;
    }));
}

/** What bms_media_resolve_existing_public_relative_from_url() returns for $url. */
function bms_media_file_at_or_named(string $url): string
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
