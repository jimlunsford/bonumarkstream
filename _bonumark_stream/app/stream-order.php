<?php
/**
 * Stream Post lists read from the database one page at a time.
 *
 * Home, the Stream archive, the feeds, search, the sitemap, and Admin ->
 * Content used to load every Stream Post of a status into PHP and sort them
 * with bms_sort_stream_posts(). They now ask the database for the posts they
 * show, in the same order, and for COUNT(*) where they need a total.
 *
 * The order. bms_sort_stream_posts() sorts by bms_stream_sort_timestamp(),
 * newest first, then by file name, from the last byte value down, and keeps
 * the database's order (bms_list_database_content_for_section()) for posts
 * that tie on both. The SQL here computes the same timestamp:
 *
 * - The scheduled time of a scheduled or published post (scheduled_at, or
 *   the front matter's scheduled_at when the column is empty) is read on the
 *   UTC clock.
 * - Otherwise a published post's published_at is read on the UTC clock from
 *   the v0.5.23 storage cutover on, and on the site's clock before it.
 * - Otherwise the post's creation time (front matter stream_created_at, else
 *   published_at, else created_at; its date when stream_created_at is
 *   empty and it has no published_at) is read on PHP's default clock, which
 *   is the site's.
 *
 * MySQL and MariaDB do not reliably know a zone's daylight saving rules, and
 * PHP resolves a local time that a clock change skips or repeats in its own
 * way. So PHP supplies the rules: bms_stream_order_local_pieces() asks PHP
 * where the UTC offset it applies to a local time changes, and the SQL
 * subtracts the offset of the piece a value falls in.
 *
 * SQL reads only values it reads exactly as PHP does: DATETIME and DATE
 * columns from the year 1000 on, and front matter strings written as
 * 2024-06-01 09:30:00 or 2024-06-01. A post with any other value, such as an
 * ISO 8601 string, a zero date, or front matter MySQL cannot parse, or with
 * no Markdown path to take its file name from, is irregular: PHP computes
 * its timestamp and file name with bms_stream_sort_timestamp() as before,
 * and the query receives them as JSON. Bonumark writes none; a site usually
 * has none.
 */

/** The clocks a reading names: UTC, the site's, and PHP's default. */
const BMS_STREAM_CLOCK_UTC = 0;
const BMS_STREAM_CLOCK_SITE = 1;
const BMS_STREAM_CLOCK_DEFAULT = 2;
/** Seconds from the year 1 to 1970, which keeps every encoded reading positive. */
const BMS_STREAM_CLOCK_BIAS = 62135596800;

/** Statuses a Stream Post list can hold, in the order Admin -> Content lists them. */
function bms_stream_order_statuses(): array
{
    return ['draft', 'scheduled', 'published'];
}

/** Seconds since the epoch of a DATETIME or DATE expression read on the UTC clock. */
function bms_stream_order_epoch_sql(string $expression): string
{
    return "TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', " . $expression . ')';
}

/** True for a stored DATETIME or DATE that PHP reads as the same clock time. */
function bms_stream_order_regular_sql(string $expression): string
{
    return '(' . $expression . " >= '1000-01-01' AND MONTH(" . $expression . ') > 0 AND DAYOFMONTH(' . $expression . ') > 0)';
}

/**
 * True for a string written as 2024-06-01 09:30:00 that names a real time,
 * which PHP and SQL read the same way.
 */
function bms_stream_order_canonical_datetime_sql(string $string): string
{
    $value = 'CAST(' . $string . ' AS DATETIME)';
    return '(CAST(DATE_FORMAT(' . $value . ", '%Y-%m-%d %H:%i:%s') AS BINARY) = CAST(" . $string . ' AS BINARY) AND ' . bms_stream_order_regular_sql($value) . ')';
}

/** True for a string written as 2024-06-01 that names a real date. */
function bms_stream_order_canonical_date_sql(string $string): string
{
    $value = 'CAST(' . $string . ' AS DATE)';
    return '(CAST(DATE_FORMAT(' . $value . ", '%Y-%m-%d') AS BINARY) = CAST(" . $string . ' AS BINARY) AND ' . bms_stream_order_regular_sql($value) . ')';
}

