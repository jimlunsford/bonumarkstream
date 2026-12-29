<?php

/**
 * Pages and Stream posts in the database: the section and status a post is
 * in, a post's record read as a page, finding and listing posts, pinned
 * posts, and who wrote a post. database.php loads this file.
 */

require_once __DIR__ . '/database.php';

function bms_database_content_enabled(): bool
{
    if (!bms_is_installed() || !bms_has_database_config()) {
        return false;
    }
    try {
        return (string)bms_setting('content_storage_mode', 'database') === 'database';
    } catch (Throwable $e) {
        return true;
    }
}

function bms_content_status_for_section(string $section): string
{
    $section = trim($section, '/');
    if ($section === 'scheduled') {
        return 'scheduled';
    }
    return str_contains($section, 'published') ? 'published' : 'draft';
}

function bms_content_type_for_section(string $section): string
{
    return str_starts_with(trim($section, '/'), 'pages/') ? 'page' : 'stream';
}

function bms_section_for_content(string $postType, string $status): string
{
    $postType = $postType === 'page' ? 'page' : 'stream';
    $status = in_array($status, ['draft', 'published', 'scheduled'], true) ? $status : 'draft';
    if ($postType === 'page') {
        return $status === 'published' ? 'pages/published' : 'pages/drafts';
    }
    if ($status === 'scheduled') {
        return 'scheduled';
    }
    return $status === 'published' ? 'published' : 'drafts';
}

function bms_database_content_columns_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    if (!bms_is_installed() || !bms_has_database_config()) {
        $ready = false;
        return false;
    }
    try {
        $stmt = bms_db()->query('SHOW COLUMNS FROM ' . bms_table('posts') . " LIKE 'content_body'");
        $ready = (bool)$stmt->fetch();
    } catch (Throwable $e) {
        // Asked again next time: this says nothing about the columns.
        bms_log_lookup_failure('bms_database_content_columns_ready', $e);
        return false;
    }
    return $ready;
}

/**
 * True once migration 0030 has added posts.federation_withheld. Only a found
 * column is cached, so a site part way through its upgrade sees the column as
 * soon as the migration adds it.
 */
function bms_posts_federation_withheld_ready(): bool
{
    static $ready = false;
    if ($ready) {
        return true;
    }
    if (!bms_is_installed() || !bms_has_database_config()) {
        return false;
    }
    $stmt = bms_db()->query('SHOW COLUMNS FROM ' . bms_table('posts') . " LIKE 'federation_withheld'");
    $ready = $stmt !== false && (bool)$stmt->fetch();
    return $ready;
}

/**
 * True when this Stream Post is withheld from ActivityPub followers: it was
 * published without reaching them, by an import the owner did not choose to
 * federate (see bms_publication_import()) or while ActivityPub was not
 * recording publications (see bms_activitypub_transition_is_withheld()). A
 * database error is thrown, so a caller deciding whether to federate fails
 * closed.
 */
