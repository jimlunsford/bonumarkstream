<?php
/**
 * Stream order: the stored key orders as bms_sort_stream_posts() (Work 52).
 * Needs no database.
 *
 * Lists read their page in SQL, ordered by each post's stored key:
 * sort_time, sort_file, sort_tie, then id, all newest first, or all
 * reversed for oldest first. bms_stream_sort_key() computes the key from
 * a row as bms_stream_sort_key_select() reads it. This checks that ordering
 * rows by their keys, as MySQL and MariaDB compare BIGINT and VARBINARY
 * values, gives exactly the order the lists had before Work 52: each
 * status's rows in the database's order (newest publication, schedule, or
 * creation time first, then id), labeled with that status and sorted by
 * bms_sort_stream_posts(), with Admin -> Content's All tab running the
 * drafts, the scheduled posts, and the published posts in that order before
 * sorting.
 *
 * The rows include posts that tie on time, file names that are prefixes of
 * each other or hold bytes above 0x7F, the same file name in two folders,
 * missing paths, zero dates, and front matter in every form the order
 * reads, then a few hundred random rows drawn from small sets so that ties
 * are common. It also checks that LIKE wildcards in search text are
 * escaped.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require dirname(__DIR__) . '/_bonumark_stream/app/database.php';

$checks = 0;
$failures = [];

function stream_order_expect(bool $condition, string $label): void
{
    global $checks, $failures;
    $checks++;
    if (!$condition) {
        $failures[] = $label;
        fwrite(STDOUT, 'FAIL ' . $label . "\n");
    }
}

/**
 * A row as bms_stream_sort_key_select() reads it, with the database's
 * reading of its list and its place there.
 */