/**
 * True when PHP finds no scheduled time in a post's front matter, decided
 * from its bytes without parsing it. Bonumark writes "scheduled_at":"" for
 * every post that has none. With no \u escape in the text a key reads as
 * written, so when the bytes scheduled_at appear nowhere, or once, in
 * "scheduled_at":"", the key is absent or empty to json_decode(), whether or
 * not the text is valid JSON.
 */
function bms_stream_order_no_scheduled_time_sql(string $alias): string
{
    $text = 'CAST(' . $alias . '.content_front_matter AS BINARY)';
    return '(LOCATE(X\'5C75\', ' . $text . ') = 0 AND (LOCATE(\'scheduled_at\', ' . $text . ') = 0'
        . ' OR (LOCATE(\'"scheduled_at":""\', ' . $text . ') > 0 AND LOCATE(\'scheduled_at\', ' . $text . ', LOCATE(\'scheduled_at\', ' . $text . ') + 1) = 0)))';
}

/**
 * The JSON type and the unquoted string of one front matter key, NULL when
 * the front matter is not valid JSON. MySQL refuses JSON_EXTRACT() on text
 * that is not JSON, so every use is guarded. These run only for the posts
 * that reach them in bms_stream_order_reading_sql().
 *
 * @return array{type:string,string:string}
 */
function bms_stream_order_front_matter_sql(string $alias, string $key): array
{
    $frontMatter = $alias . '.content_front_matter';
    $value = 'JSON_EXTRACT(' . $frontMatter . ", '$." . $key . "')";
    return [
        'type' => '(CASE WHEN JSON_VALID(' . $frontMatter . ') = 1 THEN JSON_TYPE(' . $value . ') END)',
        'string' => '(CASE WHEN JSON_VALID(' . $frontMatter . ') = 1 THEN JSON_UNQUOTE(' . $value . ') END)',
    ];
}

/**
 * How SQL reads a post's sort timestamp, as one integer: the clock time in
 * seconds since the epoch, read as if it were UTC, plus BMS_STREAM_CLOCK_BIAS,
 * times 4, plus the clock that reads it (BMS_STREAM_CLOCK_*). NULL leaves the
 * post to PHP. The CASE follows bms_stream_sort_timestamp() over the record
 * that bms_database_row_to_content_page() builds, branch by branch. The first
 * two branches settle most posts from columns alone.
 */