function bms_post_federation_withheld(int $postId): bool
{
    if ($postId < 1 || !bms_posts_federation_withheld_ready()) {
        return false;
    }
    $stmt = bms_db()->prepare('SELECT federation_withheld FROM ' . bms_table('posts') . ' WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $postId]);
    return (int)$stmt->fetchColumn() === 1;
}

/**
 * Store whether a Stream Post is withheld from ActivityPub followers. With
 * $unlessPublished, a post that is published by now stays as it is marked.
 */
function bms_set_post_federation_withheld(int $postId, bool $withheld, bool $unlessPublished = false): void
{
    if ($postId < 1 || !bms_posts_federation_withheld_ready()) {
        return;
    }
    $stmt = bms_db()->prepare('UPDATE ' . bms_table('posts') . " SET federation_withheld = :withheld WHERE id = :id AND post_type = 'stream'" . ($unlessPublished ? " AND status <> 'published'" : ''));
    $stmt->execute(['withheld' => $withheld ? 1 : 0, 'id' => $postId]);
    bms_stream_sort_key_refresh($postId);
}

function bms_content_front_matter_for_database(array $page): array
{
    $frontMatter = is_array($page['front_matter'] ?? null) ? $page['front_matter'] : [];
    foreach (['seo_title','robots','featured_media','media_gallery','stream_created_at','scheduled_at','link_preview_url','link_preview_title','link_preview_description','link_preview_image','link_preview_site_name','location_place_id','location_name','location_category','location_area','location_locality','location_region','location_country','location_display_mode'] as $key) {
        if (array_key_exists($key, $page) && !array_key_exists($key, $frontMatter)) {
            $frontMatter[$key] = $page[$key];
        }
    }
    return $frontMatter;
}

function bms_database_content_raw(array $page): string
{
    return bms_build_markdown_document([
        'title' => (string)($page['title'] ?? 'Untitled'),
        'slug' => (string)($page['slug'] ?? ''),
        'status' => (string)($page['status'] ?? 'draft'),
        'content_type' => (string)($page['content_type'] ?? $page['post_type'] ?? 'stream'),
        'date' => (string)($page['date'] ?? date('Y-m-d')),
        'description' => (string)($page['description'] ?? ''),
        'category' => (string)($page['category'] ?? 'Stream'),
        'tags' => $page['tags'] ?? [],
        'featured_media' => (string)($page['featured_media'] ?? $page['front_matter']['featured_media'] ?? ''),
        'media_gallery' => bms_normalize_media_gallery($page['media_gallery'] ?? $page['front_matter']['media_gallery'] ?? [], (string)($page['featured_media'] ?? $page['front_matter']['featured_media'] ?? '')),
        'stream_created_at' => (string)($page['stream_created_at'] ?? $page['front_matter']['stream_created_at'] ?? ''),
        'scheduled_at' => (string)($page['scheduled_at'] ?? $page['front_matter']['scheduled_at'] ?? ''),
        'seo_title' => (string)($page['seo_title'] ?? $page['front_matter']['seo_title'] ?? ''),
        'robots' => (string)($page['robots'] ?? $page['front_matter']['robots'] ?? ''),
        'link_preview_url' => (string)($page['link_preview_url'] ?? $page['front_matter']['link_preview_url'] ?? ''),
        'link_preview_title' => (string)($page['link_preview_title'] ?? $page['front_matter']['link_preview_title'] ?? ''),
        'link_preview_description' => (string)($page['link_preview_description'] ?? $page['front_matter']['link_preview_description'] ?? ''),
        'link_preview_image' => (string)($page['link_preview_image'] ?? $page['front_matter']['link_preview_image'] ?? ''),
        'link_preview_site_name' => (string)($page['link_preview_site_name'] ?? $page['front_matter']['link_preview_site_name'] ?? ''),
        'location_place_id' => (string)($page['location_place_id'] ?? $page['front_matter']['location_place_id'] ?? ''),
        'location_name' => (string)($page['location_name'] ?? $page['front_matter']['location_name'] ?? ''),
        'location_category' => (string)($page['location_category'] ?? $page['front_matter']['location_category'] ?? ''),
        'location_area' => (string)($page['location_area'] ?? $page['front_matter']['location_area'] ?? ''),
        'location_locality' => (string)($page['location_locality'] ?? $page['front_matter']['location_locality'] ?? ''),
        'location_region' => (string)($page['location_region'] ?? $page['front_matter']['location_region'] ?? ''),
        'location_country' => (string)($page['location_country'] ?? $page['front_matter']['location_country'] ?? ''),
        'location_display_mode' => (string)($page['location_display_mode'] ?? $page['front_matter']['location_display_mode'] ?? ''),
        'remote_api' => bms_content_is_remote_api_post($page) ? '1' : '',
    ], (string)($page['body'] ?? ''));
}

function bms_database_row_to_content_page(array $row): array
{
    $frontMatter = [];
    $encoded = (string)($row['content_front_matter'] ?? '');
    if ($encoded !== '') {
        $decoded = json_decode($encoded, true);
        if (is_array($decoded)) {
            $frontMatter = $decoded;
        }
    }

    $postType = (string)($row['post_type'] ?? 'stream') === 'page' ? 'page' : 'stream';
    $rawStatus = (string)($row['status'] ?? 'draft');
    $status = in_array($rawStatus, ['draft', 'published', 'scheduled'], true) ? $rawStatus : 'draft';
    $section = bms_section_for_content($postType, $status);
    $slug = bms_slugify(bms_slug_before_trash((string)($row['slug'] ?? '')));
    $filename = basename((string)($row['markdown_path'] ?? ''));
    if ($filename === '' || $filename === '.') {
        $filename = $slug . '.md';
    }
    $body = (string)($row['content_body'] ?? '');
    $path = trim((string)($row['markdown_path'] ?? ''));

    $date = (string)($row['date_published'] ?? '');
    if ($date === '' || $date === '0000-00-00') {
        $date = substr((string)($row['published_at'] ?? $row['created_at'] ?? date('Y-m-d')), 0, 10);
    }
    $streamCreatedAt = (string)($frontMatter['stream_created_at'] ?? ($row['published_at'] ?? $row['created_at'] ?? ''));
    if ($status === 'published' && trim((string)($row['scheduled_at'] ?? '')) !== '') {
        $streamCreatedAt = (string)$row['scheduled_at'];
    } elseif ($status === 'published' && trim((string)($row['published_at'] ?? '')) !== '') {
        $streamCreatedAt = (string)$row['published_at'];
    }

    $page = [
        'post_id' => (int)($row['id'] ?? 0),
        'author_id' => isset($row['author_id']) ? (int)$row['author_id'] : 0,
        'title' => (string)($row['title'] ?? ($postType === 'page' ? 'Untitled Page' : 'Untitled')),
        'slug' => $slug,
        'status' => $status,
        'content_type' => $postType,
        'post_type' => $postType,
        'description' => (string)($row['description'] ?? ''),
        'category' => (string)($row['category'] ?? ($postType === 'page' ? 'Page' : 'Stream')),
        'category_slug' => (string)($row['category_slug'] ?? ($postType === 'page' ? 'page' : 'stream')),
        'date' => $date,
        'created_at' => (string)($row['created_at'] ?? ''),
        'updated_at' => (string)($row['updated_at'] ?? ''),
        'published_at' => (string)($row['published_at'] ?? ''),
        'scheduled_at' => (string)($row['scheduled_at'] ?? $frontMatter['scheduled_at'] ?? ''),
        'content_hash' => (string)($row['content_hash'] ?? ''),
        'is_pinned' => $postType === 'stream' && $status === 'published' && !empty($row['is_pinned']),
        'pinned_at' => $postType === 'stream' && $status === 'published' ? (string)($row['pinned_at'] ?? '') : '',
        'date_published' => (string)($row['date_published'] ?? ''),
        'body' => $body,
        'front_matter' => $frontMatter,
        'featured_media' => (string)($frontMatter['featured_media'] ?? ''),
        'media_gallery' => bms_normalize_media_gallery($frontMatter['media_gallery'] ?? [], (string)($frontMatter['featured_media'] ?? '')),
        'stream_created_at' => $streamCreatedAt,
        'seo_title' => (string)($frontMatter['seo_title'] ?? ''),
        'robots' => (string)($frontMatter['robots'] ?? ''),
        'link_preview_url' => (string)($frontMatter['link_preview_url'] ?? ''),
        'link_preview_title' => (string)($frontMatter['link_preview_title'] ?? ''),
        'link_preview_description' => (string)($frontMatter['link_preview_description'] ?? ''),
        'link_preview_image' => (string)($frontMatter['link_preview_image'] ?? ''),
        'link_preview_site_name' => (string)($frontMatter['link_preview_site_name'] ?? ''),
        'location_place_id' => (string)($frontMatter['location_place_id'] ?? ''),
        'location_name' => (string)($frontMatter['location_name'] ?? ''),
        'location_category' => (string)($frontMatter['location_category'] ?? ''),
        'location_area' => (string)($frontMatter['location_area'] ?? ''),
        'location_locality' => (string)($frontMatter['location_locality'] ?? ''),
        'location_region' => (string)($frontMatter['location_region'] ?? ''),
        'location_country' => (string)($frontMatter['location_country'] ?? ''),
        'location_display_mode' => (string)($frontMatter['location_display_mode'] ?? ''),
        'filename' => $filename,
        'path' => $path !== '' ? bms_root_path($path) : '',
        'markdown_path' => $path,
        'section' => $section,
        'content_status' => $status,
        'content_storage' => 'database',
    ];
    $page['raw'] = bms_database_content_raw($page);
    return $page;
}

function bms_database_slug_exists(string $slug, string $currentSlug = '', string $postType = ''): bool
{
    if (!bms_database_content_enabled() || !bms_database_content_columns_ready()) {
        return false;
    }
    $slug = bms_slugify($slug);
    $currentSlug = bms_slugify($currentSlug);
    if ($slug === $currentSlug) {
        return false;
    }
    try {
        $sql = 'SELECT COUNT(*) FROM ' . bms_table('posts') . ' WHERE slug = :slug';
        $params = ['slug' => $slug];
        if ($postType === 'stream' || $postType === 'page') {
            $sql .= ' AND post_type = :post_type';
            $params['post_type'] = $postType;
        }
        $pdo = bms_db();
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        if ((int)$stmt->fetchColumn() > 0 || ($postType !== 'page' && bms_trashed_post_with_slug($slug) !== null)) {
            return true;
        }
        if ($postType !== 'stream' || !bms_database_table_exists($pdo, bms_table('activitypub_permalink_aliases'))) {
            return false;
        }

        $current = $pdo->prepare('SELECT id FROM ' . bms_table('posts') . ' WHERE slug = :slug AND post_type = :post_type LIMIT 1');
        $current->execute(['slug' => $currentSlug, 'post_type' => 'stream']);
        $currentPostId = max(0, (int)($current->fetchColumn() ?: 0));
        $aliasSql = 'SELECT COUNT(*) FROM ' . bms_table('activitypub_permalink_aliases') . ' WHERE slug = :slug';
        $aliasParams = ['slug' => $slug];
        if ($currentPostId > 0) {
            $aliasSql .= ' AND post_id <> :post_id';
            $aliasParams['post_id'] = $currentPostId;
        }
        $alias = $pdo->prepare($aliasSql);
        $alias->execute($aliasParams);
        return (int)$alias->fetchColumn() > 0;
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_database_slug_exists', $e);
        return false;
    }
}

/**
 * Whether every one of $slugs is, or was, another Stream Post's than the one
 * with the id $postId: a post's in any status, one's in Trash, an earlier
 * address ActivityPub keeps, a waiting Markdown Folders file's, or one a
 * revision names. An address the site numbers, as in hello-2, says that the
 * ones before it were taken (bms_first_free_slug()).
 */
function bms_stream_slugs_were_held(array $slugs, int $postId): bool
{
    $slugs = array_values(array_unique(array_map('bms_slugify', $slugs)));
    if ($slugs === [] || !bms_database_content_enabled() || !bms_database_content_columns_ready()) {
        return false;
    }
    $marks = implode(', ', array_fill(0, count($slugs), '?'));
    $typed = bms_revisions_post_type_ready() ? " AND post_type = 'stream'" : '';
    $held = [];
    try {
        $pdo = bms_db();
        $queries = [
            [' FROM ' . bms_table('posts') . " WHERE post_type = 'stream' AND id <> ? AND slug IN (" . $marks . ')', true],
            [' FROM ' . bms_table('trash') . " WHERE original_status NOT IN ('page_draft', 'page_published') AND slug IN (" . $marks . ')', false],
            [' FROM ' . bms_table('revisions') . ' WHERE (post_id IS NULL OR post_id <> ?)' . $typed . ' AND slug IN (' . $marks . ')', true],
        ];
        if (bms_database_table_exists($pdo, bms_table('activitypub_permalink_aliases'))) {
            $queries[] = [' FROM ' . bms_table('activitypub_permalink_aliases') . ' WHERE post_id <> ? AND slug IN (' . $marks . ')', true];
        }
        foreach ($queries as [$from, $exceptPost]) {
            $stmt = $pdo->prepare('SELECT DISTINCT slug' . $from);
            $stmt->execute(array_merge($exceptPost ? [$postId] : [], $slugs));
            $held += array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN), true);
        }
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_stream_slugs_were_held', $e);
        return false;
    }
    foreach ($slugs as $slug) {
        // No post has a reserved slug, so it counts as held: the site numbers
        // past it.
        if (!bms_stream_slug_is_reserved($slug) && !isset($held[$slug]) && !is_file(bms_content_path('published/' . $slug . '.md')) && !is_file(bms_content_path('drafts/' . $slug . '.md'))) {
            return false;
        }
    }
    return true;
}

