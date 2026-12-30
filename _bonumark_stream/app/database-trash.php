<?php

/**
 * Trash: recording what moves to Trash, listing it, restoring it and
 * deleting it for good. database.php loads this file.
 */

require_once __DIR__ . '/database.php';

function bms_record_trashed_content(array $page, string $originalStatus, string $originalFilename, string $trashFilename, string $trashPath = ''): void
{
    if (!bms_is_installed()) {
        return;
    }
    $normalizedStatus = in_array($originalStatus, ['published', 'scheduled'], true) ? $originalStatus : 'draft';
    $originalSection = $normalizedStatus === 'published' ? 'published' : ($normalizedStatus === 'scheduled' ? 'scheduled' : 'drafts');
    $originalAuthorId = bms_content_author_id_for_file($originalSection, $originalFilename);
    if ($originalAuthorId === null && (int)($page['author_id'] ?? 0) > 0) {
        $originalAuthorId = (int)$page['author_id'];
    }
    $frontMatter = bms_content_front_matter_for_database($page);
    $frontMatterJson = json_encode($frontMatter, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $body = (string)($page['body'] ?? '');
    $hash = hash('sha256', $body . "\n" . ($frontMatterJson ?: '{}'));
    $virtualPath = trim($trashPath) !== ''
        ? str_replace(rtrim(bms_root_path(), '/\\') . '/', '', $trashPath)
        : 'content/trash/' . basename($trashFilename ?: (date('Ymd-His') . '-' . $normalizedStatus . '-' . bms_database_content_filename_for_page($page)));
    $postId = (int)($page['post_id'] ?? $page['id'] ?? 0);

    // The record keeps the post's text and its id: without them the post
    // could not be brought back, so a record that can't hold them is an error,
    // and the post stays where it is (bms_delete_content_file()).
    $stmt = bms_db()->prepare('INSERT INTO ' . bms_table('trash') . ' (post_id, title, slug, original_status, original_filename, trash_filename, markdown_path, post_type, content_body, content_front_matter, content_source, content_hash, original_author_id, deleted_by, deleted_at) VALUES (:post_id, :title, :slug, :original_status, :original_filename, :trash_filename, :markdown_path, :post_type, :content_body, :content_front_matter, :content_source, :content_hash, :original_author_id, :deleted_by, NOW())');
    $stmt->execute([
        'post_id' => $postId > 0 ? $postId : null,
        'title' => (string)($page['title'] ?? 'Untitled'),
        'slug' => (string)($page['slug'] ?? bms_slugify((string)($page['title'] ?? 'untitled'))),
        'original_status' => $normalizedStatus,
        'original_filename' => basename($originalFilename),
        'trash_filename' => basename($trashFilename),
        'markdown_path' => $virtualPath,
        'post_type' => 'stream',
        'content_body' => $body,
        'content_front_matter' => $frontMatterJson ?: '{}',
        'content_source' => 'database',
        'content_hash' => $hash,
        'original_author_id' => $originalAuthorId,
        'deleted_by' => bms_current_user_id(),
    ]);
}

function bms_trash_row_to_content_page(array $row, string $postType = 'stream'): array
{
    $frontMatter = [];
    $encoded = (string)($row['content_front_matter'] ?? '');
    if ($encoded !== '') {
        $decoded = json_decode($encoded, true);
        if (is_array($decoded)) {
            $frontMatter = $decoded;
        }
    }
    $body = (string)($row['content_body'] ?? '');
    $postType = $postType === 'page' ? 'page' : 'stream';
    return [
        'title' => (string)($row['title'] ?? ($postType === 'page' ? 'Untitled Page' : 'Untitled')),
        'slug' => (string)($row['slug'] ?? ''),
        'status' => (string)($row['original_status'] ?? 'draft'),
        'content_type' => $postType,
        'post_type' => $postType,
        'date' => substr((string)($row['deleted_at'] ?? date('Y-m-d')), 0, 10),
        'description' => (string)($frontMatter['description'] ?? ''),
        'category' => $postType === 'page' ? 'Page' : 'Stream',
        'tags' => [],
        'body' => $body,
        'front_matter' => $frontMatter,
        'featured_media' => (string)($frontMatter['featured_media'] ?? ''),
        'media_gallery' => bms_normalize_media_gallery($frontMatter['media_gallery'] ?? [], (string)($frontMatter['featured_media'] ?? '')),
        'stream_created_at' => (string)($frontMatter['stream_created_at'] ?? ''),
        'seo_title' => (string)($frontMatter['seo_title'] ?? ''),
        'robots' => (string)($frontMatter['robots'] ?? ''),
    ];
}

function bms_list_trash_items(): array
{
    if (!bms_is_installed()) {
        return [];
    }
    try {
        $stmt = bms_db()->query('SELECT t.*, u.display_name AS deleted_by_name FROM ' . bms_table('trash') . ' t LEFT JOIN ' . bms_table('users') . ' u ON u.id = t.deleted_by WHERE t.original_status NOT IN (\'page_draft\', \'page_published\') ORDER BY t.deleted_at DESC, t.id DESC');
        $rows = $stmt->fetchAll() ?: [];
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_list_trash_items', $e);
        return [];
    }

    return array_map('bms_trash_list_item', $rows);
}

/** One Trash row as Admin -> Content lists it. */
function bms_trash_list_item(array $row): array
{
    $parsed = bms_trash_row_to_content_page($row, 'stream');
    return array_replace($parsed, [
        'trash_id' => (int)$row['id'],
        'title' => (string)($parsed['title'] ?? $row['title'] ?? 'Untitled'),
        'slug' => (string)($parsed['slug'] ?? $row['slug'] ?? ''),
        'filename' => (string)$row['trash_filename'],
        'original_filename' => (string)$row['original_filename'],
        'original_status' => (string)$row['original_status'],
        'content_status' => 'trash',
        'section' => 'trash',
        'path' => bms_root_path((string)($row['markdown_path'] ?? '')),
        'deleted_at' => (string)$row['deleted_at'],
        'author_id' => (int)($row['original_author_id'] ?? 0),
        'original_author_id' => (int)($row['original_author_id'] ?? 0),
        'deleted_by' => (int)($row['deleted_by'] ?? 0),
        'deleted_by_name' => (string)($row['deleted_by_name'] ?? ''),
        'date' => (string)($parsed['date'] ?? substr((string)$row['deleted_at'], 0, 10)),
        'category' => 'Stream',
        'tags' => [],
        'content_storage' => 'database-trash',
    ]);
}

/**
 * The Stream Post Trash filter of bms_list_trash_items(), with the Admin ->
 * Content search over the fields that list searches: title, front matter
 * description, body, and slug.
 *
 * @return array{where:string,params:array<string,mixed>}
 */
function bms_trash_query_filters(string $adminSearch): array
{
    $where = "t.original_status NOT IN ('page_draft', 'page_published')";
    $params = [];
    if ($adminSearch !== '') {
        $description = 'CASE WHEN JSON_VALID(t.content_front_matter) = 1 AND JSON_TYPE(JSON_EXTRACT(t.content_front_matter, \'$.description\')) = \'STRING\''
            . ' THEN JSON_UNQUOTE(JSON_EXTRACT(t.content_front_matter, \'$.description\')) ELSE \'\' END';
        $where .= ' AND ' . bms_admin_content_search_sql("CONCAT(t.title, ' ', " . $description . ", ' ', COALESCE(t.content_body, ''), ' ', t.slug)");
        $params['bms_admin_search'] = bms_stream_like_escape(strtolower($adminSearch));
    }
    return ['where' => $where, 'params' => $params];
}

/** How many Stream Posts are in Trash, as bms_list_trash_items() lists them. */
function bms_trash_count(string $adminSearch = ''): int
{
    if (!bms_is_installed()) {
        return 0;
    }
    try {
        $filters = bms_trash_query_filters($adminSearch);
        $statement = bms_db()->prepare('SELECT COUNT(*) FROM ' . bms_table('trash') . ' t WHERE ' . $filters['where']);
        $statement->execute($filters['params']);
        return max(0, (int)$statement->fetchColumn());
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_trash_count', $e);
        return 0;
    }
}

/**
 * One page of Trash as Admin -> Content lists it: latest deletion first, or
 * earliest first, items deleted at the same moment by newest id either way,
 * as the list sorted them. A page past the last shows the last page.
 *
 * @return array{total:int,page:int,total_pages:int,items:list<array>}
 */
function bms_trash_query_page(string $adminSearch, bool $oldestFirst, int $perPage, int $pageNumber): array
{
    $perPage = max(1, $perPage);
    $total = bms_trash_count($adminSearch);
    $totalPages = max(1, (int)ceil($total / $perPage));
    $pageNumber = min($totalPages, max(1, $pageNumber));
    $items = [];
    if ($total > 0) {
        try {
            $filters = bms_trash_query_filters($adminSearch);
            $statement = bms_db()->prepare('SELECT t.*, u.display_name AS deleted_by_name FROM ' . bms_table('trash') . ' t LEFT JOIN ' . bms_table('users') . ' u ON u.id = t.deleted_by WHERE ' . $filters['where']
                . ' ORDER BY t.deleted_at ' . ($oldestFirst ? 'ASC' : 'DESC') . ', t.id DESC LIMIT ' . $perPage . ' OFFSET ' . (($pageNumber - 1) * $perPage));
            $statement->execute($filters['params']);
            $items = array_map('bms_trash_list_item', $statement->fetchAll() ?: []);
        } catch (Throwable $e) {
            bms_log_lookup_failure('bms_trash_query_page', $e);
            $items = [];
        }
    }
    return ['total' => $total, 'page' => $pageNumber, 'total_pages' => $totalPages, 'items' => $items];
}

/**
 * The Stream Post in Trash that had $slug, other than the one with the id
 * $exceptPostId: its row, with that slug, or null. Its Trash record holds
 * the slug, not its row (bms_slug_in_trash()).
 */
function bms_trashed_post_with_slug(string $slug, int $exceptPostId = 0): ?array
{
    $statement = bms_db()->prepare('SELECT p.id, p.title, t.slug, p.status, p.post_type, p.content_body FROM ' . bms_table('trash') . ' t INNER JOIN ' . bms_table('posts')
        . " p ON p.id = t.post_id AND p.post_type = 'stream' AND p.status = 'trash' WHERE t.slug = :slug AND p.id <> :except_id ORDER BY p.id LIMIT 1");
    $statement->execute(['slug' => bms_slugify($slug), 'except_id' => max(0, $exceptPostId)]);
    $row = $statement->fetch();
    return is_array($row) ? $row : null;
}

function bms_get_trash_item(int $id): ?array
{
    if (!bms_is_installed()) {
        return null;
    }
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('trash') . ' WHERE id = :id AND original_status NOT IN (\'page_draft\', \'page_published\') LIMIT 1');
    $stmt->execute(['id' => $id]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

/**
 * Whether $scheduledAt, the time a scheduled post is stored with, has come,
 * on the database's clock: the one that says which scheduled posts are due
 * (bms_run_due_scheduled_posts()). No time at all never comes.
 */
function bms_scheduled_time_has_passed(string $scheduledAt): bool
{
    if (trim($scheduledAt) === '') {
        return false;
    }
    $statement = bms_db()->prepare('SELECT CAST(:scheduled_at AS DATETIME) <= UTC_TIMESTAMP()');
    $statement->execute(['scheduled_at' => trim($scheduledAt)]);
    return (int)$statement->fetchColumn() === 1;
}

/**
 * What Admin says about the posts of $restored, each as
 * bms_restore_trash_item() returned it, that came back as drafts because
 * their scheduled time had passed: which posts, and each one's time. ''
 * when there are none.
 */
function bms_restored_past_schedule_notice(array $restored): string
{
    $passed = array_values(array_filter($restored, static fn(array $page): bool => (string)($page['scheduled_time_passed'] ?? '') !== ''));
    if ($passed === []) {
        return '';
    }
    $name = static fn(array $page): string => '“' . bms_post_name_for_message($page) . '”';
    $time = static fn(array $page): string => bms_format_scheduled_datetime((string)$page['scheduled_time_passed']);
    if (count($passed) === 1) {
        return $name($passed[0]) . ' came back as a draft because its scheduled time, ' . $time($passed[0]) . ', has passed. Publish it, or schedule it for a new time.';
    }
    return count($passed) . ' came back as drafts because their scheduled times have passed: '
        . implode('; ', array_map(static fn(array $page): string => $name($page) . ', ' . $time($page), $passed))
        . '. Publish them, or schedule them for new times.';
}

/**
 * Thrown when a post or a Page that was to be restored or deleted for good
 * is no longer in Trash: another Restore or Delete came first.
 */
final class BmsNotInTrash extends RuntimeException
{
}

/** What a Restore or a Delete for good says that another one came before. $what is 'post' or 'Page'. */
function bms_not_in_trash_message(string $what): string
{
    return 'This ' . $what . ' is no longer in Trash: it was restored or deleted for good meanwhile. Nothing was done to it here.';
}

/**
 * The Trash record $id and its post's row, both held until the transaction
 * ends (bms_content_transaction()). Restore and each way of deleting for
 * good take them so. When two of these meet, the one that comes second finds
 * the record gone: BmsNotInTrash is thrown, before anything is written. The
 * row is [] when the record has no post, as after that was lost in an
 * earlier version.
 *
 * @return array{0:array,1:array}
 */
function bms_hold_trash_item(int $id): array
{
    $record = bms_db()->prepare('SELECT * FROM ' . bms_table('trash') . " WHERE id = :id AND original_status NOT IN ('page_draft', 'page_published') FOR UPDATE");
    $record->execute(['id' => $id]);
    $item = $record->fetch();
    if (!is_array($item)) {
        throw new BmsNotInTrash(bms_not_in_trash_message('post'));
    }
    $post = bms_db()->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE id = :id FOR UPDATE');
    $post->execute(['id' => (int)($item['post_id'] ?? 0)]);
    return [$item, $post->fetch() ?: []];
}

/**
 * Bring a Stream Post back from Trash as it was: published, scheduled for
 * the time it was scheduled for, or a draft. A scheduled post whose time
 * passed while it was in Trash would go out at the next visit, so it comes
 * back as a draft, and scheduled_time_passed holds that time; otherwise it
 * is ''. The post is refused while another post has its slug in the status
 * it comes back in. Its row and its Trash record change together or not at
 * all (bms_hold_trash_item()).
 */
function bms_restore_trash_item(int $id): array
{
    return bms_content_transaction(static fn(): array => bms_restore_held_trash_item(...bms_hold_trash_item($id)));
}

/** Bring back the Stream Post of the Trash record $item, whose row is $row, for bms_restore_trash_item(). */
function bms_restore_held_trash_item(array $item, array $row): array
{
    $page = bms_trash_row_to_content_page($item, 'stream');
    $originalStatus = (string)($item['original_status'] ?? 'draft');
    $status = in_array($originalStatus, ['published', 'scheduled'], true) ? $originalStatus : 'draft';
    $scheduledAt = $status === 'scheduled' ? (string)($page['front_matter']['scheduled_at'] ?? '') : '';
    $timePassed = bms_scheduled_time_has_passed($scheduledAt) ? $scheduledAt : '';
    if ($timePassed !== '') {
        $status = 'draft';
    }
    $section = $status === 'published' ? 'published' : ($status === 'scheduled' ? 'scheduled' : 'drafts');
    $restored = bms_database_content_page_for_status($page, $status, 'stream');
    $filename = basename((string)($item['original_filename'] ?: bms_database_content_filename_for_page($restored)));
    $slug = bms_slugify((string)($restored['slug'] ?? pathinfo($filename, PATHINFO_FILENAME)));
    $linkedPostId = (int)($item['post_id'] ?? 0);
    if ($row !== [] && (string)$row['status'] !== 'trash') {
        throw new BmsNotInTrash(bms_not_in_trash_message('post'));
    }
    $conflict = bms_find_database_content_by_slug_status($slug, $status, 'stream');
    if ($conflict && (int)($conflict['post_id'] ?? $conflict['id'] ?? 0) !== $linkedPostId) {
        throw new RuntimeException('A ' . ($status === 'published' ? 'published stream post' : ($status === 'scheduled' ? 'scheduled stream post' : 'draft')) . ' already uses this slug. Rename or remove it first.');
    }
    $holder = bms_stream_slug_blocker($slug, $status, $linkedPostId);
    if ($holder !== null) {
        throw new RuntimeException(bms_stream_slug_blocker_message($holder));
    }
    if ($linkedPostId > 0) {
        if ((string)($row['post_type'] ?? '') !== 'stream') {
            throw new RuntimeException('The trashed post identity is unavailable.');
        }
        $restored['post_id'] = $linkedPostId;
        $restored['id'] = $linkedPostId;
    }
    $originalAuthorId = (int)($item['original_author_id'] ?? 0);
    bms_sync_stream_metadata($restored, $section, $filename, $originalAuthorId > 0 ? $originalAuthorId : null);
    bms_db()->prepare('DELETE FROM ' . bms_table('trash') . ' WHERE id = :id')->execute(['id' => (int)$item['id']]);
    return $restored + ['filename' => $filename, 'restored_status' => $status, 'scheduled_time_passed' => $timePassed];
}

/**
 * Delete the Stream Post of the Trash record $id for good: its row and its
 * tags, with the record, together or not at all, and only while it is in
 * Trash (bms_hold_trash_item()). Returns the record. A record whose post is
 * elsewhere, as an earlier version could leave one, goes alone, and the
 * message says so. A file kept beside the record goes last, once the rows
 * are gone.
 */
function bms_delete_trash_item_permanently(int $id): array
{
    [$item, $elsewhere] = bms_content_transaction(static function () use ($id): array {
        [$item, $row] = bms_hold_trash_item($id);
        $pdo = bms_db();
        $elsewhere = $row !== [] && (string)$row['status'] !== 'trash';
        if ($row !== [] && !$elsewhere) {
            $postId = (int)$row['id'];
            bms_activitypub_ensure_tombstone_before_permanent_delete($postId);
            $pdo->prepare('DELETE FROM ' . bms_table('post_terms') . ' WHERE post_id = :post_id')->execute(['post_id' => $postId]);
            $pdo->prepare('DELETE FROM ' . bms_table('posts') . ' WHERE id = :id')->execute(['id' => $postId]);
        }
        $pdo->prepare('DELETE FROM ' . bms_table('trash') . ' WHERE id = :id')->execute(['id' => $id]);
        return [$item, $elsewhere];
    });
    bms_delete_trash_item_file($item);
    if ($elsewhere) {
        throw new BmsNotInTrash('This post is no longer in Trash, so it was not deleted. Only the copy of it left in Trash is gone.');
    }
    return $item;
}

/** Remove the file an earlier version kept beside the Trash record $item, which is gone by now. */
function bms_delete_trash_item_file(array $item): void
{
    $path = bms_root_path((string)($item['markdown_path'] ?? ''));
    if (is_file($path)) {
        @unlink($path);
    }
}

/** Thrown when emptying Trash can't begin, or stops part way. Its message says how far it came. */
final class BmsTrashNotEmptied extends RuntimeException
{
}

/**
 * Delete for good what $delete gets one at a time: the Trash records that
 * $list gives. Returns how many were deleted. $left is how many had left Trash
 * by the time their turn came, and stay as they are. BmsTrashNotEmptied says
 * that Trash can't be read, or, when one can't be deleted, how many were.
 */
function bms_delete_trash_items(callable $list, callable $delete, ?int &$left = null): int
{
    $left = 0;
    $items = bms_lookup_or_null($list);
    if ($items === null) {
        throw new BmsTrashNotEmptied('Trash can’t be read, so nothing was deleted. The server’s error log has the detail.');
    }
    $deleted = 0;
    foreach ($items as $item) {
        try {
            $delete((int)$item['trash_id']);
            $deleted++;
        } catch (BmsNotInTrash $e) {
            $left++;
        } catch (Throwable $e) {
            throw new BmsTrashNotEmptied('Emptying Trash stopped: “' . ((string)($item['title'] ?? '') ?: 'an item') . '” could not be deleted. ' . rtrim(bms_admin_exception_message($e, 'The server’s error log has the detail.'))
                . ' ' . $deleted . ' of ' . count($items) . ($deleted === 1 ? ' was' : ' were') . ' permanently deleted before that. The others are still in Trash.', 0, $e);
        }
    }
    return $deleted;
}

/** Delete every Stream Post in Trash for good (bms_delete_trash_items()). */
function bms_empty_trash(?int &$left = null): int
{
    return bms_delete_trash_items('bms_list_trash_items', 'bms_delete_trash_item_permanently', $left);
}
