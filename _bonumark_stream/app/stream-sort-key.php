<?php
/**
 * Each post's place in the Stream order, stored on its row.
 *
 * bms_sort_stream_posts() orders Stream Posts by bms_stream_sort_timestamp(),
 * newest first, then by file name, from the last byte value down, and keeps
 * the order the database listed them in for posts that tie on both. Lists
 * read one page at a time in SQL, so each row stores what that order needs,
 * computed in PHP by bms_stream_sort_key():
 *
 * - sort_time: bms_stream_sort_timestamp() of the post.
 * - sort_file: its file name, which a VARBINARY column compares byte by
 *   byte, as strcmp() does.
 * - sort_tie: the database's order. A status's list ran newest first by
 *   publication time (by schedule for scheduled posts, by creation when
 *   there is none), then by id; Admin -> Content's All tab put the drafts
 *   first, then scheduled posts, then published ones. Both are one number,
 *   so every column of the order runs the same way and an index serves it.
 * - in_sitemap: whether the sitemap lists the post, so a sitemap file can
 *   start at its first post without reading the posts before it.
 *
 * The order has one definition, bms_stream_sort_timestamp(). Every write to
 * a posts row calls bms_stream_sort_key_refresh() for that row. A change to
 * a setting the key reads (bms_stream_sort_key_settings()) recomputes every
 * row. Migration 0033 fills the rows a site already has, and a list fills
 * any row that still has no key, such as one written straight into the
 * database, before it reads.
 */

require_once __DIR__ . '/database.php';

/** Settings a stored key reads: changing one recomputes every post's key. */
function bms_stream_sort_key_settings(): array
{
    return ['timezone', 'stream_published_at_utc_cutover', 'stream_index_policy'];
}

/**
 * True once migration 0033 has added the key columns, so a write stores its
 * post's key. Only a found column is cached, so a site part way through its
 * upgrade sees the columns as soon as the migration adds them.
 */
function bms_stream_sort_keys_stored(): bool
{
    static $stored = false;
    if ($stored) {
        return true;
    }
    if (!bms_database_content_enabled() || !bms_database_content_columns_ready()) {
        return false;
    }
    try {
        $stored = (bool)bms_db()->query('SHOW COLUMNS FROM ' . bms_table('posts') . " LIKE 'in_sitemap'")->fetch();
    } catch (Throwable $e) {
        $stored = false;
    }
    return $stored;
}

/**
 * True once migration 0033 has also added the stream_order key, its last
 * step, so lists read in the stored order and may name the key. Only a
 * found key is cached.
 */