/**
 * Whether the Stream Post or Page $page, as it is stored, was ever public, so
 * its address may be known. A post that is out is. So is one that keeps a time
 * it was published at, that ActivityPub has sent, or was told to leave out
 * once it was published (federation_withheld), or that a revision shows
 * published: scheduling a post clears its time, and moving one to Drafts
 * keeps it as a published revision. Versions before v0.8.0 gave a post
 * moved to Drafts a new id, so a published revision of a post that is gone
 * counts by its address. When this can't be read, the answer is yes: the
 * address then stays.
 */
function bms_post_was_public(array $page): bool
{
    $publishedAt = trim((string)($page['published_at'] ?? ''));
    if ((string)($page['status'] ?? '') === 'published' || ($publishedAt !== '' && !str_starts_with($publishedAt, '0000-00-00'))) {
        return true;
    }
    $postId = (int)($page['post_id'] ?? 0);
    try {
        if (bms_post_federation_withheld($postId)) {
            return true;
        }
        $pdo = bms_db();
        $isPage = (string)($page['post_type'] ?? $page['content_type'] ?? 'stream') === 'page';
        $typed = bms_revisions_post_type_ready() ? " AND r.post_type = '" . ($isPage ? 'page' : 'stream') . "'" : '';
        foreach ([
            ['SELECT 1 FROM ' . bms_table('activitypub_local_objects') . ' WHERE post_id = ? LIMIT 1', $postId],
            ['SELECT 1 FROM ' . bms_table('revisions') . " r WHERE r.post_id = ? AND r.status = 'published'" . $typed . ' LIMIT 1', $postId],
            ['SELECT 1 FROM ' . bms_table('revisions') . ' r LEFT JOIN ' . bms_table('posts') . " p ON p.id = r.post_id WHERE r.slug = ? AND r.status = 'published'" . $typed . ' AND p.id IS NULL LIMIT 1', bms_slugify((string)($page['slug'] ?? ''))],
        ] as [$sql, $parameter]) {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$parameter]);
            if ($stmt->fetchColumn() !== false) {
                return true;
            }
        }
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_post_was_public', $e);
        return true;
    }
    return false;
}

