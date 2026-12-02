<?php
/**
 * Stream Post lists read from the database one page at a time.
 *
 * Home, the Stream archive, the feeds, search, the sitemap, and Admin ->
 * Content ask the database for the posts they show, and for COUNT(*) where
 * they need a total. They read in the order bms_sort_stream_posts() gives,
 * which each post stores on its row (see stream-sort-key.php), so the keys
 * stream_order and stream_order_all serve each list's ORDER BY ... LIMIT
 * without sorting the archive.
 */

/** Statuses a Stream Post list can hold, in the order Admin -> Content lists them. */
function bms_stream_order_statuses(): array
{
    return ['draft', 'scheduled', 'published'];
}

/**
 * A query for one list of Stream Posts. Options:
 *
 * - statuses: list of 'draft', 'scheduled', 'published' (default published)
 * - main_stream: leave out replies to remote posts, as Home and the archive do
 * - search: the public search text, matched as bms_stream_search_sql() says
 * - admin_search: the Admin -> Content search text
 * - pinned: only pinned published posts, newest pin first (Admin -> Pinned)
 * - in_sitemap: only posts the sitemap lists
 * - oldest_first: the whole order reversed (Admin -> Oldest first)
 * - label_status: set each record's content_status to the status list it
 *   came from, as Admin -> Content does
 *
 * @return array{where:string,params:array<string,mixed>}
 */
function bms_stream_query_filters(array $options, string $alias = 'p'): array
{
    $statuses = array_values(array_intersect(bms_stream_order_statuses(), (array)($options['statuses'] ?? ['published'])));
    if ($statuses === []) {
        $statuses = ['published'];
    }
    $where = [$alias . ".post_type = 'stream'"];
    $params = [];
    $statusParts = [];
    foreach ($statuses as $index => $status) {
        $statusParts[] = $alias . '.status = :bms_status_' . $index;
        $params['bms_status_' . $index] = $status;
    }
    $where[] = '(' . implode(' OR ', $statusParts) . ')';
    if (!empty($options['main_stream']) && bms_stream_reply_targets_table_ready()) {
        $where[] = 'NOT EXISTS (SELECT 1 FROM ' . bms_table('activitypub_reply_targets') . ' bms_reply WHERE bms_reply.post_id = ' . $alias . '.id)';
    }
    if (!empty($options['pinned'])) {
        // As bms_is_pinned_stream_post(): exactly 'published', and pinned.
        $where[] = 'CAST(' . $alias . ".status AS BINARY) = 'published' AND " . $alias . '.is_pinned <> 0';
    }
    if (!empty($options['in_sitemap'])) {
        $where[] = $alias . '.in_sitemap = 1';
    }
    $search = trim((string)($options['search'] ?? ''));
    if ($search !== '') {
        $where[] = bms_stream_search_sql($alias);
        $params['bms_search'] = bms_stream_like_escape($search);
    }
    $adminSearch = (string)($options['admin_search'] ?? '');
    if ($adminSearch !== '') {
        $where[] = bms_admin_content_search_sql('CONCAT(' . $alias . ".title, ' ', COALESCE(" . $alias . ".description, ''), ' ', COALESCE(" . $alias . ".content_body, ''), ' ', " . $alias . '.slug)');
        $params['bms_admin_search'] = bms_stream_like_escape(strtolower($adminSearch));
    }
    return ['where' => implode(' AND ', $where), 'params' => $params];
}

/** True once the ActivityPub reply-target table exists, as bms_filter_main_stream_posts() asks. */
function bms_stream_reply_targets_table_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        $ready = bms_is_installed() && bms_database_table_exists(bms_db(), bms_table('activitypub_reply_targets'));
    }
    return $ready;
}

/**
 * The ORDER BY of a list: the stored Stream order, newest first, or all of
 * it reversed for oldest first; for Admin -> Pinned, newest pin first, then
 * the database's order. Until migration 0033 has stored the order, the
 * database's order of bms_list_database_content_for_section() stands in.
 */