function bms_stream_sort_keys_ready(): bool
{
    static $ready = false;
    if ($ready) {
        return true;
    }
    if (!bms_database_content_enabled() || !bms_database_content_columns_ready()) {
        return false;
    }
    try {
        $ready = (bool)bms_db()->query('SHOW INDEX FROM ' . bms_table('posts') . " WHERE Key_name = 'stream_order'")->fetch();
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

/**
 * The query that reads what a key is computed from, for the posts table
 * $table: the row, and the database's own reading of the list it sat in
 * and its place there. The status comparisons use the column's collation,
 * as the lists bms_list_database_content_for_section() read did.
 */
function bms_stream_sort_key_select(string $table): string
{
    return 'SELECT id, author_id, title, slug, status, post_type, description, content_body, content_front_matter, markdown_path, date_published, created_at, updated_at, published_at, scheduled_at, '
        . "CASE WHEN status = 'draft' THEN 0 WHEN status = 'scheduled' THEN 1 ELSE 2 END AS bms_list, "
        . "CASE WHEN status = 'scheduled' THEN COALESCE(scheduled_at, created_at) ELSE COALESCE(published_at, created_at) END AS bms_listed_at "
        . 'FROM ' . $table;
}

/**
 * A post's stored place in the Stream order, from a row of
 * bms_stream_sort_key_select(): [sort_time, sort_file, sort_tie, in_sitemap].
 */
function bms_stream_sort_key(array $row): array
{
    $page = bms_database_row_to_content_page($row);
    // A DATETIME's digits, YYYYMMDDHHMMSS, order as the DATETIME does; a
    // zero date is 0. The list comes first: the drafts' list, 0, ranks
    // highest, as the All tab put it first.
    $listedAt = (int)str_pad(substr((string)preg_replace('/\D+/', '', (string)($row['bms_listed_at'] ?? '')), 0, 14), 14, '0');
    $list = max(0, min(2, (int)($row['bms_list'] ?? 2)));
    return [
        bms_stream_sort_timestamp($page),
        (string)($page['filename'] ?? ''),
        (2 - $list) * 100000000000000 + $listedAt,
        bms_stream_sitemap_lists($page) ? 1 : 0,
    ];
}

/**
 * Whether the sitemap lists a post: as bms_sitemap_each_url() and
 * bms_sitemap_url_entries() decide, by its robots setting, the single-post
 * indexing policy, and its slug.
 */
function bms_stream_sitemap_lists(array $page): bool
{
    require_once __DIR__ . '/sitemap.php';
    $type = bms_is_stream_post($page) ? 'stream' : 'page';
    return bms_sitemap_content_is_indexable($page, $type) && bms_slugify((string)($page['slug'] ?? '')) !== '';
}

/** Store the key of each row of $rows, read with bms_stream_sort_key_select(), in $table. */
function bms_stream_sort_keys_write(PDO $pdo, string $table, array $rows): void
{
    if ($rows === []) {
        return;
    }
    // One statement for the batch: the keys as a derived table, joined to
    // the rows by id. The ids again as a list keep MariaDB 10.6 reading the
    // rows by their primary key rather than scanning the table.
    $values = [];
    $params = [];
    $ids = [];
    foreach ($rows as $row) {
        [$time, $file, $tie, $listed] = bms_stream_sort_key($row);
        $values[] = 'SELECT ? AS id, ? AS sort_time, ? AS sort_file, ? AS sort_tie, ? AS in_sitemap';
        array_push($params, (int)$row['id'], $time, $file, $tie, $listed);
        $ids[] = (int)$row['id'];
    }
    $pdo->prepare('UPDATE ' . $table . ' p INNER JOIN (' . implode(' UNION ALL ', $values) . ') bms_key ON bms_key.id = p.id'
        . ' SET p.sort_time = bms_key.sort_time, p.sort_file = CAST(bms_key.sort_file AS BINARY), p.sort_tie = bms_key.sort_tie, p.in_sitemap = bms_key.in_sitemap'
        . ' WHERE p.id IN (' . implode(', ', $ids) . ')')
        ->execute($params);
}

/**
 * Recompute and store the key of post $id. Every write to a posts row calls
 * this for the row it wrote. If the key cannot be computed it is cleared,
 * so the next list fills it, and the write itself still stands.
 */
function bms_stream_sort_key_refresh(int $id): void
{
    if ($id < 1 || !bms_stream_sort_keys_stored()) {
        return;
    }
    $pdo = bms_db();
    $table = bms_table('posts');
    try {
        $statement = $pdo->prepare(bms_stream_sort_key_select($table) . ' WHERE id = ?');
        $statement->execute([$id]);
        bms_stream_sort_keys_write($pdo, $table, $statement->fetchAll(PDO::FETCH_ASSOC));
    } catch (Throwable $e) {
        error_log('Bonumark Stream could not store the Stream order of post ' . $id . ': ' . $e->getMessage());
        try {
            $pdo->prepare('UPDATE ' . $table . ' SET sort_time = NULL WHERE id = ?')->execute([$id]);
        } catch (Throwable $ignored) {
        }
    }
}

/**
 * Compute and store the key of each post in $table that has none, in
 * batches of $batch rows by id, so a table of any size takes constant
 * memory. Returns how many keys it stored.
 */
function bms_stream_sort_keys_fill(PDO $pdo, string $table, int $batch = 500): int
{
    $statement = $pdo->prepare(bms_stream_sort_key_select($table) . ' WHERE id > ? AND sort_time IS NULL ORDER BY id LIMIT ' . max(1, $batch));
    $stored = 0;
    $after = 0;
    while (true) {
        $statement->execute([$after]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return $stored;
        }
        bms_stream_sort_keys_write($pdo, $table, $rows);
        $stored += count($rows);
        $after = (int)$rows[count($rows) - 1]['id'];
    }
}

/**
 * Migration 0033's PHP step: fill the key of every post that has none, with
 * the settings as the database now holds them.
 */
function bms_stream_sort_keys_migrate(PDO $pdo, string $prefix): void
{
    bms_setting_forget();
    bms_apply_site_timezone();
    bms_stream_sort_keys_fill($pdo, '`' . $prefix . 'posts`');
}

/**
 * Recompute every post's key, after a setting it reads has changed. Every
 * key is cleared first, in one statement, so a request that stops part way,
 * at PHP's time limit say, leaves keys missing rather than wrong, and the
 * next list fills them. PHP's own clock follows the site's timezone.
 */
function bms_stream_sort_keys_refresh_all(): void
{
    if (!bms_stream_sort_keys_stored()) {
        return;
    }
    bms_apply_site_timezone();
    $pdo = bms_db();
    $table = bms_table('posts');
    $pdo->exec('UPDATE ' . $table . ' SET sort_time = NULL');
    bms_stream_sort_keys_fill($pdo, $table);
}

/**
 * Before a list is read, store the key of any Stream Post that has none:
 * one written straight into the database, or one migration 0033 has not
 * reached yet. When every post has its key this is one indexed lookup. A
 * lock keeps two requests from doing the same work; a request that finds
 * it taken reads the list as it stands.
 */
function bms_stream_sort_keys_fill_missing(): void
{
    static $checked = false;
    // The write-path test turns this off, so a write that stores no key is
    // seen rather than filled by the next list.
    if ($checked || defined('BMS_STREAM_SORT_KEYS_NO_FILL') || !bms_stream_sort_keys_ready()) {
        return;
    }
    $checked = true;
    $pdo = bms_db();
    $table = bms_table('posts');
    try {
        if ($pdo->query('SELECT 1 FROM ' . $table . " WHERE post_type = 'stream' AND sort_time IS NULL LIMIT 1")->fetchColumn() === false) {
            return;
        }
        $lock = $pdo->quote('bms_stream_order_' . substr(hash('sha256', (string)(bms_db_config()['name'] ?? '') . '|' . bms_table_prefix()), 0, 24));
        if ((int)$pdo->query('SELECT GET_LOCK(' . $lock . ', 0)')->fetchColumn() !== 1) {
            return;
        }
        try {
            bms_stream_sort_keys_fill($pdo, $table);
        } finally {
            $pdo->query('SELECT RELEASE_LOCK(' . $lock . ')')->fetchAll();
        }
    } catch (Throwable $e) {
        error_log('Bonumark Stream could not fill missing Stream order keys: ' . $e->getMessage());
    }
}

/**
 * Migration 0033's first PHP step. sort_file holds a file name of up to
 * 255 characters, 1,020 bytes, and an index column may take more than 767
 * bytes only in the DYNAMIC or COMPRESSED row format. DYNAMIC has been the
 * default since MySQL 5.7 and MariaDB 10.2; a posts table an older server
 * created as COMPACT or REDUNDANT is rebuilt as DYNAMIC. Its rows do not
 * change.
 */
function bms_stream_sort_keys_prepare_table(PDO $pdo, string $prefix): void
{
    $statement = $pdo->prepare('SELECT ROW_FORMAT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $statement->execute([$prefix . 'posts']);
    if (!in_array(strtolower((string)$statement->fetchColumn()), ['compact', 'redundant'], true)) {
        return;
    }
    // The rebuild copies every row; a zero date that an older server stored
    // would stop it under a strict SQL mode.
    $mode = (string)$pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
    $pdo->exec("SET SESSION sql_mode = ''");
    try {
        $pdo->exec('ALTER TABLE `' . $prefix . 'posts` ROW_FORMAT=DYNAMIC');
    } finally {
        $pdo->prepare('SET SESSION sql_mode = ?')->execute([$mode]);
    }
}
