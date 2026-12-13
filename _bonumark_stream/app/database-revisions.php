<?php

/**
 * Revisions and autosaves: recording, listing and restoring a post's
 * revisions, and the editor's autosaves. database.php loads this file.
 */

require_once __DIR__ . '/database.php';

/**
 * Whether the revisions table records each revision's post type (migration
 * 0041). Until it does, every revision is a Stream Post's, and a Page's
 * revision is not kept, since it could not be told apart from one.
 */
function bms_revisions_post_type_ready(): bool
{
    static $ready = false;
    if ($ready) {
        return true;
    }
    if (!bms_is_installed() || !bms_has_database_config()) {
        return false;
    }
    try {
        $stmt = bms_db()->query('SHOW COLUMNS FROM ' . bms_table('revisions') . " LIKE 'post_type'");
        $ready = $stmt !== false && (bool)$stmt->fetch();
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

/**
 * The text of the file under content/revisions/ that a revision's
 * markdown_path names, or null when the path names no file there, the file
 * is missing, or it is larger than $maxBytes. A revision recorded without
 * its text in the database may have it in such a file, which earlier
 * versions kept; every revision kept now holds its text in the database.
 */
function bms_revision_file_text(string $markdownPath, int $maxBytes = 4194304): ?string
{
    $file = bms_revision_file_path($markdownPath, $maxBytes);
    if ($file === null) {
        return null;
    }
    $raw = file_get_contents($file);
    return is_string($raw) ? $raw : null;
}

/**
 * The file bms_revision_file_text() reads for $markdownPath, without reading
 * it: a file under content/revisions/ of at most $maxBytes, or null. The
 * Revisions list uses it to offer Restore only for a revision whose text it
 * can read.
 */
function bms_revision_file_path(string $markdownPath, int $maxBytes = 4194304): ?string
{
    $path = trim(str_replace('\\', '/', $markdownPath));
    if (preg_match('#^content/revisions/[A-Za-z0-9._-]+/[A-Za-z0-9._-]+\.md$#D', $path) !== 1 || str_contains($path, '..')) {
        return null;
    }
    $folder = realpath(bms_root_path('content/revisions'));
    $file = realpath(bms_root_path($path));
    if ($folder === false || $file === false || !str_starts_with($file, $folder . DIRECTORY_SEPARATOR) || !is_file($file)) {
        return null;
    }
    $size = filesize($file);
    if ($size === false || $size > $maxBytes) {
        return null;
    }
    return $file;
}

/**
 * $revision with the text of its file under content/revisions/ when the
 * database holds no body for it: early versions kept a revision's text in
 * that file and left the body empty. The file's front matter stands in for
 * front matter the row does not have. Recovery and the Full export read
 * such a revision the same way, through bms_revision_file_text(). A
 * revision with a body, or without such a file, is returned as it is.
 */
function bms_revision_with_file_text(array $revision): array
{
    if (trim((string)($revision['content_body'] ?? '')) !== '') {
        return $revision;
    }
    $raw = bms_revision_file_text((string)($revision['markdown_path'] ?? ''));
    if ($raw === null) {
        return $revision;
    }
    $parsed = bms_parse_markdown_string($raw);
    $revision['content_body'] = (string)($parsed['body'] ?? '');
    if (trim((string)($revision['content_front_matter'] ?? '')) === '') {
        $revision['content_front_matter'] = (string)json_encode(is_array($parsed['front_matter'] ?? null) ? $parsed['front_matter'] : [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
    return $revision;
}

/** The post type of a revision row: 'page' for a Page's, 'stream' for a Stream Post's. */
function bms_revision_post_type(array $revision): string
{
    return (string)($revision['post_type'] ?? 'stream') === 'page' ? 'page' : 'stream';
}

function bms_revision_page_from_row(array $revision): array
{
    $frontMatter = [];
    $encoded = (string)($revision['content_front_matter'] ?? '');
    if ($encoded !== '') {
        $decoded = json_decode($encoded, true);
        if (is_array($decoded)) {
            $frontMatter = $decoded;
        }
    }
    $body = (string)($revision['content_body'] ?? '');
    $postType = bms_revision_post_type($revision);
    $date = substr((string)($revision['created_at'] ?? date('Y-m-d')), 0, 10);
    if ($postType === 'page' && is_string($frontMatter['date'] ?? null) && trim($frontMatter['date']) !== '') {
        // A Page shows its date, which the editor sets: restore it as saved.
        $date = trim($frontMatter['date']);
    }
    return [
        'title' => (string)($revision['title'] ?? 'Restored Revision'),
        'slug' => (string)($revision['slug'] ?? ''),
        'status' => (string)($revision['status'] ?? 'draft'),
        'content_type' => $postType,
        'post_type' => $postType,
        'date' => $date,
        'description' => (string)($frontMatter['description'] ?? ''),
        'category' => $postType === 'page' ? 'Page' : 'Stream',
        'tags' => [],
        'featured_media' => (string)($frontMatter['featured_media'] ?? ''),
        'media_gallery' => bms_normalize_media_gallery($frontMatter['media_gallery'] ?? [], (string)($frontMatter['featured_media'] ?? '')),
        'stream_created_at' => (string)($frontMatter['stream_created_at'] ?? ''),
        'seo_title' => (string)($frontMatter['seo_title'] ?? ''),
        'robots' => (string)($frontMatter['robots'] ?? ''),
        'body' => $body,
        'front_matter' => $frontMatter,
    ];
}

/**
 * The page restoring a revision stores. A title, search title, or meta
 * description that the helpers of v0.8.7 and earlier made from the
 * revision's text, and that the text now gives differently, is made again
 * as saving now makes it: migration 0036's rule, bms_generated_text_changes(),
 * read from the revision's own text and values. A value the owner wrote,
 * and one an import brought, stays. The revision itself is not changed.
 * A revision whose text is only in its file under content/revisions/ is
 * restored with that text (bms_revision_with_file_text()).
 */
function bms_revision_page_for_restore(array $revision): array
{
    $revision = bms_revision_with_file_text($revision);
    $page = bms_revision_page_from_row($revision);
    require_once __DIR__ . '/generated-text-migration.php';
    $changes = bms_generated_text_changes([
        'post_type' => $page['post_type'],
        'title' => $revision['title'] ?? null,
        'description' => $page['front_matter']['description'] ?? null,
        'content_body' => $revision['content_body'] ?? null,
        'content_front_matter' => $revision['content_front_matter'] ?? null,
    ]);
    foreach ($changes as $field => $value) {
        // The front matter keeps a copy of each; it changes with the value
        // where the two are the same, as 0036 changes it.
        if (array_key_exists($field, $page['front_matter']) && $page['front_matter'][$field] === $page[$field]) {
            $page['front_matter'][$field] = $value;
        }
        $page[$field] = $value;
    }
    return $page;
}

/**
 * Keep $page, a Stream Post or a Page as it stands before a change, as a
 * revision: its body and front matter, under its slug, with $status
 * ('published' or 'draft'), its post type, and the id of its post. A
 * Page's revision is kept only once the revisions table records post types
 * (migration 0041). A revision that cannot be kept never blocks the change.
 */
function bms_record_revision_from_page(array $page, string $status = 'published', string $originalFilename = '', ?int $authorId = null): void
{
    if (!bms_is_installed()) {
        return;
    }
    $status = in_array($status, ['draft', 'published'], true) ? $status : 'published';
    $slug = bms_slugify((string)($page['slug'] ?? ''));
    if ($slug === '') {
        return;
    }
    $postType = (string)($page['post_type'] ?? $page['content_type'] ?? 'stream') === 'page' ? 'page' : 'stream';
    $typed = bms_revisions_post_type_ready();
    if ($postType === 'page' && !$typed) {
        return;
    }
    $post = bms_find_post_by_slug_status($slug, $status, $postType) ?: bms_find_post_by_slug_status($slug, 'published', $postType) ?: bms_find_post_by_slug_status($slug, 'draft', $postType);
    $frontMatter = bms_content_front_matter_for_database($page);
    $frontMatterJson = json_encode($frontMatter, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $body = (string)($page['body'] ?? '');
    $hash = hash('sha256', $body . "\n" . ($frontMatterJson ?: '{}'));
    $virtualPath = 'content/revisions/' . $slug . '/' . date('Ymd-His') . '-' . $status . '.md';
    try {
        $stmt = bms_db()->prepare('INSERT INTO ' . bms_table('revisions') . ' (post_id, ' . ($typed ? 'post_type, ' : '') . 'slug, title, status, original_filename, markdown_path, content_body, content_front_matter, content_source, content_hash, author_id, created_at) VALUES (:post_id, ' . ($typed ? ':post_type, ' : '') . ':slug, :title, :status, :original_filename, :markdown_path, :content_body, :content_front_matter, :content_source, :content_hash, :author_id, NOW())');
        $stmt->execute(($typed ? ['post_type' => $postType] : []) + [
            'post_id' => $post['id'] ?? null,
            'slug' => $slug,
            'title' => (string)($page['title'] ?? 'Untitled'),
            'status' => $status,
            'original_filename' => basename($originalFilename),
            'markdown_path' => $virtualPath,
            'content_body' => $body,
            'content_front_matter' => $frontMatterJson ?: '{}',
            'content_source' => 'database',
            'content_hash' => $hash,
            'author_id' => $authorId ?? bms_current_user_id(),
        ]);
    } catch (Throwable $e) {
        if ($postType === 'page') {
            // Without its text a Page's revision restores nothing.
            return;
        }
        try {
            $stmt = bms_db()->prepare('INSERT INTO ' . bms_table('revisions') . ' (post_id, slug, title, status, original_filename, markdown_path, content_hash, author_id, created_at) VALUES (:post_id, :slug, :title, :status, :original_filename, :markdown_path, :content_hash, :author_id, NOW())');
            $stmt->execute([
                'post_id' => $post['id'] ?? null,
                'slug' => $slug,
                'title' => (string)($page['title'] ?? 'Untitled'),
                'status' => $status,
                'original_filename' => basename($originalFilename),
                'markdown_path' => $virtualPath,
                'content_hash' => $hash,
                'author_id' => $authorId ?? bms_current_user_id(),
            ]);
        } catch (Throwable $ignored) {
            // Revision recording should never block a content save.
        }
    }
}

/**
 * The newest $limit revisions of $postType ('stream' or 'page'), of the
 * Stream Post or Page with $slug when one is given, newest first.
 */
function bms_list_revisions(?string $slug = null, int $limit = 100, string $postType = 'stream'): array
{
    if (!bms_is_installed()) {
        return [];
    }
    $postType = $postType === 'page' ? 'page' : 'stream';
    if ($postType === 'page' && !bms_revisions_post_type_ready()) {
        return [];
    }
    $limit = max(1, min(250, $limit));
    $sql = 'SELECT r.*, u.display_name AS author_name FROM ' . bms_table('revisions') . ' r LEFT JOIN ' . bms_table('users') . ' u ON u.id = r.author_id';
    $conditions = [];
    $params = [];
    if (bms_revisions_post_type_ready()) {
        $conditions[] = 'r.post_type = :post_type';
        $params['post_type'] = $postType;
    }
    if ($slug !== null && trim($slug) !== '') {
        $conditions[] = 'r.slug = :slug';
        $params['slug'] = bms_slugify($slug);
    }
    if ($conditions !== []) {
        $sql .= ' WHERE ' . implode(' AND ', $conditions);
    }
    $sql .= ' ORDER BY r.created_at DESC, r.id DESC LIMIT ' . $limit;
    $stmt = bms_db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll() ?: [];
}

/**
 * The slug and type of the post with $postId, in any status, Trash too: the
 * revisions screen lists a post's revisions by them, as its address by slug
 * did (Work 65F). Null when there is no such post.
 */
function bms_revision_list_post(int $postId): ?array
{
    if ($postId < 1 || !bms_is_installed() || !bms_database_content_columns_ready()) {
        return null;
    }
    try {
        $stmt = bms_db()->prepare('SELECT slug, post_type FROM ' . bms_table('posts') . ' WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $postId]);
        $row = $stmt->fetch();
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_revision_list_post', $e);
        return null;
    }
    if (!is_array($row) || !in_array((string)($row['post_type'] ?? ''), ['stream', 'page'], true)) {
        return null;
    }
    return ['slug' => bms_slugify((string)$row['slug']), 'post_type' => (string)$row['post_type']];
}

/**
 * The id of a post of $postType with $slug, published first, then a draft,
 * a scheduled post, or one in Trash: the revisions screen's address by id
 * lists the same revisions as its address by slug. 0 when there is none.
 */
function bms_revision_list_post_id(string $slug, string $postType): int
{
    $slug = bms_slugify($slug);
    if ($slug === '' || !bms_is_installed() || !bms_database_content_columns_ready()) {
        return 0;
    }
    try {
        $stmt = bms_db()->prepare('SELECT id FROM ' . bms_table('posts') . " WHERE slug = :slug AND post_type = :post_type ORDER BY CASE status WHEN 'published' THEN 0 WHEN 'draft' THEN 1 WHEN 'scheduled' THEN 2 ELSE 3 END, id LIMIT 1");
        $stmt->execute(['slug' => $slug, 'post_type' => $postType === 'page' ? 'page' : 'stream']);
        return (int)$stmt->fetchColumn();
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_revision_list_post_id', $e);
        return 0;
    }
}

/** How many revisions the Stream Post or Page ($postType) with $slug has. */
function bms_revision_count_for_slug(string $slug, string $postType = 'stream'): int
{
    if (!bms_is_installed()) {
        return 0;
    }
    $postType = $postType === 'page' ? 'page' : 'stream';
    if (!bms_revisions_post_type_ready()) {
        if ($postType === 'page') {
            return 0;
        }
        $stmt = bms_db()->prepare('SELECT COUNT(*) FROM ' . bms_table('revisions') . ' WHERE slug = :slug');
        $stmt->execute(['slug' => bms_slugify($slug)]);
        return (int)$stmt->fetchColumn();
    }
    $stmt = bms_db()->prepare('SELECT COUNT(*) FROM ' . bms_table('revisions') . ' WHERE post_type = :post_type AND slug = :slug');
    $stmt->execute(['post_type' => $postType, 'slug' => bms_slugify($slug)]);
    return (int)$stmt->fetchColumn();
}

function bms_get_revision(int $id): ?array
{
    if (!bms_is_installed()) {
        return null;
    }
    $stmt = bms_db()->prepare('SELECT r.*, u.display_name AS author_name FROM ' . bms_table('revisions') . ' r LEFT JOIN ' . bms_table('users') . ' u ON u.id = r.author_id WHERE r.id = :id LIMIT 1');
    $stmt->execute(['id' => $id]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

function bms_restore_revision_as_draft(int $id): array
{
    $revision = bms_get_revision($id);
    if (!$revision) {
        throw new RuntimeException('Revision not found.');
    }
    $page = bms_revision_page_for_restore($revision);
    $postType = bms_revision_post_type($revision);
    $slug = bms_slugify((string)($page['slug'] ?? $revision['slug'] ?? 'restored-revision'));
    $baseSlug = $slug !== '' ? $slug : 'restored-revision';
    $slug = $baseSlug;
    $i = 1;
    while (bms_find_database_content_by_slug_status($slug, 'draft', $postType) || bms_find_database_content_by_slug_status($slug, 'published', $postType)) {
        $slug = $baseSlug . '-revision-' . date('Ymd-His') . ($i > 1 ? '-' . $i : '');
        $i++;
    }

    $page['slug'] = $slug;
    $restored = bms_database_content_page_for_status($page, 'draft', $postType);
    $filename = bms_database_content_filename_for_page($restored);
    if ($postType === 'page') {
        // A Page's revision becomes a new draft Page, inserted beside the
        // Page, never written over another (docs/PAGE-LIFECYCLE.md).
        require_once __DIR__ . '/pages.php';
        bms_insert_new_page($restored, 'pages/drafts', $filename, bms_revision_original_author_id($revision));
    } else {
        bms_sync_stream_metadata($restored, 'drafts', $filename, bms_revision_original_author_id($revision));
    }
    return $restored + ['filename' => $filename];
}

function bms_revision_original_author_id(array $revision): ?int
{
    $postAuthorId = bms_post_author_id_by_id((int)($revision['post_id'] ?? 0));
    if ($postAuthorId !== null) {
        return $postAuthorId;
    }
    $revisionAuthorId = (int)($revision['author_id'] ?? 0);
    return $revisionAuthorId > 0 ? $revisionAuthorId : null;
}

function bms_save_autosave(string $draftKey, array $fields, string $markdown): void
{
    if (!bms_is_installed()) {
        return;
    }
    $draftKey = substr(hash('sha256', trim($draftKey) !== '' ? $draftKey : 'editor'), 0, 64);
    $userId = bms_current_user_id();
    $title = trim((string)($fields['title'] ?? ''));
    $slug = bms_slugify((string)($fields['slug'] ?? $title ?: 'autosave'));
    $section = (string)($fields['section'] ?? 'drafts');
    $section = $section === 'published' ? 'published' : 'drafts';
    $filename = basename((string)($fields['filename'] ?? ''));
    $fieldsJson = json_encode($fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    $sql = 'INSERT INTO ' . bms_table('autosaves') . ' (user_id, draft_key, title, slug, section, filename, markdown, fields_json, created_at, updated_at) '
        . 'VALUES (:user_id, :draft_key, :title, :slug, :section, :filename, :markdown, :fields_json, NOW(), NOW()) '
        . 'ON DUPLICATE KEY UPDATE title = VALUES(title), slug = VALUES(slug), section = VALUES(section), filename = VALUES(filename), markdown = VALUES(markdown), fields_json = VALUES(fields_json), updated_at = NOW()';
    $stmt = bms_db()->prepare($sql);
    $stmt->execute([
        'user_id' => $userId,
        'draft_key' => $draftKey,
        'title' => $title,
        'slug' => $slug,
        'section' => $section,
        'filename' => $filename,
        'markdown' => $markdown,
        'fields_json' => $fieldsJson ?: '{}',
    ]);
}

function bms_get_autosave(string $draftKey): ?array
{
    if (!bms_is_installed()) {
        return null;
    }
    $draftKey = substr(hash('sha256', trim($draftKey) !== '' ? $draftKey : 'editor'), 0, 64);
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('autosaves') . ' WHERE draft_key = :draft_key AND user_id = :user_id LIMIT 1');
    $stmt->execute(['draft_key' => $draftKey, 'user_id' => bms_current_user_id()]);
    $row = $stmt->fetch();
    if (!is_array($row)) {
        return null;
    }
    $fields = json_decode((string)($row['fields_json'] ?? '{}'), true);
    if (!is_array($fields)) {
        $fields = [];
    }
    $row['fields'] = $fields;
    return $row;
}

function bms_delete_autosave(string $draftKey): void
{
    if (!bms_is_installed()) {
        return;
    }
    $draftKey = substr(hash('sha256', trim($draftKey) !== '' ? $draftKey : 'editor'), 0, 64);
    $stmt = bms_db()->prepare('DELETE FROM ' . bms_table('autosaves') . ' WHERE draft_key = :draft_key AND user_id = :user_id');
    $stmt->execute(['draft_key' => $draftKey, 'user_id' => bms_current_user_id()]);
}

function bms_restore_revision_over_current(int $id): array
{
    $revision = bms_get_revision($id);
    if (!$revision) {
        throw new RuntimeException('Revision not found.');
    }
    $revisionPage = bms_revision_page_for_restore($revision);
    $slug = bms_slugify((string)($revision['slug'] ?? $revisionPage['slug'] ?? 'restored-revision'));
    $targetStatus = (string)($revision['status'] ?? '') === 'published' ? 'published' : 'draft';
    if (bms_revision_post_type($revision) === 'page') {
        return bms_restore_page_revision_over_current($revision, $revisionPage, $slug, $targetStatus);
    }
    $section = $targetStatus === 'published' ? 'published' : 'drafts';
    $filename = basename((string)($revision['original_filename'] ?: ($slug . '.md')));
    $currentPage = bms_find_database_content_by_markdown_path($section, $filename) ?: bms_find_database_content_by_slug_status($slug, $targetStatus, 'stream');
    $targetAuthorId = null;
    if ($currentPage) {
        $targetAuthorId = (int)($currentPage['author_id'] ?? 0) ?: null;
        if (function_exists('bms_require_content_file_access')) {
            bms_require_content_file_access($section, $filename, 'edit_content', $currentPage);
        }
        bms_record_revision_from_page($currentPage, $targetStatus, $filename, $targetAuthorId);
    }
    $restored = bms_database_content_page_for_status(array_replace($revisionPage, ['slug' => $slug]), $targetStatus, 'stream');
    if ($currentPage) {
        $restored['post_id'] = (int)($currentPage['post_id'] ?? $currentPage['id'] ?? 0);
        $restored['id'] = $restored['post_id'];
    }
    $filename = bms_database_content_filename_for_page($restored);
    bms_sync_stream_metadata($restored, $section, $filename, $targetAuthorId ?? bms_revision_original_author_id($revision));
    return $restored + ['filename' => $filename, 'restored_status' => $targetStatus];
}

/**
 * bms_restore_revision_over_current() for a Page's revision: the Page with
 * the revision's file name, or its slug, in the revision's status gets the
 * revision's title, slug, date, descriptions, robots setting, and body, and
 * keeps its other values. bms_update_existing_page() keeps the Page as it
 * stood as a revision first, in the same transaction, and writes nothing
 * when the Page changed after it was read. With no such Page, the revision
 * becomes a new Page in that status.
 */
function bms_restore_page_revision_over_current(array $revision, array $revisionPage, string $slug, string $targetStatus): array
{
    require_once __DIR__ . '/pages.php';
    $section = $targetStatus === 'published' ? 'pages/published' : 'pages/drafts';
    $filename = basename((string)($revision['original_filename'] ?: ($slug . '.md')));
    $currentPage = bms_find_database_content_by_markdown_path($section, $filename) ?: bms_find_database_content_by_slug_status($slug, $targetStatus, 'page');
    $restored = bms_database_content_page_for_status(array_replace($revisionPage, ['slug' => $slug]), $targetStatus, 'page');
    $restoredFilename = bms_database_content_filename_for_page($restored);
    if ($currentPage) {
        bms_require_content_file_access($section, $filename, 'edit_content', $currentPage);
        bms_update_existing_page($currentPage, $restored, $section, $restoredFilename, true);
    } else {
        bms_insert_new_page($restored, $section, $restoredFilename, bms_revision_original_author_id($revision));
    }
    return $restored + ['filename' => $restoredFilename, 'restored_status' => $targetStatus];
}
