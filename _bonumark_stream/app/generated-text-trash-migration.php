<?php
/**
 * Migration 0037: migration 0036's rule, for the copies of posts kept in
 * Trash.
 *
 * Moving a Stream Post or Page to Trash stores a copy of it in the trash
 * table: its title in a column, and its front matter, which holds the title,
 * the search title, and the meta description, as JSON. Restoring it writes
 * that copy back. Migration 0036 made again, in the posts table, the titles
 * and descriptions a save made from a post's text with the helpers of v0.8.7
 * and earlier, but left these copies as they were, so a post restored from
 * Trash came back with the old ones.
 *
 * Each copy is read with bms_generated_text_changes(), 0036's rule, as it is
 * in generated-text-migration.php: a value is made again only when it equals
 * exactly what v0.8.7's generator makes from the copy's text, and the
 * current generator makes something else. A value the owner wrote, one an
 * import brought, and one made from text edited since stay as they are. So
 * do the slug, every other value of the copy, and every other table.
 */

require_once __DIR__ . '/generated-text-migration.php';

/**
 * A trash row as bms_generated_text_changes() reads a posts row: a Page when
 * restoring it makes a Page, its text and front matter, its title, its meta
 * description, which a copy keeps only in its front matter, and $times, the
 * times of the post it is a copy of, where its row still stands.
 */
function bms_generated_text_trash_post(array $row, array $times): array
{
    $frontMatter = json_decode((string)($row['content_front_matter'] ?? ''), true);
    $frontMatter = is_array($frontMatter) ? $frontMatter : [];
    return [
        'post_type' => in_array((string)($row['original_status'] ?? ''), ['page_draft', 'page_published'], true) ? 'page' : 'stream',
        'title' => $row['title'] ?? null,
        'description' => $frontMatter['description'] ?? null,
        'content_body' => $row['content_body'] ?? null,
        'content_front_matter' => $row['content_front_matter'] ?? null,
    ] + $times;
}

/**
 * What migration 0037's step stores for one row of the trash table: column
 * => value, and the names of the values that change, for its counts. $times
 * are those of the post it is a copy of (bms_generated_text_trash_post());
 * $passedOver as for bms_generated_text_changes().
 *
 * @return array{0:array<string,mixed>,1:list<string>}
 */
function bms_generated_text_trash_changes(array $row, array $times, bool $passedOver = false): array
{
    $changes = bms_generated_text_changes(bms_generated_text_trash_post($row, $times), $passedOver);
    if ($changes === []) {
        return [[], []];
    }
    $before = (string)$row['content_front_matter'];
    $frontMatter = json_decode($before, true);
    $frontMatter = is_array($frontMatter) ? $frontMatter : [];
    $edited = $frontMatter;
    foreach ($changes as $field => $value) {
        // The front matter's title changes with the column when the
        // two are the same; the search title and the description are
        // in the front matter alone.
        $stored = $field === 'title' ? $row['title'] : $frontMatter[$field];
        if (array_key_exists($field, $edited) && $edited[$field] === $stored) {
            $edited[$field] = $value;
        }
    }
    $encoded = $edited !== $frontMatter ? json_encode($edited, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : $before;
    if (!is_string($encoded)) {
        // Front matter that cannot be written again keeps every
        // value, so the title's column keeps its value too.
        return [[], []];
    }
    $set = isset($changes['title']) ? ['title' => $changes['title']] : [];
    if ($encoded !== $before) {
        $set['content_front_matter'] = $encoded;
        $body = (string)$row['content_body'];
        if (hash_equals((string)($row['content_hash'] ?? ''), hash('sha256', $body . "\n" . $before))) {
            $set['content_hash'] = hash('sha256', $body . "\n" . $encoded);
        }
    }
    return [$set, array_keys($changes)];
}

/**
 * Migration 0037's PHP step. Reads the ids of the trash table in batches of
 * $batch, and each copy on its own, so a Trash of any size, holding posts of
 * any length, takes constant memory. It stores in each copy the values
 * bms_generated_text_changes() gives: the title in its column, and the
 * title, search title, and meta description in the front matter, where the
 * copy has them and they equal what the old generator made. The content
 * hash follows the front matter, as moving to Trash computes it, if it
 * matched before. A copy is written only while it is as it was read, as
 * 0036's step writes a post. Repeating it changes nothing more. With
 * $passedOver, as migration 0045 runs it, it changes only what it passed over
 * before. Returns how many values it changed: ['title' => n, 'seo_title' => n, 'description' => n].
 */
function bms_generated_text_migrate_trash(PDO $pdo, string $prefix, int $batch = 500, bool $passedOver = false): array
{
    // The code 0036's step loads, so that the current generator, such as
    // bms_plain_excerpt() for a Page, reads a copy as it reads a post.
    require_once __DIR__ . '/sitemap.php';
    bms_setting_forget();
    bms_apply_site_timezone();

    $table = '`' . $prefix . 'trash`';
    $ids = $pdo->prepare('SELECT id FROM ' . $table . ' WHERE id > ? ORDER BY id LIMIT ' . max(1, $batch));
    $one = $pdo->prepare('SELECT id, post_id, title, original_status, content_body, content_front_matter, content_hash FROM ' . $table . ' WHERE id = ?');
    $read = static function (int $id) use ($one): ?array {
        $one->execute([$id]);
        $row = $one->fetch(PDO::FETCH_ASSOC);
        $one->closeCursor();
        return is_array($row) ? $row : null;
    };
    $post = $pdo->prepare('SELECT date_published, created_at, published_at, scheduled_at FROM `' . $prefix . 'posts` WHERE id = ?');
    $changes = static function (array $row) use ($post, $passedOver): array {
        $post->execute([(int)$row['post_id']]);
        $times = $post->fetch(PDO::FETCH_ASSOC);
        $post->closeCursor();
        return bms_generated_text_trash_changes($row, is_array($times) ? $times : [], $passedOver);
    };
    $counts = ['title' => 0, 'seo_title' => 0, 'description' => 0];
    $after = 0;
    while (true) {
        $ids->execute([$after]);
        $page = $ids->fetchAll(PDO::FETCH_COLUMN);
        if ($page === []) {
            return $counts;
        }
        foreach ($page as $id) {
            $after = (int)$id;
            bms_generated_text_store_changes($pdo, $table, $read($after), $changes, $read, $counts);
        }
    }
}