function bms_find_database_content_by_slug_status(string $slug, string $status = 'published', string $postType = 'stream'): ?array
{
    if (!bms_database_content_enabled() || !bms_database_content_columns_ready()) {
        return null;
    }
    try {
        $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE slug = :slug AND status = :status AND post_type = :post_type LIMIT 1');
        $stmt->execute(['slug' => bms_slugify($slug), 'status' => in_array($status, ['draft', 'published', 'scheduled'], true) ? $status : 'draft', 'post_type' => $postType === 'page' ? 'page' : 'stream']);
        $row = $stmt->fetch();
        return is_array($row) ? bms_database_row_to_content_page($row) : null;
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_find_database_content_by_slug_status', $e);
        return null;
    }
}

/**
 * The posts row of the post of $postType, other than the one with the id
 * $exceptPostId, that holds $slug in one of $statuses (draft, scheduled,
 * published, trash), or null. A Stream Post in Trash is one Restore gives
 * the slug back to. A lookup that fails answers null, as
 * bms_find_database_content_by_slug_status() does.
 */
function bms_post_holding_slug(string $slug, array $statuses, string $postType = 'stream', int $exceptPostId = 0): ?array
{
    $statuses = array_values(array_intersect(['draft', 'scheduled', 'published', 'trash'], $statuses));
    if ($statuses === [] || !bms_database_content_enabled() || !bms_database_content_columns_ready()) {
        return null;
    }
    $params = ['slug' => bms_slugify($slug), 'post_type' => $postType === 'page' ? 'page' : 'stream', 'except_id' => max(0, $exceptPostId)];
    $placeholders = [];
    foreach ($statuses as $index => $status) {
        $placeholders[] = ':status' . $index;
        $params['status' . $index] = $status;
    }
    try {
        $stmt = bms_db()->prepare('SELECT id, title, slug, status, post_type, content_body, content_front_matter, created_at, published_at, scheduled_at FROM ' . bms_table('posts') . ' WHERE slug = :slug AND post_type = :post_type AND id <> :except_id AND status IN (' . implode(', ', $placeholders) . ') ORDER BY id ASC LIMIT 1');
        $stmt->execute($params);
        $row = $stmt->fetch();
        if (!is_array($row) && $params['post_type'] === 'stream' && in_array('trash', $statuses, true)) {
            $row = bms_trashed_post_with_slug($params['slug'], $params['except_id']);
        }
        return is_array($row) ? $row : null;
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_post_holding_slug', $e);
        return null;
    }
}