function bms_stream_order_reading_sql(string $alias, string $cutover): string
{
    // The cutover is written into the SQL; bms_stream_published_at_utc_cutover()
    // returns only this form.
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $cutover) !== 1) {
        $cutover = '1970-01-01 00:00:00';
    }
    $published = 'CAST(' . $alias . ".status AS BINARY) = 'published'";
    $scheduledOrPublished = '(' . $published . ' OR CAST(' . $alias . ".status AS BINARY) = 'scheduled')";
    $frontMatter = $alias . '.content_front_matter';
    // Front matter that MySQL cannot parse may still be an array to PHP.
    $unreadable = '(' . $frontMatter . ' IS NOT NULL AND LENGTH(' . $frontMatter . ') > 0 AND JSON_VALID(' . $frontMatter . ') = 0)';
    $scheduled = bms_stream_order_front_matter_sql($alias, 'scheduled_at');
    $created = bms_stream_order_front_matter_sql($alias, 'stream_created_at');
    $scheduledColumn = $alias . '.scheduled_at';
    $publishedColumn = $alias . '.published_at';
    $createdColumn = $alias . '.created_at';
    $dateColumn = $alias . '.date_published';
    $irregular = ['class' => 'NULL', 'arg' => 'NULL'];

    // Front matter strings the SQL reads; NULL leaves the post to PHP.
    $frontMatterTime = static function (string $string, int $class): array {
        return [
            'class' => 'CASE WHEN ' . bms_stream_order_canonical_datetime_sql($string) . ' THEN ' . $class
                . ' WHEN ' . bms_stream_order_canonical_date_sql($string) . ' THEN ' . $class . ' END',
            'arg' => 'CASE WHEN ' . bms_stream_order_canonical_datetime_sql($string) . ' THEN CAST(' . $string . ' AS DATETIME)'
                . ' WHEN ' . bms_stream_order_canonical_date_sql($string) . ' THEN CAST(CAST(' . $string . ' AS DATE) AS DATETIME) END',
        ];
    };
    $columnTime = static function (string $column, int $class): array {
        return [
            'class' => 'CASE WHEN ' . bms_stream_order_regular_sql($column) . ' THEN ' . $class . ' END',
            'arg' => 'CAST(' . $column . ' AS DATETIME)',
        ];
    };
    $publishedTime = [
        'class' => 'CASE WHEN ' . bms_stream_order_regular_sql($publishedColumn) . ' THEN CASE WHEN ' . $publishedColumn . " >= '" . $cutover . "' THEN " . BMS_STREAM_CLOCK_UTC . ' ELSE ' . BMS_STREAM_CLOCK_SITE . ' END END',
        'arg' => 'CAST(' . $publishedColumn . ' AS DATETIME)',
    ];
    // A post whose stream_created_at is an empty string sorts by its
    // published_at, else by its date: date_published, else created_at's date.
    $dateTime = [
        'class' => 'CASE WHEN ' . bms_stream_order_regular_sql($dateColumn) . ' THEN ' . BMS_STREAM_CLOCK_DEFAULT
            . ' WHEN (' . $dateColumn . ' IS NULL OR CAST(' . $dateColumn . " AS CHAR) = '0000-00-00') AND " . bms_stream_order_regular_sql($createdColumn) . ' THEN ' . BMS_STREAM_CLOCK_DEFAULT . ' END',
        'arg' => 'CASE WHEN ' . bms_stream_order_regular_sql($dateColumn) . ' THEN CAST(' . $dateColumn . ' AS DATETIME)'
            . ' ELSE CAST(DATE(' . $createdColumn . ') AS DATETIME) END',
    ];

    $branches = [
        // A scheduled time: the column, else the front matter.
        [$scheduledOrPublished . ' AND ' . $scheduledColumn . ' IS NOT NULL', $columnTime($scheduledColumn, BMS_STREAM_CLOCK_UTC)],
        [$published . ' AND ' . $publishedColumn . ' IS NOT NULL AND ' . bms_stream_order_no_scheduled_time_sql($alias), $publishedTime],
        [$scheduledOrPublished . ' AND ' . $unreadable, $irregular],
        [$scheduledOrPublished . ' AND ' . $scheduled['type'] . " = 'STRING' AND " . $scheduled['string'] . " <> ''", $frontMatterTime($scheduled['string'], BMS_STREAM_CLOCK_UTC)],
        [$scheduledOrPublished . ' AND ' . $scheduled['type'] . " NOT IN ('NULL', 'STRING')", $irregular],
        // A published time.
        [$published . ' AND ' . $publishedColumn . ' IS NOT NULL', $publishedTime],
        // The creation time.
        [$unreadable, $irregular],
        [$created['type'] . " = 'STRING' AND " . $created['string'] . " <> ''", $frontMatterTime($created['string'], BMS_STREAM_CLOCK_DEFAULT)],
        [$created['type'] . " = 'STRING' AND " . $publishedColumn . ' IS NOT NULL', $columnTime($publishedColumn, BMS_STREAM_CLOCK_DEFAULT)],
        [$created['type'] . " = 'STRING'", $dateTime],
        [$created['type'] . " NOT IN ('NULL', 'STRING')", $irregular],
        [$publishedColumn . ' IS NOT NULL', $columnTime($publishedColumn, BMS_STREAM_CLOCK_DEFAULT)],
    ];
    $branches[] = ['1 = 1', $columnTime($createdColumn, BMS_STREAM_CLOCK_DEFAULT)];
    $sql = 'CASE';
    foreach ($branches as [$condition, $reading]) {
        $sql .= ' WHEN ' . $condition . ' THEN ' . ($reading['class'] === 'NULL' ? 'NULL'
            : '(' . bms_stream_order_epoch_sql($reading['arg']) . ' + ' . BMS_STREAM_CLOCK_BIAS . ') * 4 + (' . $reading['class'] . ')');
    }
    return $sql . ' END';
}

/**
 * The file name bms_database_row_to_content_page() gives a post: the last
 * part of its Markdown path. NULL when it has none, which leaves the post to
 * PHP's fallback name.
 */
function bms_stream_order_file_sql(string $alias): string
{
    $base = 'SUBSTRING_INDEX(TRIM(TRAILING ' . "'/'" . ' FROM ' . $alias . ".markdown_path), '/', -1)";
    return 'CASE WHEN ' . $base . " IN ('', '.') THEN NULL ELSE " . $base . ' END';
}

