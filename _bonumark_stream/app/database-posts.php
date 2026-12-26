<?php

/**
 * A post's row and its terms: writing a post's metadata and terms from its
 * document, and changing its body. database.php loads this file.
 */

require_once __DIR__ . '/database.php';

function bms_sync_stream_metadata(array $page, string $section, string $filename, ?int $authorId = null): void
{
    bms_sync_post_metadata($page, $section, $filename, $authorId, 'stream');
}

/**
 * Write a Stream Post's or a Page's ($postType) posts row and terms from its
 * parsed document. Every install since migration 0001 has the content
 * columns, and bms_upsert_database_content() writes the whole post. Without
 * them only the row's metadata is written: a Stream Post found by its slug
 * and status keeps its slug, and is a draft unless it is in published; a
 * Page found by its file and status takes the document's slug, and is filed
 * under Page with no tags.
 */
function bms_sync_post_metadata(array $page, string $section, string $filename, ?int $authorId, string $postType): void
{
    if (!bms_is_installed()) {
        return;
    }

    if (bms_database_content_columns_ready()) {
        bms_upsert_database_content($page, $section, $filename, $authorId);
        return;
    }

    $isPage = $postType === 'page';
    if ($isPage) {
        $status = str_contains($section, 'published') ? 'published' : 'draft';
        $section = $status === 'published' ? 'pages/published' : 'pages/drafts';
    } else {
        $status = $section === 'published' ? 'published' : 'draft';
    }
    $markdownPath = 'content/' . $section . '/' . basename($filename);
    $htmlPath = $status === 'published'
        ? trim($isPage ? bms_page_relative_directory_for_page($page) : bms_stream_relative_directory_for_post($page), '/') . '/index.html'
        : null;
    $contentHash = hash('sha256', (string)($page['raw'] ?? ''));
    $category = $isPage ? 'Page' : (string)($page['category'] ?? 'Uncategorized');
    $categorySlug = $isPage ? 'page' : (string)($page['category_slug'] ?? bms_slugify($category));

    $pdo = bms_db();
    if ($isPage) {
        $stmt = $pdo->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE markdown_path = :markdown_path AND status = :status AND post_type = :post_type LIMIT 1');
        $stmt->execute(['markdown_path' => $markdownPath, 'status' => $status, 'post_type' => 'page']);
        $existing = $stmt->fetch();
        $existing = is_array($existing) ? $existing : null;
    } else {
        $existing = bms_find_post_by_slug_status((string)$page['slug'], $status);
    }

    if ($authorId === null && $existing) {
        $existingAuthorId = (int)($existing['author_id'] ?? 0);
        $authorId = $existingAuthorId > 0 ? $existingAuthorId : null;
    }

    if ($authorId === null) {
        $pathAuthorId = bms_content_author_id_for_file($section, $filename);
        $authorId = $pathAuthorId !== null ? $pathAuthorId : null;
    }

    if ($authorId === null && !$existing) {
        $authorId = bms_current_user_id();
    }

    $values = [
        'author_id' => $authorId,
        'title' => (string)$page['title'],
        'slug' => (string)$page['slug'],
        'post_type' => $isPage ? 'page' : 'stream',
        'description' => (string)($page['description'] ?? ''),
        'category' => $category,
        'category_slug' => $categorySlug,
        'markdown_path' => $markdownPath,
        'html_path' => $htmlPath,
        'date_published' => (string)($page['date'] ?? date('Y-m-d')),
        'content_hash' => $contentHash,
    ];
    if ($existing) {
        if (!$isPage) {
            unset($values['slug']);
        }
        $stmt = $pdo->prepare('UPDATE ' . bms_table('posts') . ' SET author_id = COALESCE(:author_id, author_id), title = :title, ' . ($isPage ? 'slug = :slug, ' : '') . 'post_type = :post_type, description = :description, category = :category, category_slug = :category_slug, markdown_path = :markdown_path, html_path = :html_path, date_published = :date_published, content_hash = :content_hash, updated_at = NOW(), published_at = CASE WHEN :published_status = \'published\' THEN COALESCE(published_at, NOW()) ELSE published_at END WHERE id = :id');
        $stmt->execute($values + ['published_status' => $status, 'id' => (int)$existing['id']]);
        $postId = (int)$existing['id'];
    } else {
        $stmt = $pdo->prepare('INSERT INTO ' . bms_table('posts') . ' (author_id, title, slug, status, post_type, description, category, category_slug, markdown_path, html_path, date_published, content_hash, created_at, updated_at, published_at) VALUES (:author_id, :title, :slug, :status, :post_type, :description, :category, :category_slug, :markdown_path, :html_path, :date_published, :content_hash, NOW(), NOW(), :published_at)');
        $stmt->execute($values + ['status' => $status, 'published_at' => $status === 'published' ? gmdate('Y-m-d H:i:s') : null]);
        $postId = (int)$pdo->lastInsertId();
    }
    bms_stream_sort_key_refresh($postId);

    bms_sync_post_terms($postId, $isPage ? array_replace($page, ['category' => 'Page', 'tags' => []]) : $page);
}