function bms_stream_query_order_sql(array $options, string $alias = 'p'): string
{
    $ready = bms_stream_sort_keys_ready();
    if (!empty($options['pinned'])) {
        return $alias . '.pinned_at DESC, ' . ($ready ? $alias . '.sort_tie DESC, ' : '') . $alias . '.id DESC';
    }
    $direction = !empty($options['oldest_first']) ? 'ASC' : 'DESC';
    if (!$ready) {
        return 'CASE WHEN ' . $alias . ".status = 'scheduled' THEN COALESCE(" . $alias . '.scheduled_at, ' . $alias . '.created_at) ELSE COALESCE('
            . $alias . '.published_at, ' . $alias . '.created_at) END ' . $direction . ', ' . $alias . '.id ' . $direction;
    }
    return $alias . '.sort_time ' . $direction . ', ' . $alias . '.sort_file ' . $direction . ', ' . $alias . '.sort_tie ' . $direction . ', ' . $alias . '.id ' . $direction;
}

/** Escape LIKE's wildcards with '!', the escape character the queries name. */
function bms_stream_like_escape(string $text): string
{
    return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text);
}

/**
 * The collation whose LOWER() is closest to PHP's mb_strtolower(): Unicode
 * 9.0 case mapping on MySQL 8, Unicode 5.2 on MariaDB. Neither maps every
 * letter PHP does; see docs/UPGRADING.md.
 */
function bms_stream_search_collation(): string
{
    static $collation = null;
    if ($collation === null) {
        $version = (string)bms_db()->getAttribute(PDO::ATTR_SERVER_VERSION);
        $collation = stripos($version, 'mariadb') === false && version_compare(preg_replace('/[^0-9.].*$/', '', $version) ?: '0', '8.0.0', '>=')
            ? 'utf8mb4_0900_ai_ci' : 'utf8mb4_unicode_520_ci';
    }
    return $collation;
}

/**
 * $expression lowercased as public search compares it: LOWER() in the
 * search collation, then the Greek final sigma (U+03C2) written as sigma
 * (U+03C3). PHP 8.3 and later lowercase a word-final capital sigma to the
 * final form and earlier versions to the plain one, so a capitalized Greek
 * word found the post on one version and not the other; folding the two
 * finds it whichever form either side uses.
 */
function bms_stream_search_fold_sql(string $expression, string $collation): string
{
    return 'REPLACE(LOWER(CONVERT(' . $expression . ' USING utf8mb4) COLLATE ' . $collation . "), _utf8mb4 X'CF82', _utf8mb4 X'CF83')";
}

/**
 * The public search condition: the text, lowercased, appears in the title,
 * slug, description, and body joined by spaces, lowercased, as
 * bms_filter_stream_posts_for_search() matched. Both sides are lowercased
 * by the database, so a post always matches text copied from it.
 */
function bms_stream_search_sql(string $alias): string
{
    $collation = bms_stream_search_collation();
    $haystack = 'CONCAT(' . $alias . ".title, ' ', " . $alias . ".slug, ' ', COALESCE(" . $alias . ".description, ''), ' ', COALESCE(" . $alias . ".content_body, ''))";
    return bms_stream_search_fold_sql($haystack, $collation) . ' COLLATE utf8mb4_bin'
        . " LIKE CONCAT('%', " . bms_stream_search_fold_sql(':bms_search', $collation) . ", '%') COLLATE utf8mb4_bin ESCAPE '!'";
}

/**
 * The Admin -> Content search condition. Admin lowercased with strtolower(),
 * which changes only A to Z, so the text is compared byte for byte after the
 * same 26 replacements.
 */
function bms_admin_content_search_sql(string $haystack): string
{
    $lowered = 'CAST(' . $haystack . ' AS BINARY)';
    foreach (range('A', 'Z') as $letter) {
        $lowered = 'REPLACE(' . $lowered . ", '" . $letter . "', '" . strtolower($letter) . "')";
    }
    return $lowered . " LIKE CONCAT('%', CAST(:bms_admin_search AS BINARY), '%') ESCAPE '!'";
}