/**
 * The order bms_list_database_content_for_section() returned a section in,
 * which settles posts that tie on timestamp and file name.
 */
function bms_stream_order_database_sql(string $alias): string
{
    return 'CASE WHEN ' . $alias . ".status = 'scheduled' THEN COALESCE(" . $alias . '.scheduled_at, ' . $alias . '.created_at) ELSE COALESCE(' . $alias . '.published_at, ' . $alias . '.created_at) END';
}

/** The offset PHP applies to the local time $local (seconds, read as UTC) in $timezone. */
function bms_stream_order_applied_offset(DateTimeZone $timezone, int $local): int
{
    return $local - (new DateTimeImmutable(gmdate('Y-m-d H:i:s', $local), $timezone))->getTimestamp();
}

/**
 * The pieces of $timezone's local clock between the local times $from and
 * $to (seconds, read as UTC), each as [its first second, the UTC offset PHP
 * applies to it]. The first piece starts at PHP_INT_MIN.
 *
 * PHP reads a local time with timelib, which resolves a time that a clock
 * change skips or repeats by looking up offsets at nearby instants, so the
 * points where the applied offset changes lie near each transition but not
 * always on it. Every point that can matter is tried, and between two
 * points that differ a binary search finds the second where the change is.
 *
 * @return list<array{0:int,1:int}>
 */
function bms_stream_order_local_pieces(DateTimeZone $timezone, int $from, int $to): array
{
    static $cache = [];
    $cacheKey = $timezone->getName() . '|' . $from . '|' . $to;
    if (isset($cache[$cacheKey])) {
        return $cache[$cacheKey];
    }
    $margin = 172800;
    $transitions = $timezone->getTransitions($from - $margin, $to + $margin);
    if (!is_array($transitions) || count($transitions) < 2) {
        return $cache[$cacheKey] = [[PHP_INT_MIN, bms_stream_order_applied_offset($timezone, $from)]];
    }
    $offsets = array_map(static fn(array $transition): int => (int)$transition['offset'], $transitions);
    $points = [$from - $margin => true, $to + $margin => true];
    $count = count($transitions);
    for ($index = 1; $index < $count; $index++) {
        $instant = (int)$transitions[$index]['ts'];
        $near = array_slice($offsets, max(0, $index - 2), min($count, $index + 2) - max(0, $index - 2));
        $points[$instant] = true;
        foreach ($near as $first) {
            $points[$instant + $first] = true;
            foreach ($near as $second) {
                $points[$instant + $first - $second] = true;
                $points[$instant + $first + $second] = true;
            }
        }
    }
    $points = array_keys($points);
    sort($points);

    $pieces = [];
    $add = static function (int $start, int $offset) use (&$pieces): void {
        if ($pieces === [] || $pieces[count($pieces) - 1][1] !== $offset) {
            $pieces[] = [$pieces === [] ? PHP_INT_MIN : $start, $offset];
        }
    };
    $last = count($points) - 1;
    for ($index = 0; $index < $last; $index++) {
        $start = $points[$index];
        $end = $points[$index + 1];
        $offset = bms_stream_order_applied_offset($timezone, $start);
        $add($start, $offset);
        while ($start < $end - 1) {
            $middle = intdiv($start + $end - 1, 2);
            if (bms_stream_order_applied_offset($timezone, $end - 1) === $offset && bms_stream_order_applied_offset($timezone, $middle) === $offset) {
                break;
            }
            $low = $start;
            $high = bms_stream_order_applied_offset($timezone, $middle) === $offset ? $end - 1 : $middle;
            while ($high - $low > 1) {
                $probe = intdiv($low + $high, 2);
                if (bms_stream_order_applied_offset($timezone, $probe) === $offset) {
                    $low = $probe;
                } else {
                    $high = $probe;
                }
            }
            $start = $high;
            $offset = bms_stream_order_applied_offset($timezone, $start);
            $add($start, $offset);
        }
    }
    return $cache[$cacheKey] = $pieces;
}