/**
 * The Stream Post, other than the one with the id $postId, that keeps a
 * Stream Post with $slug from becoming $status: a scheduled post when
 * $status is published, and a published post when it is scheduled. Once a
 * published post has a scheduled post's slug, the scheduled post cannot be
 * published at its time. Null for any other status, or when no post holds
 * the slug that way.
 */
function bms_stream_slug_blocker(string $slug, string $status, int $postId): ?array
{
    $other = ['published' => 'scheduled', 'scheduled' => 'published'][$status] ?? '';
    return $other === '' ? null : bms_post_holding_slug($slug, [$other], 'stream', $postId);
}

/** Why a post was not published or scheduled: $holder, from bms_stream_slug_blocker(), already uses its slug. */
function bms_stream_slug_blocker_message(array $holder): string
{
    return 'The ' . ((string)($holder['status'] ?? '') === 'scheduled' ? 'scheduled' : 'published') . ' post “' . bms_post_name_for_message($holder) . '” already uses this slug. Change its slug or this post\'s slug first.';
}

/**
 * The title Admin lists a Stream Post with, and names it by: its Internal
 * title, or, while that is only the name the site gave the post's own first
 * file (bms_stream_stored_name_words()), the one a save makes now. $post is a
 * post as it is read, or a row with its text and its content_front_matter.
 */