/**
 * The columns of a posts row its content is read from
 * (bms_database_row_to_content_page()): a write conditioned on the row it
 * was planned from compares each of them, byte for byte.
 */
const BMS_POST_CONTENT_COLUMNS = ['title', 'slug', 'status', 'post_type', 'description', 'category', 'date_published', 'published_at', 'created_at', 'scheduled_at', 'content_front_matter', 'content_body'];

/** The post changed after the row a write was planned from was read, so nothing was written. */
final class BmsStreamPostChanged extends RuntimeException
{
}

/**
 * The Stream's Quick edit: $body in place of the text of the published
 * Stream Post $held, in one write. Its title, search title and description
 * follow the text while they are still what the site made
 * (bms_stream_values_made_again()), and its link card goes with its link
 * (bms_link_preview_stays()). Everything else stays: its own title, its
 * address, its status and dates, its media, its place, its author, its pin,
 * its likes and comments. Returns the post as it is stored now, or $held
 * when nothing changes.
 */
function bms_stream_quick_edit_post(array $held, string $body): array
{
    require_once __DIR__ . '/link-preview.php';
    $values = bms_stream_values_made_again($held, $held, $body);
    if (!bms_link_preview_stays($held, $body)) {
        $values += array_fill_keys(BMS_LINK_PREVIEW_FIELDS, '');
    }
    if ($values === [] && $body === trim((string)$held['body'])) {
        return $held;
    }
    bms_record_revision_from_page($held, 'published', (string)$held['filename'], (int)$held['author_id'] > 0 ? (int)$held['author_id'] : null);
    return bms_update_stream_post_body($held, $body, ['values' => $values]);
}

/**
 * Update only the Markdown body of an existing database-first Stream Post,
 * and, with it, the values in 'values'.
 *
 * $options: 'source' names the change for publication handlers ('quick_edit'
 * by default). 'values' holds a new title, seo_title or description to store
 * with the body, as the Stream's Quick edit gives those the site made, the
 * fields of the link card where that one goes, and, for a post that was never
 * public, a new slug, as Recovery gives (bms_values_made_from_body()); every
 * other field stays untouched. 'exact' => true stores $body byte for byte,
 * without the line-ending and whitespace clean-up Quick edit's text gets, as
 * Link recovery does so a restore changes only an address. 'unchanged' is the
 * posts row $body was planned from: the body is then written only while the
 * post still holds exactly what that row held, in every column its content
 * is read from, so an edit saved after the row was read is never written
 * over; otherwise nothing is written and BmsStreamPostChanged is thrown.
 */
function bms_update_stream_post_body(array $page, string $body, array $options = []): array
{
    if ((string)($page['post_type'] ?? $page['content_type'] ?? 'stream') !== 'stream') {
        throw new RuntimeException('Stream post could not be updated.');
    }
    return bms_update_post_body($page, $body, $options);
}

/**
 * bms_update_stream_post_body() for a Stream Post or a Page: Link Recovery
 * and Editor Recovery restore either through it. A Page's change is sent to
 * no publication handler, as a Page's save sends none.
 */