function stream_order_row(int $id, string $status, array $columns, array $front = []): array
{
    $row = array_replace([
        'id' => $id,
        'author_id' => 1,
        'title' => 'Post ' . $id,
        'slug' => 'post-' . $id,
        'status' => $status,
        'post_type' => 'stream',
        'description' => '',
        'content_body' => "\nPost " . $id . ".\n",
        'content_front_matter' => json_encode($front, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        'markdown_path' => 'content/published/post-' . $id . '.md',
        'date_published' => '2024-06-01',
        'created_at' => '2024-05-01 00:00:00',
        'updated_at' => '2024-07-01 00:00:00',
        'published_at' => $status === 'published' ? '2024-06-01 12:00:00' : null,
        'scheduled_at' => null,
    ], $columns);
    $row['bms_list'] = $status === 'draft' ? 0 : ($status === 'scheduled' ? 1 : 2);
    $row['bms_listed_at'] = $status === 'scheduled'
        ? ($row['scheduled_at'] ?? $row['created_at'])
        : ($row['published_at'] ?? $row['created_at']);
    return $row;
}

/** The ids of $rows as a list read them before Work 52. */
function stream_order_before(array $rows, array $statuses, bool $label, bool $oldestFirst): array
{
    $records = [];
    foreach ($statuses as $status) {
        $list = array_values(array_filter($rows, static fn(array $row): bool => $row['status'] === $status));
        // bms_list_database_content_for_section(): newest first, then id.
        usort($list, static fn(array $a, array $b): int => strcmp((string)$b['bms_listed_at'], (string)$a['bms_listed_at']) ?: ((int)$b['id'] <=> (int)$a['id']));
        foreach ($list as $row) {
            $record = bms_database_row_to_content_page($row);
            if ($label) {
                $record['content_status'] = $status;
            }
            $records[] = $record;
        }
    }
    $ids = array_map(static fn(array $record): int => (int)$record['post_id'], bms_sort_stream_posts($records));
    return $oldestFirst ? array_reverse($ids) : $ids;
}

/** The ids of $rows as the database orders them by their stored keys. */
function stream_order_after(array $rows, array $statuses, bool $oldestFirst): array
{
    $keyed = [];
    foreach ($rows as $row) {
        if (in_array($row['status'], $statuses, true)) {
            $keyed[] = [bms_stream_sort_key($row), (int)$row['id']];
        }
    }
    usort($keyed, static function (array $a, array $b) use ($oldestFirst): int {
        // BIGINT, VARBINARY (byte by byte, a prefix first), BIGINT, id.
        $order = ($a[0][0] <=> $b[0][0]) ?: (strcmp($a[0][1], $b[0][1]) <=> 0) ?: ($a[0][2] <=> $b[0][2]) ?: ($a[1] <=> $b[1]);
        return $oldestFirst ? $order : -$order;
    });
    return array_map(static fn(array $entry): int => $entry[1], $keyed);
}

/** Compare every list the lists read: public, each Admin tab, both sorts. */
function stream_order_compare(array $rows, string $name): void
{
    $lists = [
        'Home and the archive' => [['published'], false],
        'Admin All' => [['draft', 'scheduled', 'published'], true],
        'Admin Drafts' => [['draft'], true],
        'Admin Scheduled' => [['scheduled'], true],
        'Admin Published' => [['published'], true],
    ];
    foreach ($lists as $list => [$statuses, $label]) {
        foreach ([false, true] as $oldestFirst) {
            if (!$label && $oldestFirst) {
                continue;
            }
            $before = stream_order_before($rows, $statuses, $label, $oldestFirst);
            $after = stream_order_after($rows, $statuses, $oldestFirst);
            stream_order_expect($before === $after, $name . ': ' . $list . ($oldestFirst ? ', oldest first' : '') . ' orders ' . count($before) . ' posts as before'
                . ($before === $after ? '' : ' (before ' . implode(',', array_slice($before, 0, 12)) . '; stored ' . implode(',', array_slice($after, 0, 12)) . ')'));
        }
    }
}

// Posts that exercise each rule of the order.
$id = 0;
$rows = [];
$add = static function (string $status, array $columns, array $front = []) use (&$id, &$rows): void {
    $rows[] = stream_order_row(++$id, $status, $columns, $front);
};
// Ties on time: file names in byte order, prefixes, bytes above 0x7F.
foreach (['tie-alpha', 'tie-beta', 'tie', 'tie-', 'tie-alphabet', 'café', 'cafe', 'cafz', 'caf😀', 'Zebra', 'zebra'] as $name) {
    $add('published', ['published_at' => '2024-06-05 09:00:00', 'markdown_path' => 'content/published/' . $name . '.md', 'slug' => $name]);
}
$add('published', ['published_at' => '2024-06-05 09:00:00', 'markdown_path' => 'content/published/x', 'slug' => 'x-one']);
$add('published', ['published_at' => '2024-06-05 09:00:00', 'markdown_path' => 'content/published/xy', 'slug' => 'x-two']);
// No path, a folder path, and the same name in two folders.
$add('published', ['published_at' => '2024-06-05 09:00:00', 'markdown_path' => null, 'slug' => 'no-path']);
$add('published', ['published_at' => '2024-06-05 09:00:00', 'markdown_path' => '', 'slug' => 'empty-path']);
$add('published', ['published_at' => '2024-06-05 09:00:00', 'markdown_path' => 'content/published/']);
$add('published', ['published_at' => '2024-06-04 09:00:00', 'markdown_path' => 'content/published/dup.md', 'created_at' => '2024-05-01 00:00:00']);
$add('published', ['published_at' => '2024-06-04 09:00:00', 'markdown_path' => 'content/imported/dup.md', 'created_at' => '2024-05-02 00:00:00']);
// Identical in everything but id.
$add('published', ['published_at' => '2024-06-03 09:00:00', 'markdown_path' => 'content/published/same.md']);
$add('published', ['published_at' => '2024-06-03 09:00:00', 'markdown_path' => 'content/published/same.md']);
// Scheduled times, in the column and in the front matter, in each form.
$add('published', ['published_at' => '2024-06-01 00:30:00', 'scheduled_at' => '2024-06-08 06:00:00'], ['scheduled_at' => '2024-06-08 06:00:00']);
$add('published', ['published_at' => '2024-06-02 00:00:00'], ['scheduled_at' => '2024-06-06T10:00:00Z']);
$add('published', ['published_at' => '2024-06-03 10:00:00'], ['scheduled_at' => ' ']);
$add('published', ['published_at' => '2024-06-03 11:00:00'], ['scheduled_at' => false]);
$add('scheduled', ['published_at' => null, 'scheduled_at' => '2030-01-02 10:00:00'], ['scheduled_at' => '2030-01-02 10:00:00']);
$add('scheduled', ['published_at' => null], ['scheduled_at' => '2030-01-03 10:00:00']);
$add('scheduled', ['published_at' => null], ['stream_created_at' => '2029-12-31 23:00:00']);
// Creation times in each form, and zero dates.
$add('published', ['published_at' => null], ['stream_created_at' => '2024-06-02 09:15:00']);
$add('published', ['published_at' => '0000-00-00 00:00:00', 'date_published' => null]);
$add('draft', ['published_at' => null], ['stream_created_at' => '2024-06-03 08:00:00']);
$add('draft', ['published_at' => null], ['stream_created_at' => '2024-06-04']);
$add('draft', ['published_at' => null], ['stream_created_at' => '2024-06-05T10:00:00']);
$add('draft', ['published_at' => '2024-05-01 10:00:00'], ['stream_created_at' => '']);
$add('draft', ['published_at' => null, 'date_published' => '2024-02-02'], ['stream_created_at' => '']);
$add('draft', ['published_at' => null, 'created_at' => '2024-03-03 03:03:03']);
$add('draft', ['published_at' => null], ['stream_created_at' => 20240101]);
$add('draft', ['published_at' => null, 'created_at' => '0000-00-00 00:00:00'], ['stream_created_at' => '0000-00-00 00:00:00']);
// A draft, a scheduled post, and a published post that tie on time and
// file name: the All tab ran the drafts first.
foreach (['draft', 'scheduled', 'published'] as $status) {
    $add($status, ['published_at' => '2024-06-09 09:00:00', 'scheduled_at' => $status === 'scheduled' ? '2024-06-09 09:00:00' : null, 'markdown_path' => 'content/x/cross.md'], ['stream_created_at' => '2024-06-09 09:00:00']);
}
stream_order_compare($rows, 'Fixture');

// Random posts from small sets, so ties are common.
mt_srand(52);
$times = ['2024-06-01 10:00:00', '2024-06-01 10:00:01', '2024-06-02 10:00:00', '0000-00-00 00:00:00', null];
$names = ['a', 'ab', 'abc', 'b', 'é', 'ée', 'e', '😀', ''];
for ($round = 0; $round < 6; $round++) {
    $id = 0;
    $rows = [];
    for ($index = 0; $index < 300; $index++) {
        $status = ['draft', 'scheduled', 'published'][mt_rand(0, 2)];
        $name = $names[mt_rand(0, count($names) - 1)];
        $front = [];
        if (mt_rand(0, 2) === 0) {
            $front['stream_created_at'] = $times[mt_rand(0, 2)];
        }
        if ($status !== 'draft' && mt_rand(0, 3) === 0) {
            $front['scheduled_at'] = $times[mt_rand(0, 2)];
        }
        $add($status, [
            'published_at' => $times[mt_rand(0, count($times) - 1)],
            'scheduled_at' => $status === 'scheduled' && mt_rand(0, 1) === 0 ? $times[mt_rand(0, 2)] : null,
            'created_at' => $times[mt_rand(0, 2)],
            'markdown_path' => $name === '' ? null : 'content/' . ['published', 'drafts', 'imported'][mt_rand(0, 2)] . '/' . $name . '.md',
        ], $front);
    }
    stream_order_compare($rows, 'Random round ' . ($round + 1));
}

// Search text keeps LIKE's wildcards and the escape character literal.
stream_order_expect(bms_stream_like_escape('100%_!a') === '100!%!_!!a', 'LIKE wildcards and the escape character are escaped');

fwrite(STDOUT, "\nStream order test: " . ($checks - count($failures)) . ' passed, ' . count($failures) . " failed.\n");
exit($failures === [] ? 0 : 1);
