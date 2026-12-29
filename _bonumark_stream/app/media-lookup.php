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
    // gather: the names a first pass asks for, or null outside one.
    $GLOBALS['bms_media_lookups'] = ['left' => $limit !== null ? max(0, $limit) : null, 'found' => [], 'gather' => null];
    try {
        return $callback();
    } finally {
        unset($GLOBALS['bms_media_lookups']);
    }
}

/**
 * What $render returns, the HTML of one text, with all the file names in it
 * looked up in the Media Library together, with one or two readings of the
 * table however many pictures the text has. $render runs once with the names
 * gathered and none of them found. That is the HTML when the library has no
 * file by any of the names, as with pictures on other sites. When it has,
 * $render runs again and finds them. $render changes nothing but what it
 * returns.
 */
function bms_media_names_together(callable $render): mixed
{
    if (isset($GLOBALS['bms_media_lookups']['gather'])) {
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
        return $render();
    });
}

/**
 * Look the file names $names up together, each by the rule it was asked by,
 * as many as may still be looked up, and keep what each finds. Returns
 * whether any found a file. Where the library can't be read, a name is
 * looked up by itself as it is asked for, and the error log says why.
 *
 * @param array<string,array{0:string,1:string}> $names a name and its rule, by key
 */
function bms_media_look_up_together(array $names): bool
{
    $lookups = &$GLOBALS['bms_media_lookups'];
    if ($lookups['left'] !== null) {
        $names = array_slice($names, 0, $lookups['left'], true);
    }
    $byRule = [];
    foreach ($names as $key => [$filename, $rule]) {
        $byRule[$rule][$key] = $filename;
    }
    $any = false;
    foreach ($byRule as $rule => $part) {
        foreach (array_chunk($part, 400, true) as $chunk) {
            $paths = bms_media_paths_by_name($chunk, $rule);
            foreach ($paths ?? [] as $key => $candidates) {
                $lookups['found'][$key] = bms_media_first_path($candidates);
                $any = $any || $lookups['found'][$key] !== '';
            }
            if ($paths === null) {
                $any = true;
            } elseif ($lookups['left'] !== null) {
                $lookups['left'] -= count($chunk);
            }
        }
    }
    return $any;
}

/**
 * The paths each of the file names $filenames can stand for by $rule, the
 * newest item's first and 50 at most, as bms_media_look_up_filename() reads
 * them for one, or null when they can't be read. The library is read once
 * for the names files are stored under and once for those they were uploaded
 * with. Any number of items can share one of the latter, as with image.jpg,
 * so the newest 50 of each are taken, and one stands for them where the
 * names are told apart.
 *
 * @param array<string,string> $filenames a name by key, few enough that a list of their spellings stays under a thousand
 * @return array<string,list<string>>|null
 */
function bms_media_paths_by_name(array $filenames, string $rule): ?array
{
    $keys = [];
    foreach ($filenames as $key => $filename) {
        foreach (bms_media_names_of_file($filename, $rule) as $name) {
            $keys[$name][] = $key;
        }
    }
    $names = array_map('strval', array_keys($keys));
    $paths = array_fill_keys(array_keys($filenames), []);
    if ($names === []) {
        return $paths;
    }
    $media = bms_table('media');
    $marks = implode(',', array_fill(0, count($names), '?'));
    $owner = $rule === 'every' || !bms_media_api_token_ready() ? '' : ' AND api_token_id IS NULL';
    $items = [];
    try {
        $pdo = bms_db();
        $stmt = $pdo->prepare('SELECT id, public_path FROM ' . $media . ' WHERE filename IN (' . $marks . ") OR SUBSTRING_INDEX(public_path, '/', -1) IN (" . $marks . ')');
        $stmt->execute([...$names, ...$names]);
        // Items by the one that stands for them: a stored name is one item's own.
        $stored = [];
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$id, $path]) {
            $stored[(int)$id] = [(int)$id => (string)$path];
        }
        $uploaded = [];
        if ($rule !== 'stored') {
            $stmt = $pdo->prepare('SELECT shared, id FROM (SELECT id, DENSE_RANK() OVER (ORDER BY original_filename) AS shared, ROW_NUMBER() OVER (PARTITION BY original_filename ORDER BY id DESC) AS place'
                . ' FROM ' . $media . ' WHERE original_filename IN (' . $marks . ')' . $owner . ') named WHERE place <= 50 ORDER BY shared, id DESC');
            $stmt->execute($names);
            $named = $stmt->fetchAll(PDO::FETCH_NUM);
            $pathOf = $named !== [] ? $pdo->query('SELECT id, public_path FROM ' . $media . ' WHERE id IN (' . implode(',', array_map('intval', array_column($named, 1))) . ')')->fetchAll(PDO::FETCH_KEY_PAIR) : [];
            $first = [];
            foreach ($named as [$shared, $id]) {
                $first[$shared] ??= (int)$id;
                $uploaded[$first[$shared]][(int)$id] = (string)($pathOf[$id] ?? '');
            }
        }
        foreach ([["(m.filename = n.name OR m.public_path LIKE n.ending ESCAPE '!') IS TRUE", $stored], ['(m.original_filename = n.name) IS TRUE', $uploaded]] as [$match, $groups]) {
            foreach (bms_media_name_places($names, $match, array_keys($groups)) as [$place, $id]) {
                foreach ($keys[$names[$place]] as $key) {
                    $items[$key] = ($items[$key] ?? []) + $groups[$id];
                }
            }
        }
    } catch (Throwable $e) {
        // Each name is looked up by itself then, and the error log says why that found nothing.
        return null;
    }
    foreach ($items as $key => $found) {
        krsort($found);
        $paths[$key] = array_values(array_slice($found, 0, 50));
    }
    return $paths;
}