/** Bind a statement's named parameters, leaving out the ones its SQL does not use. */
function bms_stream_query_execute(PDOStatement $statement, string $sql, array $params): void
{
    $used = [];
    foreach ($params as $name => $value) {
        if (str_contains($sql, ':' . $name)) {
            $used[$name] = $value;
        }
    }
    $statement->execute($used);
}

/**
 * Page $pageNumber of a list at $perPage posts a page, as the archive pages
 * it: a page past the last shows the last one.
 *
 * @return array{total:int,page:int,total_pages:int,pages:list<array>}
 */
function bms_stream_query_paged(array $options, int $perPage, int $pageNumber): array
{
    $perPage = max(1, $perPage);
    $pageNumber = max(1, $pageNumber);
    $result = bms_stream_query_page($options, $perPage, 0, static function (int $total) use ($perPage, &$pageNumber): int {
        $pageNumber = min($pageNumber, max(1, (int)ceil($total / $perPage)));
        return ($pageNumber - 1) * $perPage;
    });
    return [
        'total' => $result['total'],
        'page' => $pageNumber,
        'total_pages' => max(1, (int)ceil($result['total'] / $perPage)),
        'pages' => $result['pages'],
    ];
}

/**
 * One page of a Stream Post list, as content records in list order, with
 * the size of the whole list. $limit null returns every post from $offset.
 * $offsetFor, when given, receives the list size and returns the offset.
 *
 * @return array{total:int,pages:list<array>}
 */
function bms_stream_query_page(array $options, ?int $limit, int $offset = 0, ?callable $offsetFor = null): array
{
    if (!bms_database_content_enabled() || !bms_database_content_columns_ready()) {
        return ['total' => 0, 'pages' => []];
    }
    try {
        bms_stream_sort_keys_fill_missing();
        $pdo = bms_db();
        $filters = bms_stream_query_filters($options);
        // Matching search text reads every post's text, so a search counts
        // its results in the query that reads its page.
        $searching = trim((string)($options['search'] ?? '')) !== '' || (string)($options['admin_search'] ?? '') !== '';
        $total = $searching ? null : bms_stream_query_count($options);
        if ($offsetFor !== null) {
            // Until a search has counted its results, any page may exist; 2^52
            // is past every page and still exact as a float.
            $offset = (int)$offsetFor($total ?? (1 << 52));
        }
        if ($total === 0 || ($limit !== null && $limit < 1) || ($total !== null && $offset >= $total)) {
            return ['total' => (int)$total, 'pages' => []];
        }
        $read = static function (int $offset) use ($pdo, $filters, $options, $limit, $searching): array {
            $sql = 'SELECT p.id, ' . "CASE WHEN p.status = 'draft' THEN 0 WHEN p.status = 'scheduled' THEN 1 ELSE 2 END AS bms_list"
                . ($searching ? ', COUNT(*) OVER () AS bms_total' : '')
                . ' FROM ' . bms_table('posts') . ' p WHERE ' . $filters['where'] . ' ORDER BY ' . bms_stream_query_order_sql($options)
                . ($limit !== null ? ' LIMIT ' . max(0, $limit) . ' OFFSET ' . max(0, $offset) : ($offset > 0 ? ' LIMIT 18446744073709551615 OFFSET ' . $offset : ''));
            $statement = $pdo->prepare($sql);
            bms_stream_query_execute($statement, $sql, $filters['params']);
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
            return [$searching && $rows !== [] ? (int)$rows[0]['bms_total'] : null, $rows];
        };
        [$counted, $rows] = $read($offset);
        if ($searching) {
            $total = $counted;
            if ($total === null) {
                // Nothing at this offset: count the results, and when the offset
                // is past them, read the page the archive would show instead.
                $total = $offset > 0 ? bms_stream_query_count($options) : 0;
                if ($total > 0 && $offsetFor !== null) {
                    [, $rows] = $read((int)$offsetFor($total));
                }
            }
        }
        $pages = bms_stream_records_by_id(array_map(static fn(array $row): int => (int)$row['id'], $rows));
        if (!empty($options['label_status'])) {
            // As Admin -> Content labels each post: by the status list the
            // database read it in.
            $lists = array_column($rows, 'bms_list', 'id');
            $statuses = bms_stream_order_statuses();
            foreach ($pages as $index => $page) {
                $pages[$index]['content_status'] = $statuses[(int)($lists[(int)$page['post_id']] ?? 0)] ?? 'draft';
            }
        }
        return ['total' => (int)$total, 'pages' => $pages];
    } catch (Throwable $e) {
        error_log('Bonumark Stream post list query failed: ' . $e->getMessage());
        return ['total' => 0, 'pages' => []];
    }
}