/** The offset PHP applies to $local according to $pieces. */
function bms_stream_order_piece_offset(array $pieces, int $local): int
{
    $offset = $pieces[0][1];
    foreach ($pieces as [$start, $pieceOffset]) {
        if ($local < $start) {
            break;
        }
        $offset = $pieceOffset;
    }
    return $offset;
}

/**
 * SQL for the offset PHP applies to the reading $expression of clock $clock,
 * as a binary search over $pieces, comparing encoded readings.
 */
function bms_stream_order_offset_sql(string $expression, array $pieces, int $clock, int $low = 0, ?int $high = null): string
{
    $high = $high ?? count($pieces) - 1;
    if ($low >= $high) {
        return (string)$pieces[$low][1];
    }
    $middle = intdiv($low + $high + 1, 2);
    $boundary = ($pieces[$middle][0] + BMS_STREAM_CLOCK_BIAS) * 4 + $clock;
    return 'CASE WHEN ' . $expression . ' < ' . $boundary . ' THEN '
        . bms_stream_order_offset_sql($expression, $pieces, $clock, $low, $middle - 1) . ' ELSE '
        . bms_stream_order_offset_sql($expression, $pieces, $clock, $middle, $high) . ' END';
}

/**
 * The time zones and the cutover the order reads with, as PHP would read
 * them now.
 */
function bms_stream_order_clocks(): array
{
    return [
        'cutover' => bms_stream_published_at_utc_cutover(),
        'site' => bms_site_timezone(),
        'default' => new DateTimeZone(date_default_timezone_get()),
    ];
}

/**
 * A query for one list of Stream Posts. Options:
 *
 * - statuses: list of 'draft', 'scheduled', 'published' (default published)
 * - main_stream: leave out replies to remote posts, as Home and the archive do
 * - search: the public search text, matched as bms_stream_search_sql() says
 * - admin_search: the Admin -> Content search text
 * - pinned: only pinned published posts, newest pin first (Admin -> Pinned)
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

/**
 * The derived table of one list: each post's id, its reading (bms_x, see
 * bms_stream_order_reading_sql()), its file name, and the database order
 * that settles ties. LIMIT keeps MySQL and MariaDB from merging it into the
 * query around it, so each reading is computed once.
 */
