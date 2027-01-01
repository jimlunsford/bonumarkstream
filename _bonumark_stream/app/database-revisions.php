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
 * it: a file under content/revisions/ of at most $maxBytes, or null.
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

/**
 * Whether $revision has something to restore: its text, in the database or
 * in its file under content/revisions/ (bms_revision_with_file_text()), or,
 * for a Stream Post's revision, an image, a place or a link card, which a
 * Stream Post without text shows. A place counts by its ID, or, where the post
 * has none for it, as for one that an import brought, by its name or its town,
 * and a card by the address it leads to.
 * Restoring a revision with none of them would save the post as the editor's
 * placeholder, so View, Compare and the Revisions list offer no Restore for
 * it, and both restores refuse it.
 */
function bms_revision_has_content(array $revision): bool
{
    $revision = bms_revision_with_file_text($revision);
    if (trim((string)($revision['content_body'] ?? '')) !== '') {
        return true;
    }
    if (bms_revision_post_type($revision) !== 'stream') {
        return false;
    }
    $frontMatter = json_decode((string)($revision['content_front_matter'] ?? ''), true);
    $value = static fn(string $field): string => is_array($frontMatter) && is_scalar($frontMatter[$field] ?? null) ? trim((string)$frontMatter[$field]) : '';
    return $value('featured_media') !== '' || (int)$value('location_place_id') > 0 || $value('location_name') . $value('location_locality') !== '' || $value('link_preview_url') !== '';
}

/**
 * Refuse to restore $revision when it has nothing to restore
 * (bms_revision_has_content()).
 */
function bms_require_revision_content(array $revision): void
{
    if (!bms_revision_has_content($revision)) {
        throw new RuntimeException('This revision has no text to restore. Nothing was changed.');
    }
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
    // It says which clock the revision's own time is on, for a restore, and is no value of the post's.
    $clock = (string)($frontMatter[BMS_REVISION_CLOCK] ?? '');
    unset($frontMatter[BMS_REVISION_CLOCK]);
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
        'stream_created_at_clock' => $clock,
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
    // A save of a published post stores its publish time, kept in UTC, in its
    // front matter, so a revision can hold it that way. A draft reads it on
    // the site's clock. The revision says which it is. One from before
    // revisions did is told by the times of its post, while that has them.
    $time = trim((string)$page['stream_created_at']);
    $clock = (string)$page['stream_created_at_clock'];
    unset($page['stream_created_at_clock']);
    if ($page['post_type'] === 'stream' && $time !== '' && $clock === '' && (int)($revision['post_id'] ?? 0) > 0) {
        $post = bms_db()->prepare('SELECT published_at, scheduled_at FROM ' . bms_table('posts') . ' WHERE id = ?');
        $post->execute([(int)$revision['post_id']]);
        $clock = bms_revision_time_clock($time, $post->fetch() ?: []);
    }
    if ($page['post_type'] === 'stream' && $time !== '' && $clock === 'utc') {
        $page['stream_created_at'] = bms_published_time_on_site_clock(['scheduled_at' => $time]);
    }
    return $page;
}

/** The key a revision's stored front matter says in which clock its stream_created_at is on: 'utc' or 'site'. */
const BMS_REVISION_CLOCK = 'stream_created_at_clock';

/** The clock the time $time of a Stream Post is on, 'utc' or 'site': UTC when it is the publish time, or the time it was scheduled for, of its row $post. */
function bms_revision_time_clock(string $time, array $post): string
{
    return $time === trim((string)($post['scheduled_at'] ?? '')) || ($time === trim((string)($post['published_at'] ?? '')) && bms_stream_published_at_is_utc($post)) ? 'utc' : 'site';
}

/**
 * Keep $page, a Stream Post or a Page as it stands before a change, as a
 * revision: its body and front matter, under its slug, with $status
 * ('published' or 'draft'), its post type, and the id of its post. A
 * Page's revision is kept only once the revisions table records post types
 * (migration 0041). A revision that cannot be kept never blocks the change,
 * unless $required is true: it is then part of the change, and its failure
 * is thrown, so the change is not made either.
 */