function bms_update_post_body(array $page, string $body, array $options = []): array
{
    if (!bms_is_installed() || !bms_database_content_columns_ready()) {
        throw new RuntimeException('Database-first content is unavailable.');
    }

    $postId = (int)($page['post_id'] ?? 0);
    $postType = (string)($page['post_type'] ?? $page['content_type'] ?? 'stream');
    $label = $postType === 'page' ? 'Page' : 'Stream post';
    if ($postId < 1 || !in_array($postType, ['stream', 'page'], true)) {
        throw new RuntimeException('Stream post could not be updated.');
    }
    $unchanged = $options['unchanged'] ?? null;
    if ($unchanged !== null && (!is_array($unchanged) || !array_key_exists('content_body', $unchanged) || (int)($unchanged['id'] ?? 0) !== $postId)) {
        throw new InvalidArgumentException('unchanged must be the posts row of this post.');
    }

    $exact = !empty($options['exact']);
    if (!$exact) {
        $body = str_replace(["\r\n", "\r"], "\n", $body);
        $body = trim($body);
    }
    if (strlen($body) > 1024 * 1024 * 2) {
        throw new RuntimeException($label . ' text is too large. Keep it under 2 MB.');
    }

    $updated = $page;
    $updated['body'] = $body;
    $frontMatter = is_array($updated['front_matter'] ?? null) ? $updated['front_matter'] : [];
    // The title, the description and the slug are in columns of their own,
    // and the front matter keeps a copy of each, where a save wrote one.
    $values = array_intersect_key((array)($options['values'] ?? []), ['title' => true, 'seo_title' => true, 'description' => true, 'slug' => true] + array_fill_keys(BMS_LINK_PREVIEW_FIELDS, true));
    foreach ($values as $field => $value) {
        $updated[$field] = (string)$value;
        if ($field === 'seo_title' || array_key_exists($field, $frontMatter)) {
            $frontMatter[$field] = (string)$value;
        }
    }
    $updated['front_matter'] = $frontMatter;
    $updated['raw'] = bms_database_content_raw($updated);
    $encodedFrontMatter = json_encode($frontMatter, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($values !== [] && !is_string($encodedFrontMatter)) {
        throw new RuntimeException($label . ' could not be updated.');
    }
    $contentHash = hash('sha256', $body . "\n" . (is_string($encodedFrontMatter) ? $encodedFrontMatter : ''));

    $sql = 'UPDATE ' . bms_table('posts') . ' SET content_body = :content_body, content_hash = :content_hash, ' . ($values !== [] ? 'title = :title, description = :description, content_front_matter = :content_front_matter, ' : '') . (isset($values['slug']) ? 'slug = :slug, markdown_path = :markdown_path, ' : '') . 'updated_at = NOW() WHERE id = :id AND post_type = :post_type';
    $parameters = [
        'content_body' => $body,
        'content_hash' => $contentHash,
        'id' => $postId,
        'post_type' => $postType,
    ];
    if ($values !== []) {
        $parameters += ['title' => (string)$updated['title'], 'description' => (string)$updated['description'], 'content_front_matter' => $encodedFrontMatter];
    }
    if (isset($values['slug'])) {
        $updated['filename'] = bms_database_content_filename_for_page($updated);
        $parameters += ['slug' => $updated['slug'], 'markdown_path' => 'content/' . (string)$page['section'] . '/' . $updated['filename']];
    }
    if ($unchanged !== null) {
        foreach (BMS_POST_CONTENT_COLUMNS as $index => $column) {
            if (array_key_exists($column, $unchanged)) {
                $sql .= ' AND CAST(' . $column . ' AS BINARY) <=> CAST(:unchanged_' . $index . ' AS BINARY)';
                $parameters['unchanged_' . $index] = $unchanged[$column] === null ? null : (string)$unchanged[$column];
            }
        }
    }
    $stmt = bms_db()->prepare($sql);
    $stmt->execute($parameters);
    $before = (string)($page['body'] ?? '');
    if ($stmt->rowCount() < 1 && ($values !== [] || ($exact ? $before : trim($before)) !== $body)) {
        if ($unchanged !== null) {
            throw new BmsStreamPostChanged('The post changed after it was read, so nothing was written.');
        }
        throw new RuntimeException($label . ' could not be updated.');
    }
    bms_stream_sort_key_refresh($postId);

    $updated['content_hash'] = $contentHash;
    $updated['updated_at'] = gmdate('Y-m-d H:i:s');
    if ($postType === 'stream') {
        bms_dispatch_publication_transition($page, $updated, ['source' => (string)($options['source'] ?? 'quick_edit')]);
    }
    return $updated;
}

function bms_sync_page_metadata(array $page, string $section, string $filename, ?int $authorId = null): void
{
    bms_sync_post_metadata($page, $section, $filename, $authorId, 'page');
}

/**
 * Give the post with $postId its category and tags. A save comes here after
 * bms_stream_sort_key_refresh(), which holds the sitemap edition's row until
 * the save is stored: two saves at once then add their terms one after the
 * other, and neither waits for a term while the other waits for one of its.
 */
function bms_sync_post_terms(int $postId, array $page): void
{
    $pdo = bms_db();
    $delete = $pdo->prepare('DELETE FROM ' . bms_table('post_terms') . ' WHERE post_id = :post_id');
    if ($delete === false || !$delete->execute(['post_id' => $postId])) {
        throw new RuntimeException('Post term associations could not be cleared.');
    }

    $category = trim((string)($page['category'] ?? 'Uncategorized')) ?: 'Uncategorized';
    $categoryId = bms_get_or_create_term('category', $category);
    $stmt = $pdo->prepare('INSERT IGNORE INTO ' . bms_table('post_terms') . ' (post_id, term_id, is_primary) VALUES (:post_id, :term_id, 1)');
    if ($stmt === false || !$stmt->execute(['post_id' => $postId, 'term_id' => $categoryId])) {
        throw new RuntimeException('The category association could not be saved.');
    }

    foreach (($page['tags'] ?? []) as $tag) {
        $tag = trim((string)$tag);
        if ($tag === '') {
            continue;
        }
        $tagId = bms_get_or_create_term('tag', $tag);
        $stmt = $pdo->prepare('INSERT IGNORE INTO ' . bms_table('post_terms') . ' (post_id, term_id, is_primary) VALUES (:post_id, :term_id, 0)');
        if ($stmt === false || !$stmt->execute(['post_id' => $postId, 'term_id' => $tagId])) {
            throw new RuntimeException('A tag association could not be saved.');
        }
    }
}

/** $name as the names of two terms are compared: its letters in one case, in any script. */
function bms_term_name_key(string $name): string
{
    return function_exists('mb_convert_case') ? mb_convert_case($name, MB_CASE_FOLD_SIMPLE, 'UTF-8') : strtolower($name);
}

/**
 * The id of the category or tag $name, added when there is none yet. It is
 * found by its name, ignoring letter case, and never by its slug alone: C++
 * and C# both make the slug c. Names are compared here, not by the
 * database, which takes Café as Cafe and any two emoji as equal.
 *
 * A name keeps the slug bms_slug_text() makes of it while that is free, and
 * gets -2, -3 and so on when other names have it. One without a Latin letter
 * or digit gets a slug made from the name, the same each time. Earlier
 * versions gave such a name untitled-<date>-<time>, another one each time: a
 * term stored with one is found too.
 */
function bms_get_or_create_term(string $type, string $name): int
{
    $pdo = bms_db();
    $key = bms_term_name_key($name);
    $base = bms_slug_text($name);
    // The id of the term $where finds, 0 when it has another name, and null when there is none.
    $find = static function (string $where, int|string $value) use ($pdo, $type, $key): ?int {
        $stmt = $pdo->prepare('SELECT id, name FROM ' . bms_table('terms') . ' WHERE term_type = ? AND ' . $where);
        if ($stmt === false || !$stmt->execute([$type, $value])) {
            throw new RuntimeException('The term could not be looked up.');
        }
        $terms = $stmt->fetchAll();
        if ($stmt->errorCode() !== '00000') {
            throw new RuntimeException('The term lookup did not complete.');
        }
        foreach ($terms as $term) {
            if (bms_term_name_key((string)$term['name']) === $key) {
                return (int)$term['id'];
            }
        }
        return $terms === [] ? null : 0;
    };
    if ($base === '') {
        $base = 'term-' . substr(hash('sha256', $key), 0, 16);
        $id = $find("slug LIKE 'untitled-%' AND name = ? ORDER BY id", $name);
        if ($id !== null && $id > 0) {
            return $id;
        }
    }
    for ($number = 1; ; $number++) {
        $end = $number > 1 ? '-' . $number : '';
        $slug = rtrim(substr($base, 0, 190 - strlen($end)), '-') . $end;
        $id = $find('slug = ?', $slug);
        if ($id === null) {
            // A save at the same moment can have taken the slug since, for
            // this name or for another one: this transaction's lookup doesn't
            // see that term. The insert then answers with its id, and holds
            // it, so its name is read.
            $stmt = $pdo->prepare('INSERT INTO ' . bms_table('terms') . ' (term_type, name, slug, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW()) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)');
            if ($stmt === false || !$stmt->execute([$type, $name, $slug]) || ($id = (int)$pdo->lastInsertId()) < 1) {
                throw new RuntimeException('The term could not be created.');
            }
            if ($stmt->rowCount() !== 1) {
                $id = $find('id = ? FOR UPDATE', $id);
            }
        }
        if ($id !== null && $id > 0) {
            return $id;
        }
    }
}

/** Delete the posts row with $postId and its terms. */
function bms_delete_post_metadata_by_id(int $postId): void
{
    if (!bms_is_installed() || $postId < 1) {
        return;
    }
    bms_db()->prepare('DELETE FROM ' . bms_table('post_terms') . ' WHERE post_id = :post_id')->execute(['post_id' => $postId]);
    bms_db()->prepare('DELETE FROM ' . bms_table('posts') . ' WHERE id = :id')->execute(['id' => $postId]);
    bms_sitemap_changed();
}