function bms_stream_query_keys_sql(array $filters, array $clocks): string
{
    $rank = "CASE WHEN p.status = 'draft' THEN 0 WHEN p.status = 'scheduled' THEN 1 ELSE 2 END";
    return 'SELECT p.id, ' . bms_stream_order_reading_sql('p', (string)$clocks['cutover']) . ' AS bms_x, '
        . bms_stream_order_file_sql('p') . ' AS bms_file, ' . $rank . ' AS bms_rank, '
        . bms_stream_order_database_sql('p') . ' AS bms_tie, p.pinned_at AS bms_pinned_at '
        . 'FROM ' . bms_table('posts') . ' p WHERE ' . $filters['where'] . ' LIMIT 18446744073709551615';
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
 * What the ordered query of a list needs first: its size, the range of
 * clock times read on the site's and PHP's default clock, and how many posts
 * are irregular (null: the ordered query counts them).
 *
 * A list whose posts are all published with a published time reads only
 * the UTC and site clocks, and this asks only columns: the site-clock range
 * of every published time before the cutover covers the posts that read it.
 * Any other list is read in full by bms_stream_query_summary().
 *
 * @return array{total:int,irregular:?int,site:?array,default:?array}
 */
function bms_stream_query_plan(array $filters, array $clocks, PDO $pdo): array
{
    $epoch = bms_stream_order_epoch_sql('p.published_at');
    $sitePublished = "CAST(p.status AS BINARY) = 'published' AND " . bms_stream_order_regular_sql('p.published_at')
        . " AND p.published_at < '" . $clocks['cutover'] . "'";
    $sql = 'SELECT COUNT(*) AS total, '
        . "COALESCE(SUM(CASE WHEN CAST(p.status AS BINARY) = 'published' AND p.published_at IS NOT NULL THEN 0 ELSE 1 END), 0) AS other, "
        . 'MIN(CASE WHEN ' . $sitePublished . ' THEN ' . $epoch . ' END) AS site_min, MAX(CASE WHEN ' . $sitePublished . ' THEN ' . $epoch . ' END) AS site_max '
        . 'FROM ' . bms_table('posts') . ' p WHERE ' . $filters['where'];
    $statement = $pdo->prepare($sql);
    bms_stream_query_execute($statement, $sql, $filters['params']);
    $row = $statement->fetch(PDO::FETCH_ASSOC) ?: [];
    if ((int)($row['other'] ?? 0) > 0) {
        return bms_stream_query_summary($filters, $clocks, $pdo);
    }
    return [
        'total' => (int)($row['total'] ?? 0),
        'irregular' => null,
        'site' => isset($row['site_min']) ? [(int)$row['site_min'], (int)$row['site_max']] : null,
        'default' => null,
    ];
}

/**
 * The size of a list read in full: how many posts are irregular, and the
 * range of clock times to read on each local clock.
 *
 * @return array{total:int,irregular:?int,site:?array,default:?array}
 */
function bms_stream_query_summary(array $filters, array $clocks, ?PDO $pdo = null): array
{
    $pdo = $pdo ?? bms_db();
    $local = 'k.bms_x DIV 4 - ' . BMS_STREAM_CLOCK_BIAS;
    $range = static function (int $clock) use ($local): string {
        return 'MIN(CASE WHEN k.bms_x MOD 4 = ' . $clock . ' THEN ' . $local . ' END), MAX(CASE WHEN k.bms_x MOD 4 = ' . $clock . ' THEN ' . $local . ' END)';
    };
    $sql = 'SELECT COUNT(*) AS total, COALESCE(SUM(CASE WHEN k.bms_x IS NULL OR k.bms_file IS NULL THEN 1 ELSE 0 END), 0) AS irregular, '
        . $range(BMS_STREAM_CLOCK_SITE) . ', ' . $range(BMS_STREAM_CLOCK_DEFAULT) . ' '
        . 'FROM (' . bms_stream_query_keys_sql($filters, $clocks) . ') k';
    $statement = $pdo->prepare($sql);
    bms_stream_query_execute($statement, $sql, $filters['params']);
    $row = $statement->fetch(PDO::FETCH_NUM) ?: [];
    return [
        'total' => (int)($row[0] ?? 0),
        'irregular' => (int)($row[1] ?? 0),
        'site' => isset($row[2]) ? [(int)$row[2], (int)$row[3]] : null,
        'default' => isset($row[4]) ? [(int)$row[4], (int)$row[5]] : null,
    ];
}

/**
 * The timestamps and file names PHP computes for the irregular posts of a
 * list, as the JSON the ordered query joins: [[id, timestamp, file], ...].
 */
function bms_stream_query_irregular_json(array $filters, array $clocks, ?PDO $pdo = null): string
{
    $pdo = $pdo ?? bms_db();
    $sql = 'SELECT p.id, p.status, p.post_type, p.slug, p.title, p.markdown_path, p.scheduled_at, p.published_at, p.created_at, p.updated_at, p.date_published, p.content_front_matter '
        . 'FROM ' . bms_table('posts') . ' p INNER JOIN (' . bms_stream_query_keys_sql($filters, $clocks) . ') k ON k.id = p.id '
        . 'WHERE k.bms_x IS NULL OR k.bms_file IS NULL';
    $statement = $pdo->prepare($sql);
    bms_stream_query_execute($statement, $sql, $filters['params']);
    $keys = [];
    while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
        $page = bms_database_row_to_content_page($row);
        $keys[] = [(int)$row['id'], bms_stream_sort_timestamp($page), (string)($page['filename'] ?? '')];
    }
    return json_encode($keys, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]';
}

/**
 * SQL for the sort timestamp of the derived table row k: its clock time,
 * less the offset PHP applies on a local clock over the range the plan
 * found. NULL for a post the plan did not expect, which the ordered query
 * then counts as irregular.
 */
function bms_stream_query_timestamp_sql(array $plan, array $clocks): string
{
    $local = 'k.bms_x DIV 4 - ' . BMS_STREAM_CLOCK_BIAS;
    $sql = 'CASE k.bms_x MOD 4 WHEN ' . BMS_STREAM_CLOCK_UTC . ' THEN ' . $local;
    foreach ([BMS_STREAM_CLOCK_SITE => 'site', BMS_STREAM_CLOCK_DEFAULT => 'default'] as $clock => $name) {
        if ($plan[$name] !== null) {
            $pieces = bms_stream_order_local_pieces($clocks[$name], $plan[$name][0], $plan[$name][1]);
            $sql .= ' WHEN ' . $clock . ' THEN ' . $local . ' - (' . bms_stream_order_offset_sql('k.bms_x', $pieces, $clock) . ')';
        }
    }
    return $sql . ' END';
}