function bms_stream_listed_title(array $post): string
{
    $title = trim((string)($post['title'] ?? ''));
    if (!str_starts_with($title, 'bms ') || (string)($post['post_type'] ?? 'stream') === 'page') {
        return $title;
    }
    require_once __DIR__ . '/renderer.php';
    if (!is_array($post['front_matter'] ?? null)) {
        $post = bms_database_row_to_content_page(['content_body' => $post['content_body'] ?? $post['body'] ?? ''] + $post);
    }
    $media = bms_stream_first_media($post);
    return $title !== bms_stream_stored_name_words($media) ? $title
        : bms_stream_generated_post_title((string)($post['body'] ?? ''), bms_stream_public_datetime_on_site_clock($post), $media);
}

/**
 * The columns of the posts table $alias that bms_with_listed_post_title()
 * reads, for a list of comments or replies. The post's text is read only
 * where its title can need it.
 */
function bms_listed_post_columns(string $alias): string
{
    $needed = static fn(string $column, string $as): string => "CASE WHEN {$alias}.title LIKE 'bms %' THEN {$alias}.{$column} END AS {$as}";
    return "{$alias}.title AS post_title, {$alias}.status AS post_status, {$alias}.published_at AS post_published_at, {$alias}.scheduled_at AS post_scheduled_at, "
        . $needed('content_body', 'post_body') . ', ' . $needed('content_front_matter', 'post_front_matter');
}

/** A comment's or a reply's $row, whose post is in the columns of bms_listed_post_columns(), with bms_stream_listed_title() as its post_title. */
function bms_with_listed_post_title(array $row): array
{
    $row['post_title'] = bms_stream_listed_title(['title' => $row['post_title'] ?? '', 'status' => $row['post_status'] ?? '', 'content_body' => $row['post_body'] ?? '', 'content_front_matter' => $row['post_front_matter'] ?? '', 'published_at' => $row['post_published_at'] ?? '', 'scheduled_at' => $row['post_scheduled_at'] ?? '']);
    return array_diff_key($row, ['post_status' => true, 'post_body' => true, 'post_front_matter' => true, 'post_published_at' => true, 'post_scheduled_at' => true]);
}

/** A post's title for a message, or the start of its text when it has none. */
function bms_post_name_for_message(array $row): string
{
    $title = bms_stream_listed_title($row);
    if ($title === '') {
        $title = bms_stream_limit_text(bms_stream_clean_text_for_seo((string)($row['content_body'] ?? $row['body'] ?? '')), 72, '…');
    }
    return $title !== '' ? $title : 'Untitled';
}

function bms_find_database_content_by_markdown_path(string $section, string $filename): ?array
{
    if (!bms_database_content_enabled() || !bms_database_content_columns_ready()) {
        return null;
    }
    $section = trim(str_replace('\\', '/', $section), '/');
    $status = bms_content_status_for_section($section);
    $postType = bms_content_type_for_section($section);
    $path = 'content/' . $section . '/' . basename($filename);
    $slug = bms_slugify(pathinfo(basename($filename), PATHINFO_FILENAME));
    try {
        $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE ((markdown_path = :markdown_path) OR (slug = :slug)) AND status = :status AND post_type = :post_type LIMIT 1');
        $stmt->execute(['markdown_path' => $path, 'slug' => $slug, 'status' => $status, 'post_type' => $postType]);
        $row = $stmt->fetch();
        return is_array($row) ? bms_database_row_to_content_page($row) : null;
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_find_database_content_by_markdown_path', $e);
        return null;
    }
}

/**
 * The Stream Post or Page whose posts row has the id $postId, as
 * bms_find_database_content_by_markdown_path() returns one, while the row's
 * status and type are those of one of $sections (drafts, published,
 * scheduled, pages/drafts, pages/published). A row in Trash, or in another
 * section, is not found, as a file in another section is not (Work 65F).
 */
function bms_find_database_content_by_id(int $postId, array $sections): ?array
{
    if ($postId < 1 || !bms_database_content_enabled() || !bms_database_content_columns_ready()) {
        return null;
    }
    try {
        $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $postId]);
        $row = $stmt->fetch();
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_find_database_content_by_id', $e);
        return null;
    }
    if (!is_array($row)) {
        return null;
    }
    foreach ($sections as $section) {
        $section = trim(str_replace('\\', '/', (string)$section), '/');
        if (in_array($section, ['drafts', 'published', 'scheduled', 'pages/drafts', 'pages/published'], true)
            && (string)($row['status'] ?? '') === bms_content_status_for_section($section)
            && (string)($row['post_type'] ?? '') === bms_content_type_for_section($section)) {
            return bms_database_row_to_content_page($row);
        }
    }
    return null;
}