function bms_record_revision_from_page(array $page, string $status = 'published', string $originalFilename = '', ?int $authorId = null, bool $required = false): void
{
    if (!bms_is_installed()) {
        return;
    }
    $status = in_array($status, ['draft', 'published'], true) ? $status : 'published';
    $slug = bms_slugify((string)($page['slug'] ?? ''));
    $postType = (string)($page['post_type'] ?? $page['content_type'] ?? 'stream') === 'page' ? 'page' : 'stream';
    $typed = bms_revisions_post_type_ready();
    if ($postType === 'page' && !$typed) {
        if ($required) {
            throw new RuntimeException('The revisions of Pages need the database update in this version. Finish the upgrade, then try again.');
        }
        return;
    }
    // The revision belongs to the post the page was read from; a page that
    // names no post belongs to the post of its type with its slug.
    $pagePostId = (int)($page['post_id'] ?? $page['id'] ?? 0);
    $post = $pagePostId > 0
        ? ['id' => $pagePostId]
        : (bms_find_post_by_slug_status($slug, $status, $postType) ?: bms_find_post_by_slug_status($slug, 'published', $postType) ?: bms_find_post_by_slug_status($slug, 'draft', $postType));
    $frontMatter = bms_content_front_matter_for_database($page);
    // Its post can be scheduled again, or deleted for good, before the revision is restored.
    $time = trim((string)($frontMatter['stream_created_at'] ?? ''));
    if ($postType === 'stream' && $time !== '' && array_key_exists('published_at', $page)) {
        $frontMatter[BMS_REVISION_CLOCK] = bms_revision_time_clock($time, $page);
    }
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
        if ($required) {
            throw $e;
        }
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
 * The SQL condition, and its parameters, for the revisions of the post with
 * $postId: each revision that names the post by its id, and each kept
 * without its post's id under the post's slug, $slug. A revision follows
 * its post when the post's slug changes.
 *
 * @return array{0:string,1:array<string,int|string>}
 */
function bms_revision_post_condition(int $postId, string $slug, string $alias = 'r'): array
{
    return [
        '(' . $alias . '.post_id = :revision_post_id OR (' . $alias . '.post_id IS NULL AND ' . $alias . '.slug = :revision_slug))',
        ['revision_post_id' => $postId, 'revision_slug' => bms_slugify($slug)],
    ];
}

/**
 * One page of the revisions of $postType ('stream' or 'page'), newest first:
 * those of the post with $postId when it is given
 * (bms_revision_post_condition(), with $slug, the post's slug, or, for a post
 * that is gone, only those that name it), or those with $slug when only it is
 * given, or all. A page past the last is the last.
 *
 * No revision's text is read, only what the list shows of each: has_content
 * says whether there is something to restore (bms_revision_has_content()),
 * and post_gone whether its post is gone (bms_revision_post_is_gone()).
 *
 * @return array{items:list<array>,total:int,page:int,total_pages:int}
 */
function bms_revisions_page(?string $slug = null, string $postType = 'stream', int $postId = 0, int $perPage = 50, int $page = 1): array
{
    $none = ['items' => [], 'total' => 0, 'page' => 1, 'total_pages' => 1];
    $postType = $postType === 'page' ? 'page' : 'stream';
    $typed = bms_is_installed() && bms_revisions_post_type_ready();
    if (!bms_is_installed() || ($postType === 'page' && !$typed)) {
        return $none;
    }
    $conditions = ['1 = 1'];
    $params = [];
    if ($typed) {
        $conditions[] = 'r.post_type = :post_type';
        $params['post_type'] = $postType;
    }
    if ($postId > 0 && trim((string)$slug) === '') {
        $conditions[] = 'r.post_id = :revision_post_id';
        $params['revision_post_id'] = $postId;
    } elseif ($postId > 0) {
        [$condition, $conditionParams] = bms_revision_post_condition($postId, (string)$slug);
        $conditions[] = $condition;
        $params += $conditionParams;
    } elseif ($slug !== null && trim($slug) !== '') {
        $conditions[] = 'r.slug = :slug';
        $params['slug'] = bms_slugify($slug);
    }
    $pdo = bms_db();
    $from = ' FROM ' . bms_table('revisions') . ' r WHERE ' . implode(' AND ', $conditions);
    $count = $pdo->prepare('SELECT COUNT(*)' . $from);
    $count->execute($params);
    $total = (int)$count->fetchColumn();
    if ($total < 1) {
        return $none;
    }
    $perPage = max(1, $perPage);
    $totalPages = (int)ceil($total / $perPage);
    $page = max(1, min($page, $totalPages));
    $ids = $pdo->prepare('SELECT r.id' . $from . ' ORDER BY r.created_at DESC, r.id DESC LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage));
    $ids->execute($params);
    $ids = array_map('intval', $ids->fetchAll(PDO::FETCH_COLUMN));
    $items = [];
    if ($ids !== []) {
        // A photo post without words can be listed by what a save makes of it now (bms_stream_listed_title()).
        $rows = $pdo->query("SELECT r.id, r.post_id, r.slug, r.title, r.status, r.original_filename, r.markdown_path, r.content_front_matter, r.author_id, r.created_at, r.content_body REGEXP '[^[:space:]]' AS has_text, CASE WHEN r.title LIKE 'bms %' THEN LEFT(r.content_body, 4000) END AS content_body, u.display_name AS author_name"
            . ' FROM ' . bms_table('revisions') . ' r LEFT JOIN ' . bms_table('users') . ' u ON u.id = r.author_id WHERE r.id IN (' . implode(', ', $ids) . ')')->fetchAll() ?: [];
        $rows = array_column($rows, null, 'id');
        $gone = [];
        foreach ($ids as $id) {
            if (!isset($rows[$id])) {
                continue;
            }
            $row = $rows[$id] + ['post_type' => $postType];
            $row['has_content'] = (int)$row['has_text'] === 1 || bms_revision_has_content(['content_body' => ''] + $row);
            $post = (int)$row['post_id'] > 0 ? 'id ' . (int)$row['post_id'] : 'slug ' . $row['slug'];
            $row['post_gone'] = $gone[$post] ??= bms_revision_post_is_gone((int)$row['post_id'], (string)$row['slug'], $postType);
            $items[] = $row;
        }
    }
    return ['items' => $items, 'total' => $total, 'page' => $page, 'total_pages' => $totalPages];
}

/**
 * Whether the post that revisions name is gone for good: in neither Content,
 * Pages nor Trash. They name it by its id, $postId, or, kept without one, by
 * $slug. A Trash record from before records kept their post's id counts for
 * the post that had its slug.
 *
 * The answer is no where that can't be told: when all the revisions of an id
 * are from before posts kept theirs (bms_post_ids_last_since()), or those
 * without one from v0.8.7 or earlier, which kept a scheduled post's that way.
 * Their post can be here under another id, or another address.
 */
function bms_revision_post_is_gone(int $postId, string $slug, string $postType): bool
{
    $postType = $postType === 'page' ? 'page' : 'stream';
    $trash = bms_table('trash') . ' t WHERE t.original_status ' . ($postType === 'page' ? 'IN' : 'NOT IN') . " ('page_draft', 'page_published') AND ";
    $slugs = bms_table('revisions') . ' r WHERE r.post_id = ?' . (bms_revisions_post_type_ready() ? " AND r.post_type = '" . $postType . "'" : '');
    $checks = $postId > 0
        ? [['SELECT 1 FROM ' . bms_table('posts') . ' WHERE id = ?', [$postId]], ['SELECT 1 FROM ' . $trash . 't.post_id = ?', [$postId]], ['SELECT 1 FROM ' . $trash . 't.post_id IS NULL AND t.slug IN (SELECT r.slug FROM ' . $slugs . ')', [$postId]]]
        : [['SELECT 1 FROM ' . bms_table('posts') . ' WHERE slug = ? AND post_type = ?', [bms_slugify($slug), $postType]], ['SELECT 1 FROM ' . $trash . 't.slug = ?', [bms_slugify($slug)]]];
    foreach ($checks as [$sql, $params]) {
        $found = bms_db()->prepare($sql . ' LIMIT 1');
        $found->execute($params);
        if ($found->fetchColumn() !== false) {
            return false;
        }
    }
    $since = $postId > 0 ? bms_post_ids_last_since() : bms_left_v087_at();
    [$condition, $params] = bms_revisions_of_gone_post_condition($postId, $slug, $postType);
    $newest = bms_db()->prepare('SELECT MAX(r.created_at) FROM ' . bms_table('revisions') . ' r WHERE ' . $condition);
    $newest->execute($params);
    return $since !== '' && (string)$newest->fetchColumn() >= $since;
}

/**
 * What is left of a post or a Page that is gone (bms_revision_post_is_gone()),
 * by its id, $postId, or, for revisions that name none, by $slug and $postType:
 * how many revisions there are, their type, the newest one's slug and title,
 * and in address_of the title of a draft or a scheduled post that has its
 * address now, as one made from a revision has, or ''. The address of that one
 * was public, which only the revisions say, so without them it follows the
 * post's words again (bms_post_was_public()). Null when the post is there, or
 * has no revisions.
 *
 * @return array{count:int,post_type:string,slug:string,title:string,address_of:string}|null
 */
function bms_revisions_of_gone_post(int $postId, string $slug = '', string $postType = 'stream'): ?array
{
    if (!bms_is_installed()) {
        return null;
    }
    [$condition, $params] = bms_revisions_of_gone_post_condition($postId, $slug, $postType);
    $newest = bms_db()->prepare('SELECT r.*, (SELECT COUNT(*) FROM ' . bms_table('revisions') . ' r WHERE ' . $condition . ') AS found FROM ' . bms_table('revisions') . ' r WHERE ' . $condition . ' ORDER BY r.created_at DESC, r.id DESC LIMIT 1');
    $newest->execute([...$params, ...$params]);
    $newest = $newest->fetch();
    if (!is_array($newest)) {
        return null;
    }
    $postType = bms_revision_post_type($newest);
    if (!bms_revision_post_is_gone($postId, (string)$newest['slug'], $postType)) {
        return null;
    }
    $holder = bms_db()->prepare('SELECT p.* FROM ' . bms_table('posts') . " p WHERE p.status IN ('draft', 'scheduled') AND p.post_type = ? AND p.slug IN (SELECT r.slug FROM " . bms_table('revisions') . " r WHERE r.status = 'published' AND " . $condition . ') ORDER BY p.id DESC LIMIT 1');
    $holder->execute([$postType, ...$params]);
    $holder = $holder->fetch();
    return ['count' => (int)$newest['found'], 'post_type' => $postType, 'slug' => (string)$newest['slug'], 'title' => trim(bms_stream_listed_title($newest)) ?: (string)$newest['slug'],
        'address_of' => is_array($holder) ? (trim(bms_stream_listed_title($holder)) ?: (string)$holder['slug']) : ''];
}

/** The SQL condition on revisions r, with its parameters, for what bms_revisions_of_gone_post() counts and bms_delete_revisions_of_gone_post() deletes. */
function bms_revisions_of_gone_post_condition(int $postId, string $slug, string $postType): array
{
    if ($postId > 0) {
        return ['r.post_id = ?', [$postId]];
    }
    return bms_revisions_post_type_ready()
        ? ['r.post_id IS NULL AND r.slug = ? AND r.post_type = ?', [bms_slugify($slug), $postType === 'page' ? 'page' : 'stream']]
        : ['r.post_id IS NULL AND r.slug = ?', [bms_slugify($slug)]];
}

/**
 * Delete for good the revisions of a post or a Page that is gone, with the
 * files that early versions kept their text in, and return how many there
 * were. bms_revisions_of_gone_post() says which. While the post is there, or
 * in Trash, nothing is deleted, and the message says so.
 */
function bms_delete_revisions_of_gone_post(int $postId, string $slug = '', string $postType = 'stream'): int
{
    [$deleted, $paths] = bms_content_transaction(static function () use ($postId, $slug, $postType): array {
        if (bms_revisions_of_gone_post($postId, $slug, $postType) === null) {
            throw new RuntimeException('Nothing was deleted: the ' . ($postType === 'page' ? 'Page' : 'post') . ' these revisions belong to is there, or they are gone already.');
        }
        [$condition, $params] = bms_revisions_of_gone_post_condition($postId, $slug, $postType);
        $pdo = bms_db();
        $files = $pdo->prepare('SELECT DISTINCT r.markdown_path FROM ' . bms_table('revisions') . ' r WHERE ' . $condition);
        $files->execute($params);
        $paths = $files->fetchAll(PDO::FETCH_COLUMN);
        $delete = $pdo->prepare('DELETE FROM ' . bms_table('revisions') . ' WHERE ' . str_replace('r.', '', $condition));
        $delete->execute($params);
        return [$delete->rowCount(), $paths];
    }, 'Check Revisions before you try again.');
    $named = bms_db()->prepare('SELECT 1 FROM ' . bms_table('revisions') . ' WHERE markdown_path = ? LIMIT 1');
    foreach ($paths as $path) {
        $file = bms_revision_file_path((string)$path, PHP_INT_MAX);
        if ($file === null) {
            continue;
        }
        // Two revisions kept in the same second can name one file.
        $named->execute([$path]);
        if ($named->fetchColumn() === false && @unlink($file)) {
            @rmdir(dirname($file));
        }
    }
    return $deleted;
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
    return ['slug' => bms_slugify(bms_slug_before_trash((string)$row['slug'])), 'post_type' => (string)$row['post_type']];
}

/**
 * The id of a post of $postType with $slug, published first, then a draft,
 * a scheduled post, or one in Trash: the revisions screen's address by id
 * lists the same revisions as its address by slug. 0 when there is none.
 */
function bms_revision_list_post_id(string $slug, string $postType): int
{
    $slug = bms_slugify($slug);
    if (!bms_is_installed() || !bms_database_content_columns_ready()) {
        return 0;
    }
    try {
        $stmt = bms_db()->prepare('SELECT id FROM ' . bms_table('posts') . " WHERE slug = :slug AND post_type = :post_type ORDER BY CASE status WHEN 'published' THEN 0 WHEN 'draft' THEN 1 WHEN 'scheduled' THEN 2 ELSE 3 END, id LIMIT 1");
        $stmt->execute(['slug' => $slug, 'post_type' => $postType === 'page' ? 'page' : 'stream']);
        $postId = (int)$stmt->fetchColumn();
        return $postId > 0 || $postType === 'page' ? $postId : (int)(bms_trashed_post_with_slug($slug)['id'] ?? 0);
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_revision_list_post_id', $e);
        return 0;
    }
}

/**
 * How many revisions the Stream Post or Page ($postType) with $postId has,
 * as bms_revisions_page() lists them: $slug, its slug, finds those kept
 * without its id.
 */
function bms_revision_count_for_post(int $postId, string $slug, string $postType = 'stream'): int
{
    if (!bms_is_installed() || $postId < 1) {
        return 0;
    }
    $postType = $postType === 'page' ? 'page' : 'stream';
    $typed = bms_revisions_post_type_ready();
    if ($postType === 'page' && !$typed) {
        return 0;
    }
    [$condition, $params] = bms_revision_post_condition($postId, $slug);
    $stmt = bms_db()->prepare('SELECT COUNT(*) FROM ' . bms_table('revisions') . ' r WHERE ' . ($typed ? 'r.post_type = :post_type AND ' : '') . $condition);
    $stmt->execute(($typed ? ['post_type' => $postType] : []) + $params);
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

/**
 * Make a new draft of the revision $id, under its slug, or a marked one while
 * another post has it. What the site made of a Stream Post's text is stored as
 * a save makes it now (bms_stream_page_with_made_values()).
 */
function bms_restore_revision_as_draft(int $id): array
{
    $revision = bms_get_revision($id);
    if (!$revision) {
        throw new RuntimeException('Revision not found.');
    }
    bms_require_revision_content($revision);
    $page = bms_revision_page_for_restore($revision);
    $postType = bms_revision_post_type($revision);
    $baseSlug = bms_slugify((string)($page['slug'] ?? $revision['slug'] ?? 'restored-revision'));
    $slug = $baseSlug;
    // A long address is cut to leave room for the mark.
    $marked = strlen($baseSlug) <= 160 ? $baseSlug : bms_slug_cut_for_mark(bms_slug_without_revision_mark($baseSlug));
    $i = 1;
    // The draft takes a slug no post of its type holds in any status: a
    // draft with a scheduled post's slug, once published, would leave that
    // post unable to publish at its time.
    while (bms_post_holding_slug($slug, ['draft', 'scheduled', 'published', 'trash'], $postType) !== null || ($postType === 'stream' && bms_stream_slug_is_reserved($slug))) {
        $slug = $marked . '-revision-' . date('Ymd-His') . ($i > 1 ? '-' . $i : '');
        $i++;
    }

    if ($postType === 'stream') {
        $page = bms_stream_page_with_made_values($page, bms_revision_made_at($revision));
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

/**
 * The post $revision belongs to, whatever its address is now, or, for one kept
 * without its post's id, the post of its type at its address, published first.
 */
function bms_revision_compared_post(array $revision): ?array
{
    if ((int)($revision['post_id'] ?? 0) > 0) {
        return bms_revision_current_post($revision);
    }
    foreach (['published', 'draft'] as $status) {
        $post = bms_find_database_content_by_slug_status(bms_slugify((string)$revision['slug']), $status, bms_revision_post_type($revision));
        if ($post) {
            return $post;
        }
    }
    return null;
}

/**
 * What Restore Over Current of $revision would change in $post beside its
 * text: its title and description and, for a Stream Post, its photos, link
 * card and place. Each is [label, as it is now, as the revision has it,
 * a note or ''], and only those that differ are listed. The note says when
 * the place's name would be public again.
 *
 * @return list<array{0:string,1:string,2:string,3:string}>
 */
function bms_revision_other_changes(array $revision, array $post): array
{
    require_once __DIR__ . '/places.php';
    $then = bms_stored_document_fields(bms_revision_page_for_restore($revision));
    $now = bms_stored_document_fields($post);
    $text = static fn(array $fields, string $key): string => trim((string)($fields[$key] ?? ''));
    $changes = [];
    foreach (['title' => 'Title', 'description' => 'Description'] as $key => $label) {
        if ($text($then, $key) !== $text($now, $key)) {
            $changes[] = [$label, $text($now, $key) ?: 'none', $text($then, $key) ?: 'none', ''];
        }
    }
    if (bms_revision_post_type($revision) === 'page') {
        return $changes;
    }

    $photos = static fn(array $fields): array => bms_normalize_media_gallery($fields['media_gallery'] ?? [], (string)($fields['featured_media'] ?? ''));
    if ($photos($then) !== $photos($now)) {
        $named = static fn(array $list): string => $list === [] ? 'none' : implode(', ', array_map('basename', $list));
        $changes[] = ['Photos', $named($photos($now)), $named($photos($then)), ''];
    }

    $card = static fn(array $fields): array => array_map(static fn(string $key): string => $text($fields, 'link_preview_' . $key), ['url', 'title', 'description', 'image', 'site_name']);
    if ($card($then) !== $card($now)) {
        $named = static fn(array $of): string => $of[0] === '' ? 'none' : trim($of[1] . ' (' . $of[0] . ')');
        $changes[] = ['Link card', $named($card($now)), $named($card($then)), ''];
    }

    $place = static fn(array $fields): array => array_map(static fn(string $key): string => $text($fields, 'location_' . $key), ['place_id', 'name', 'category', 'area', 'locality', 'region', 'country', 'display_mode']);
    if ($place($then) !== $place($now)) {
        $view = static fn(array $fields): ?array => bms_place_location_view_data(['front_matter' => $fields]);
        $named = static function (?array $view): string {
            return $view === null ? 'no place' : trim($view['primary'] . ($view['secondary'] !== '' ? ', ' . $view['secondary'] : ''));
        };
        $thenView = $view($then);
        $nowView = $view($now);
        $name = $text($then, 'location_name');
        $note = '';
        if ($thenView !== null && $thenView['display_mode'] === 'exact' && $name !== ''
            && !($nowView !== null && $nowView['display_mode'] === 'exact' && $nowView['primary'] === $thenView['primary'])) {
            $note = (string)($post['status'] ?? '') === 'published'
                ? 'The place’s name, ' . $name . ', would be public again.'
                : 'The place’s name, ' . $name . ', would be public once the post is published.';
        }
        $now3 = $named($nowView);
        $then3 = $named($thenView);
        $changes[] = ['Place', $now3, $then3 === $now3 ? $then3 . ' (other saved details)' : $then3, $note];
    }
    return $changes;
}

/** bms_revision_other_changes() as the panel Compare and View show above the text, or ''. */
function bms_revision_other_changes_markup(array $revision, ?array $post): string
{
    $changes = $post === null ? [] : bms_revision_other_changes($revision, $post);
    if ($changes === []) {
        return '';
    }
    $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    $rows = '';
    foreach ($changes as [$label, $now, $then, $note]) {
        $rows .= '<div><dt>' . $escape($label) . '</dt><dd>Now: ' . $escape($now) . '<br>This revision: ' . $escape($then)
            . ($note !== '' ? '<br><strong>' . $escape($note) . '</strong>' : '') . '</dd></div>';
    }
    return '<section class="panel revision-changes-panel"><h2>Restore Over Current would also change</h2><dl class="settings-fact-list">' . $rows . '</dl></section>';
}

/** When the post $revision was kept of was made, in UTC, or, when that is gone or newer, the revision itself. */
function bms_revision_made_at(array $revision): string
{
    $post = bms_db()->prepare('SELECT created_at FROM ' . bms_table('posts') . ' WHERE id = ?');
    $post->execute([(int)($revision['post_id'] ?? 0)]);
    return min(array_filter([(string)$post->fetchColumn(), (string)($revision['created_at'] ?? '')]) ?: ['']);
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

/**
 * Keeps $markdown as the signed-in user's autosave under $draftKey, in place
 * of the copy that is there. With $stays, which is given that copy as
 * bms_get_autosave() gives it, only where it doesn't answer true: the copy is
 * held meanwhile, so two editors that autosave at once don't both write over
 * what the other one kept. Returns whether it was kept.
 */
function bms_save_autosave(string $draftKey, array $fields, string $markdown, ?callable $stays = null): bool
{
    if (!bms_is_installed()) {
        return false;
    }
    if ($stays !== null) {
        return bms_retry_after_deadlock(static fn(): bool => bms_content_transaction(static function () use ($draftKey, $fields, $markdown, $stays): bool {
            $there = bms_get_autosave($draftKey, true);
            return ($there === null || !$stays($there)) && bms_save_autosave($draftKey, $fields, $markdown);
        }));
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
    return true;
}

/** The signed-in user's autosave under $draftKey, or null. $hold holds it until the transaction that is open ends. */
function bms_get_autosave(string $draftKey, bool $hold = false): ?array
{
    if (!bms_is_installed()) {
        return null;
    }
    $draftKey = substr(hash('sha256', trim($draftKey) !== '' ? $draftKey : 'editor'), 0, 64);
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('autosaves') . ' WHERE draft_key = :draft_key AND user_id = :user_id LIMIT 1' . ($hold ? ' FOR UPDATE' : ''));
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

/**
 * Whether $autosave, as bms_get_autosave() gives it, is another editor's than
 * $editor, and one $editor's owner wasn't shown: kept after the copy it was
 * shown last, which its time and its editor name. Without a time it was shown
 * none.
 */
function bms_autosave_is_unseen(array $autosave, string $editor, string $shownTime, string $shownEditor): bool
{
    $by = (string)($autosave['fields']['autosave_editor'] ?? '');
    return $by !== $editor && ((string)$autosave['updated_at'] > $shownTime || ((string)$autosave['updated_at'] === $shownTime && $by !== $shownEditor));
}

/**
 * Marks $autosave, which bms_get_autosave() gave, as written over an older
 * version than the one that was just saved, and as kept after that save, so
 * that the editor offers it. One that was kept in its place since stays as it is.
 */
function bms_keep_autosave_past_save(array $autosave): void
{
    bms_db()->prepare('UPDATE ' . bms_table('autosaves') . ' SET updated_at = NOW(), fields_json = ? WHERE id = ? AND updated_at = ? AND fields_json = ?')
        ->execute([json_encode(['older' => true] + $autosave['fields'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), (int)$autosave['id'], (string)$autosave['updated_at'], (string)$autosave['fields_json']]);
}

/**
 * Deletes the signed-in user's autosave under $draftKey. With $time and
 * $editor, as the editor was told them when it was shown a copy, only that
 * copy: one that was kept there since stays.
 */
function bms_delete_autosave(string $draftKey, ?string $time = null, string $editor = ''): void
{
    if (!bms_is_installed()) {
        return;
    }
    $where = '';
    $values = ['draft_key' => substr(hash('sha256', trim($draftKey) !== '' ? $draftKey : 'editor'), 0, 64), 'user_id' => bms_current_user_id()];
    if ($time !== null) {
        $kept = bms_get_autosave($draftKey);
        if ($kept === null || (string)$kept['updated_at'] !== $time || (string)($kept['fields']['autosave_editor'] ?? '') !== $editor) {
            return;
        }
        $where = ' AND updated_at = :time AND fields_json = :fields';
        $values += ['time' => $time, 'fields' => (string)$kept['fields_json']];
    }
    bms_db()->prepare('DELETE FROM ' . bms_table('autosaves') . ' WHERE draft_key = :draft_key AND user_id = :user_id' . $where)->execute($values);
}

/**
 * Keeps the server copy an earlier version's editor kept of the Stream Post
 * or Page $page, under its file, with the post when an Admin action has
 * changed its address, and the file named after it: the copy goes on under
 * the post's id (bms_editor_autosave_key()), in place of an older one there.
 * $page is the post as it was before. A copy older than the post is of
 * another post, which had that file's name before.
 */
function bms_keep_earlier_autosave(array $page): void
{
    $screen = (string)($page['post_type'] ?? 'stream') === 'page' ? '/page-edit.php' : '/edit.php';
    $editor = 'bonumark-autosave:' . dirname((string)parse_url((string)($_SERVER['SCRIPT_NAME'] ?? ''), PHP_URL_PATH)) . $screen;
    $byId = $editor . ':post:' . (int)$page['post_id'];
    $byFile = $editor . ':file:' . basename((string)$page['filename']);
    try {
        $earlier = bms_get_autosave($byFile);
        if ($earlier === null || $earlier['updated_at'] < (string)$page['created_at'] || $earlier['updated_at'] <= (string)(bms_get_autosave($byId)['updated_at'] ?? '')) {
            return;
        }
        bms_delete_autosave($byId);
        bms_db()->prepare('UPDATE ' . bms_table('autosaves') . ' SET draft_key = ? WHERE id = ?')->execute([hash('sha256', $byId), (int)$earlier['id']]);
    } catch (Throwable $e) {
        bms_log_admin_exception('autosave', $e);
    }
}

/**
 * The post $revision belongs to, outside Trash: the Stream Post or Page
 * with the revision's post id, in any status but Trash. A revision kept
 * without its post's id belongs to the post of its type with its file name
 * in its status, or else with its slug: in its status first, then
 * published, draft or scheduled. Null when there is no such post; $inTrash
 * then says whether the post with the revision's id is in Trash.
 */
function bms_revision_current_post(array $revision, ?bool &$inTrash = null): ?array
{
    $inTrash = false;
    $postType = bms_revision_post_type($revision);
    $postId = (int)($revision['post_id'] ?? 0);
    if ($postId > 0) {
        $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $postId]);
        $row = $stmt->fetch();
        if (is_array($row)) {
            if ((string)$row['post_type'] !== $postType) {
                return null;
            }
            if (in_array((string)$row['status'], ['draft', 'published', 'scheduled'], true)) {
                return bms_database_row_to_content_page($row);
            }
            $inTrash = (string)$row['status'] === 'trash';
            return null;
        }
        // A Page in Trash keeps no posts row: its Trash record keeps its id.
        $trash = bms_db()->prepare('SELECT 1 FROM ' . bms_table('trash') . ' WHERE post_id = :id LIMIT 1');
        $trash->execute(['id' => $postId]);
        $inTrash = $trash->fetchColumn() !== false;
        return null;
    }
    $slug = bms_slugify((string)($revision['slug'] ?? ''));
    $status = (string)($revision['status'] ?? '') === 'published' ? 'published' : 'draft';
    $filename = basename((string)(($revision['original_filename'] ?? '') ?: ($slug . '.md')));
    $current = bms_find_database_content_by_markdown_path(bms_section_for_content($postType, $status), $filename);
    foreach (array_unique([$status, 'published', 'draft', 'scheduled']) as $candidate) {
        $current = $current ?: bms_find_database_content_by_slug_status($slug, $candidate, $postType);
    }
    return $current ?: null;
}

/**
 * The post Restore Over Current writes $revision over
 * (bms_revision_current_post()). It never makes a post: when the post is in
 * Trash, or no longer exists, the restore is refused, and Restore as Draft
 * makes a new draft from the revision.
 */
function bms_revision_post_for_restore(array $revision): array
{
    $current = bms_revision_current_post($revision, $inTrash);
    if ($current !== null) {
        return $current;
    }
    $noun = bms_revision_post_type($revision) === 'page' ? 'Page' : 'post';
    throw new RuntimeException($inTrash
        ? 'The ' . $noun . ' this revision belongs to is in Trash. Restore it from Trash first, or use Restore as Draft.'
        : 'The ' . $noun . ' this revision belongs to no longer exists. Use Restore as Draft to make a new draft from it.');
}

/**
 * Write $revision's text and values over the post it belongs to
 * (bms_revision_post_for_restore()), keeping the post as it stood as a
 * revision first, in one transaction, from the post's held row
 * (bms_change_held_post()). The post keeps its id, its slug and address, and
 * its status, and a scheduled post its publish time. The address of a post
 * that was never public, while the site made it, goes back with the text it
 * was made from (bms_stream_slug_made_again()): it names no text the restore
 * takes away.
 */
function bms_restore_revision_over_current(int $id): array
{
    $revision = bms_get_revision($id);
    if (!$revision) {
        throw new RuntimeException('Revision not found.');
    }
    bms_require_revision_content($revision);
    $revisionPage = bms_revision_page_for_restore($revision);
    if (bms_revision_post_type($revision) === 'page') {
        return bms_restore_page_revision_over_current($revision, $revisionPage);
    }
    $currentPage = bms_revision_post_for_restore($revision);
    require_once __DIR__ . '/auth.php';
    bms_require_content_file_access((string)$currentPage['section'], (string)$currentPage['filename'], 'edit_content', $currentPage);
    $restored = bms_change_held_post($currentPage, static function (array $currentPage) use ($revision, $revisionPage): array {
        $status = (string)$currentPage['status'];
        $section = (string)$currentPage['section'];
        $targetAuthorId = (int)($currentPage['author_id'] ?? 0) ?: null;
        bms_record_revision_from_page($currentPage, $status === 'published' ? 'published' : 'draft', (string)$currentPage['filename'], $targetAuthorId);
        $madeSlug = bms_stream_slug_made_again($currentPage, bms_stored_document_fields($revisionPage), (string)$revisionPage['body']);
        $restored = bms_stored_content_page_with($revisionPage, [
            'slug' => $madeSlug !== '' ? $madeSlug : (string)$currentPage['slug'],
            'status' => $status,
            'scheduled_at' => $status === 'scheduled' ? (string)$currentPage['scheduled_at'] : '',
        ], 'stream');
        $restored['post_id'] = (int)$currentPage['post_id'];
        $restored['id'] = $restored['post_id'];
        $filename = bms_database_content_filename_for_page($restored);
        bms_sync_stream_metadata($restored, $section, $filename, $targetAuthorId ?? bms_revision_original_author_id($revision));
        return $restored + ['filename' => $filename, 'restored_status' => $status];
    });
    bms_keep_earlier_autosave($currentPage);
    bms_settle_markdown_folder_files([$currentPage]);
    return $restored;
}

/**
 * bms_restore_revision_over_current() for a Page's revision: the Page it
 * belongs to gets the revision's title, date, descriptions, robots setting,
 * and body, and keeps its status and its other values. It keeps its slug and
 * address too, but for a Page that was never public whose address the site
 * made: that one is made again from the title put back
 * (bms_page_slug_made_again()), so it names no title the restore takes away.
 * This is decided on the Page's held row. bms_update_existing_page() keeps
 * the Page as it stood as a revision first, in the same transaction, and
 * writes nothing when the Page changed after it was read.
 */
function bms_restore_page_revision_over_current(array $revision, array $revisionPage): array
{
    require_once __DIR__ . '/pages.php';
    $currentPage = bms_revision_post_for_restore($revision);
    bms_require_content_file_access((string)$currentPage['section'], (string)$currentPage['filename'], 'edit_content', $currentPage);
    $restored = bms_content_transaction(static function () use ($currentPage, $revisionPage): array {
        $held = bms_database_row_to_content_page(bms_hold_post($currentPage));
        $status = (string)$currentPage['status'] === 'published' ? 'published' : 'draft';
        $slug = bms_page_slug_made_again($held, (string)($revisionPage['title'] ?? '')) ?: (string)$currentPage['slug'];
        $restored = bms_database_content_page_for_status(array_replace($revisionPage, ['slug' => $slug]), $status, 'page');
        $filename = bms_database_content_filename_for_page($restored);
        bms_update_existing_page($currentPage, $restored, (string)$currentPage['section'], $filename, true);
        return $restored + ['filename' => $filename, 'restored_status' => $status, 'slug_before' => (string)$currentPage['slug']];
    }, 'Check the Page before you try again.');
    bms_keep_earlier_autosave($currentPage);
    bms_settle_markdown_folder_files([$currentPage]);
    return $restored;
}