/** Content records for $ids, in that order. */
function bms_stream_records_by_id(array $ids): array
{
    if ($ids === []) {
        return [];
    }
    $placeholders = implode(', ', array_fill(0, count($ids), '?'));
    $statement = bms_db()->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE id IN (' . $placeholders . ')');
    $statement->execute(array_values($ids));
    $rows = [];
    while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
        $rows[(int)$row['id']] = $row;
    }
    $pages = [];
    foreach ($ids as $id) {
        if (isset($rows[$id])) {
            $pages[] = bms_database_row_to_content_page($rows[$id]);
        }
    }
    return $pages;
}

/** How many Stream Posts a list holds, from COUNT(*). */
function bms_stream_query_count(array $options): int
{
    if (!bms_database_content_enabled() || !bms_database_content_columns_ready()) {
        return 0;
    }
    try {
        $filters = bms_stream_query_filters($options);
        $sql = 'SELECT COUNT(*) FROM ' . bms_table('posts') . ' p WHERE ' . $filters['where'];
        $statement = bms_db()->prepare($sql);
        bms_stream_query_execute($statement, $sql, $filters['params']);
        return max(0, (int)$statement->fetchColumn());
    } catch (Throwable $e) {
        error_log('Bonumark Stream post count failed: ' . $e->getMessage());
        return 0;
    }
}

/**
 * A second connection whose results PHP reads one row at a time, so a list
 * of any length takes constant memory. Code that runs for each row may
 * still query bms_db().
 */
function bms_stream_unbuffered_db(): PDO
{
    $db = bms_db_config();
    // PHP 8.4 added Pdo\Mysql's name for the attribute; 8.5 deprecates PDO's.
    $buffered = defined('Pdo\Mysql::ATTR_USE_BUFFERED_QUERY') ? constant('Pdo\Mysql::ATTR_USE_BUFFERED_QUERY') : PDO::MYSQL_ATTR_USE_BUFFERED_QUERY;
    $pdo = new PDO(bms_db_dsn($db), (string)($db['user'] ?? ''), (string)($db['password'] ?? ''), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        $buffered => false,
    ]);
    $pdo->exec("SET time_zone = '+00:00'");
    return $pdo;
}

/**
 * Call $callback with each post of a list, in list order, reading the
 * columns $columns of posts p ('*' for all) one row at a time over a second
 * connection, until it returns false. Returns how many posts it handed over.
 *
 * @param list<string> $columns
 */
function bms_stream_query_each(array $options, array $columns, callable $callback): int
{
    if (!bms_database_content_enabled() || !bms_database_content_columns_ready()) {
        return 0;
    }
    bms_stream_sort_keys_fill_missing();
    $filters = bms_stream_query_filters($options);
    $select = implode(', ', array_map(static fn(string $column): string => $column === '*' ? 'p.*' : 'p.' . preg_replace('/[^a-z_]/', '', $column), $columns));
    $sql = 'SELECT ' . $select . ' FROM ' . bms_table('posts') . ' p WHERE ' . $filters['where'] . ' ORDER BY ' . bms_stream_query_order_sql($options);
    $handed = 0;
    $pdo = bms_stream_unbuffered_db();
    try {
        $statement = $pdo->prepare($sql);
        bms_stream_query_execute($statement, $sql, $filters['params']);
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            $handed++;
            if ($callback($row) === false) {
                break;
            }
        }
        $statement->closeCursor();
    } finally {
        $pdo = null;
    }
    return $handed;
}