/**
 * The post id $input, an Admin request's query ($_GET) or form ($_POST),
 * names in $name; 0 when it names none. A screen reads it from its address,
 * as id, and an action from its form, as post_id, where each read the post's
 * file. A form field is never named id: it would take the place of the
 * form's own id in scripts.
 */
function bms_request_content_id(array $input, string $name = 'id'): int
{
    $value = $input[$name] ?? '';
    if (!is_string($value) || preg_match('/^[1-9][0-9]{0,17}$/', trim($value)) !== 1) {
        return 0;
    }
    return (int)trim($value);
}

/**
 * The Stream Post or Page an Admin request names (Work 65F): by its id, in
 * one of $sections, or, from an address or a form made before Admin named
 * content by its id, by $legacySection and $legacyFile, as before. Null when
 * there is none: an unknown id, a row in Trash or in another section, or a
 * file with no row.
 */
function bms_admin_request_content(int $postId, array $sections, string $legacySection, string $legacyFile): ?array
{
    if ($postId > 0) {
        return bms_find_database_content_by_id($postId, $sections);
    }
    $legacyFile = basename($legacyFile);
    if ($legacySection === '' || $legacyFile === '') {
        return null;
    }
    return bms_find_database_content_by_markdown_path($legacySection, $legacyFile);
}

/** The Admin editor of a Stream Post or a Page, by its id; '' without one. */
function bms_admin_content_edit_url(array $page): string
{
    $postId = (int)($page['post_id'] ?? 0);
    if ($postId < 1) {
        return '';
    }
    $postType = (string)($page['post_type'] ?? $page['content_type'] ?? 'stream');
    return bms_admin_url(($postType === 'page' ? 'page-edit.php' : 'edit.php') . '?id=' . $postId);
}

/**
 * A GET for an Admin screen at an address made before Work 65F, which named
 * a Stream Post or a Page by its section and file, goes to the screen's
 * address by id: $script with $name set to $postId and the rest of the
 * query string kept, less the $legacy names. A GET that names the post by
 * $name is at that address already, and a POST, from a page opened before,
 * is answered where it was sent.
 */
function bms_admin_redirect_to_content_id(string $script, int $postId, array $legacy = ['type', 'file'], string $name = 'id'): void
{
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST' || $postId < 1 || isset($_GET[$name])) {
        return;
    }
    $query = $_GET;
    foreach ($legacy as $legacyName) {
        unset($query[$legacyName]);
    }
    unset($query[$name]);
    bms_redirect(bms_admin_url($script . '?' . http_build_query([$name => $postId] + $query)));
}

function bms_list_database_content_for_section(string $section): array
{
    if (!bms_database_content_enabled() || !bms_database_content_columns_ready()) {
        return [];
    }
    $section = trim(str_replace('\\', '/', $section), '/');
    $status = bms_content_status_for_section($section);
    $postType = bms_content_type_for_section($section);
    try {
        $stmt = bms_db()->prepare("SELECT * FROM " . bms_table('posts') . " WHERE status = :status AND post_type = :post_type ORDER BY CASE WHEN status = 'scheduled' THEN COALESCE(scheduled_at, created_at) ELSE COALESCE(published_at, created_at) END DESC, id DESC");
        $stmt->execute(['status' => $status, 'post_type' => $postType]);
        $rows = $stmt->fetchAll() ?: [];
        return array_map('bms_database_row_to_content_page', $rows);
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_list_database_content_for_section', $e);
        return [];
    }
}

function bms_is_pinned_stream_post(array $page): bool
{
    return (string)($page['post_type'] ?? $page['content_type'] ?? 'stream') === 'stream'
        && (string)($page['status'] ?? $page['content_status'] ?? '') === 'published'
        && !empty($page['is_pinned']);
}

function bms_list_pinned_stream_posts(): array
{
    if (!bms_database_content_enabled() || !bms_database_content_columns_ready()) {
        return [];
    }

    try {
        $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE status = :status AND post_type = :post_type AND is_pinned = 1 ORDER BY pinned_at DESC, id DESC');
        $stmt->execute(['status' => 'published', 'post_type' => 'stream']);
        $rows = $stmt->fetchAll() ?: [];
        return array_map('bms_database_row_to_content_page', $rows);
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_list_pinned_stream_posts', $e);
        return [];
    }
}