/**
 * Which of $names each of the library items $ids has by $match, as the
 * database compares names: pairs of a name's place in $names and an id. In
 * $match, n.name is a name and n.ending what LIKE matches a path that ends in
 * it by. $match ends in IS TRUE, so that every pair is compared: a bare
 * equality MariaDB looks up by a key it makes, and MySQL by a hash, and each
 * misses some names that are equal by the collation, as those with a separate
 * accent, in a file name from a Mac, or with a wide space at the end.
 *
 * @param list<string> $names
 * @param list<int> $ids
 * @return list<array{0:int,1:int}>
 */
function bms_media_name_places(array $names, string $match, array $ids): array
{
    if ($ids === []) {
        return [];
    }
    $rows = [];
    $values = [];
    foreach ($names as $place => $name) {
        $rows[] = 'SELECT ' . $place . ' AS place, CAST(? AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci AS name, CAST(? AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci AS ending';
        array_push($values, $name, bms_media_path_ending($name));
    }
    $stmt = bms_db()->prepare('SELECT n.place, m.id FROM ' . bms_table('media') . ' m JOIN (' . implode(' UNION ALL ', $rows) . ') n ON ' . $match . ' WHERE m.id IN (' . implode(',', array_map('intval', $ids)) . ')');
    $stmt->execute($values);
    return array_map(static fn(array $row): array => [(int)$row[0], (int)$row[1]], $stmt->fetchAll(PDO::FETCH_NUM) ?: []);
}

/** The first of the library's paths $paths whose file exists, or ''. */
function bms_media_first_path(array $paths): string
{
    foreach ($paths as $path) {
        $path = trim((string)$path);
        if ($path !== '' && str_starts_with($path, 'media/') && bms_media_file_exists($path)) {
            return $path;
        }
    }
    return '';
}

/** What LIKE matches the path of a file named $name by, with "!" to escape: % and _ in a name are those characters. */
function bms_media_path_ending(string $name): string
{
    return '%/' . strtr($name, ['!' => '!!', '%' => '!%', '_' => '!_']);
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
    return $lookups['found'][$key] = bms_media_look_up_filename($filename, $rule);
}

/** The lookup of bms_media_find_existing_public_path_by_filename(), by $rule. */
function bms_media_look_up_filename(string $filename, string $rule): string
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
            $params['path' . $index] = bms_media_path_ending($name);
            if ($uploadNames) {
                $conditions[] = '(original_filename = :original' . $index . ($tokenFiles ? '' : ' AND api_token_id IS NULL') . ')';
                $params['original' . $index] = $name;
            }
        }

        $stmt = bms_db()->prepare('SELECT public_path FROM ' . bms_table('media') . ' WHERE ' . implode(' OR ', $conditions) . ' ORDER BY id DESC LIMIT 50');
        $stmt->execute($params);
        return bms_media_first_path($stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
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