/**
 * The ordered query of a list: SELECT clause $select over the derived table
 * k (joined to posts p when $joinPosts), in the order bms_sort_stream_posts()
 * gives, or for the Pinned tab newest pin first. When the plan has not
 * counted the irregular posts, or the list, every row carries the count as
 * bms_irregular, or bms_total.
 *
 * @return array{sql:string,params:array<string,mixed>}
 */
function bms_stream_query_ordered_sql(array $filters, array $options, array $plan, array $clocks, string $irregularJson, string $select, bool $joinPosts): array
{
    $params = $filters['params'];
    $timestamp = bms_stream_query_timestamp_sql($plan, $clocks);
    $file = 'CAST(k.bms_file AS BINARY)';
    $join = '';
    if ($irregularJson !== '' && $irregularJson !== '[]') {
        $join = " LEFT JOIN JSON_TABLE(:bms_irregular, '$[*]' COLUMNS (id BIGINT PATH '$[0]', sort_time BIGINT PATH '$[1]', file_name VARCHAR(1024) PATH '$[2]')) bms_irregular ON bms_irregular.id = k.id";
        $timestamp = 'COALESCE(bms_irregular.sort_time, ' . $timestamp . ')';
        $file = 'COALESCE(CAST(bms_irregular.file_name AS BINARY), ' . $file . ')';
        $params['bms_irregular'] = $irregularJson;
    }
    if ($plan['irregular'] === null && empty($options['pinned'])) {
        $select .= ', SUM(CASE WHEN (' . $timestamp . ') IS NULL OR (' . $file . ') IS NULL THEN 1 ELSE 0 END) OVER () AS bms_irregular';
    }
    if ($plan['total'] === null) {
        $select .= ', COUNT(*) OVER () AS bms_total';
    }
    $sql = 'SELECT ' . $select . ' FROM (' . bms_stream_query_keys_sql($filters, $clocks) . ') k' . $join;
    if ($joinPosts) {
        $sql .= ' INNER JOIN ' . bms_table('posts') . ' p ON p.id = k.id';
    }
    if (!empty($options['pinned'])) {
        // Admin -> Pinned: newest pin first, posts pinned at the same moment
        // in the published order.
        return ['sql' => $sql . ' ORDER BY k.bms_pinned_at DESC, k.bms_tie DESC, k.id DESC', 'params' => $params];
    }
    $direction = !empty($options['oldest_first']) ? 'ASC' : 'DESC';
    $reverse = $direction === 'DESC' ? 'ASC' : 'DESC';
    $sql .= ' ORDER BY ' . $timestamp . ' ' . $direction . ', ' . $file . ' ' . $direction
        . ', k.bms_rank ' . $reverse . ', k.bms_tie ' . $direction . ', k.id ' . $direction;
    return ['sql' => $sql, 'params' => $params];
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
 * Run the ordered query of a list with $suffix (LIMIT and OFFSET), and
 * again with PHP's timestamps for irregular posts when it finds any, handing
 * each row to $row until it returns false. Returns the size of the list
 * when the query counted it (the plan did not), else the plan's; null when
 * the query counted it but returned no row.
 */
function bms_stream_query_run(array $filters, array $options, array $plan, array $clocks, string $select, bool $joinPosts, string $suffix, PDO $pdo, callable $row): ?int
{
    $irregular = '';
    if (($plan['irregular'] ?? 0) > 0 && empty($options['pinned'])) {
        $irregular = bms_stream_query_irregular_json($filters, $clocks);
    }
    for ($attempt = 0; $attempt < 2; $attempt++) {
        $query = bms_stream_query_ordered_sql($filters, $options, $plan, $clocks, $irregular, $select, $joinPosts);
        $statement = $pdo->prepare($query['sql'] . $suffix);
        bms_stream_query_execute($statement, $query['sql'], $query['params']);
        $first = $statement->fetch(PDO::FETCH_ASSOC);
        if ($first !== false && (int)($first['bms_irregular'] ?? 0) > 0 && $plan['irregular'] === null) {
            // The list holds posts only PHP reads: ask PHP for them, then read
            // the list again in the order they take.
            $statement->closeCursor();
            $plan['irregular'] = (int)$first['bms_irregular'];
            $irregular = bms_stream_query_irregular_json($filters, $clocks);
            continue;
        }
        $total = $plan['total'] ?? ($first !== false ? (int)$first['bms_total'] : null);
        for ($current = $first; $current !== false; $current = $statement->fetch(PDO::FETCH_ASSOC)) {
            unset($current['bms_irregular'], $current['bms_total']);
            if ($row($current) === false) {
                break;
            }
        }
        $statement->closeCursor();
        return $total;
    }
    return $plan['total'];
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
        $pdo = bms_db();
        $clocks = bms_stream_order_clocks();
        $filters = bms_stream_query_filters($options);
        // Matching search text reads every post's text, so a search plans
        // from the posts it searches, without the text, and the ordered
        // query matches the text once and counts the results.
        $searching = trim((string)($options['search'] ?? '')) !== '' || (string)($options['admin_search'] ?? '') !== '';
        $plan = bms_stream_query_plan($searching ? bms_stream_query_filters(array_diff_key($options, ['search' => true, 'admin_search' => true])) : $filters, $clocks, $pdo);
        if ($searching) {
            $plan['total'] = null;
        }
        if ($offsetFor !== null) {
            // Until a search has counted its results, any page may exist; 2^52
            // is past every page and still exact as a float.
            $offset = (int)$offsetFor($plan['total'] ?? (1 << 52));
        }
        if ($plan['total'] === 0 || ($limit !== null && $limit < 1) || ($plan['total'] !== null && $offset >= $plan['total'])) {
            return ['total' => (int)$plan['total'], 'pages' => []];
        }
        $ranks = [];
        $read = static function (int $offset) use ($filters, $options, $plan, $clocks, $limit, $pdo, &$ranks): array {
            $suffix = $limit !== null ? ' LIMIT ' . max(0, $limit) . ' OFFSET ' . max(0, $offset)
                : ($offset > 0 ? ' LIMIT 18446744073709551615 OFFSET ' . $offset : '');
            $ids = [];
            $total = bms_stream_query_run($filters, $options, $plan, $clocks, 'k.id, k.bms_rank', false, $suffix, $pdo, static function (array $row) use (&$ids, &$ranks): void {
                $ids[] = (int)$row['id'];
                $ranks[(int)$row['id']] = (int)$row['bms_rank'];
            });
            return [$total, $ids];
        };
        [$total, $ids] = $read($offset);
        if ($total === null) {
            // Nothing at this offset: count the results, and when the offset
            // is past them, read the page the archive would show instead.
            $total = $offset > 0 ? bms_stream_query_count($options) : 0;
            if ($total > 0 && $offsetFor !== null) {
                [, $ids] = $read((int)$offsetFor($total));
            }
        }
        $pages = bms_stream_records_by_id($ids);
        if (!empty($options['label_status'])) {
            // As Admin -> Content labels each post: by the status list the
            // database returned it in.
            $statuses = bms_stream_order_statuses();
            foreach ($pages as $index => $page) {
                $pages[$index]['content_status'] = $statuses[$ranks[(int)$page['post_id']] ?? 0] ?? 'draft';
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
 * connection, until it returns false. Returns how many posts the list holds.
 *
 * @param list<string> $columns
 */
function bms_stream_query_each(array $options, array $columns, callable $callback): int
{
    if (!bms_database_content_enabled() || !bms_database_content_columns_ready()) {
        return 0;
    }
    $clocks = bms_stream_order_clocks();
    $filters = bms_stream_query_filters($options);
    $plan = bms_stream_query_plan($filters, $clocks, bms_db());
    if ($plan['total'] === 0) {
        return 0;
    }
    $select = implode(', ', array_map(static fn(string $column): string => $column === '*' ? 'p.*' : 'p.' . preg_replace('/[^a-z_]/', '', $column), $columns));
    $pdo = bms_stream_unbuffered_db();
    try {
        bms_stream_query_run($filters, $options, $plan, $clocks, $select, true, '', $pdo, $callback);
    } finally {
        $pdo = null;
    }
    return $plan['total'];
}