/**
 * Pin or unpin a published Stream Post: the post $page names when it is
 * given (found by its id, Work 65F), or the one with $filename.
 */
function bms_set_stream_post_pinned_state(string $filename, bool $pinned, ?array $page = null): array
{
    if (!bms_database_content_enabled() || !bms_database_content_columns_ready()) {
        throw new RuntimeException('Pinned posts are not available until the database upgrade has completed.');
    }

    $filename = basename($page !== null ? (string)($page['filename'] ?? '') : $filename);
    if ($filename === '') {
        throw new RuntimeException('A published stream post is required.');
    }

    $page ??= bms_find_database_content_by_markdown_path('published', $filename);
    if (!is_array($page) || !bms_is_stream_post($page)) {
        throw new RuntimeException('Only published stream posts can be pinned.');
    }

    $postId = (int)($page['post_id'] ?? 0);
    if ($postId < 1) {
        throw new RuntimeException('The published stream post could not be found.');
    }

    $sql = $pinned
        ? 'UPDATE ' . bms_table('posts') . ' SET is_pinned = 1, pinned_at = NOW(), updated_at = NOW() WHERE id = :id AND status = :status AND post_type = :post_type'
        : 'UPDATE ' . bms_table('posts') . ' SET is_pinned = 0, pinned_at = NULL, updated_at = NOW() WHERE id = :id AND status = :status AND post_type = :post_type';
    $stmt = bms_db()->prepare($sql);
    $stmt->execute(['id' => $postId, 'status' => 'published', 'post_type' => 'stream']);
    if ($stmt->rowCount() < 1) {
        throw new RuntimeException('The published stream post could not be updated.');
    }
    bms_stream_sort_key_refresh($postId);

    $page['is_pinned'] = $pinned;
    $page['pinned_at'] = $pinned ? gmdate('Y-m-d H:i:s') : '';
    return $page;
}

function bms_find_post_by_slug_status(string $slug, string $status, string $postType = 'stream'): ?array
{
    if (!bms_is_installed()) {
        return null;
    }
    $postType = $postType === 'page' ? 'page' : 'stream';
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE slug = :slug AND status = :status AND post_type = :post_type LIMIT 1');
    $stmt->execute(['slug' => bms_slugify($slug), 'status' => $status, 'post_type' => $postType]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

function bms_find_post_by_markdown_path(string $section, string $filename): ?array
{
    if (!bms_is_installed()) {
        return null;
    }
    $section = trim(str_replace('\\', '/', $section), '/');
    if (!in_array($section, ['published', 'drafts', 'scheduled', 'pages/published', 'pages/drafts'], true)) {
        $section = $section === 'published' ? 'published' : 'drafts';
    }
    $status = trim($section, '/') === 'scheduled' ? 'scheduled' : (str_contains($section, 'published') ? 'published' : 'draft');
    $path = 'content/' . $section . '/' . basename($filename);
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE markdown_path = :markdown_path AND status = :status LIMIT 1');
    $stmt->execute(['markdown_path' => $path, 'status' => $status]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

function bms_content_author_id_for_file(string $section, string $filename): ?int
{
    try {
        $post = bms_find_post_by_markdown_path($section, $filename);
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_content_author_id_for_file', $e);
        return null;
    }
    $authorId = (int)($post['author_id'] ?? 0);
    return $authorId > 0 ? $authorId : null;
}

function bms_post_author_id_by_id(int $postId): ?int
{
    if ($postId < 1 || !bms_is_installed()) {
        return null;
    }
    try {
        $stmt = bms_db()->prepare('SELECT author_id FROM ' . bms_table('posts') . ' WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $postId]);
        $authorId = (int)$stmt->fetchColumn();
        return $authorId > 0 ? $authorId : null;
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_post_author_id_by_id', $e);
        return null;
    }
}

function bms_content_subject_for_file(string $section, string $filename, array $page = []): array
{
    $section = trim(str_replace('\\', '/', $section), '/');
    if (!in_array($section, ['published', 'drafts', 'scheduled', 'pages/published', 'pages/drafts'], true)) {
        $section = $section === 'published' ? 'published' : 'drafts';
    }
    $post = null;
    try {
        $post = bms_find_post_by_markdown_path($section, $filename);
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_content_subject_for_file', $e);
        $post = null;
    }
    return array_replace($page, [
        'author_id' => (int)($post['author_id'] ?? 0),
        'post_id' => (int)($post['id'] ?? 0),
        'section' => $section,
        'filename' => basename($filename),
    ]);
}
