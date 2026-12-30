<?php
require_once __DIR__ . '/renderer.php';
require_once __DIR__ . '/scheduler.php';

/**
 * Update one existing Page and its terms without replacing its database
 * identity. With $keepRevision, the Page as it stood is kept as a revision
 * first, in the same transaction, so a save that fails keeps none.
 */
function bms_update_existing_page(array $original, array $updated, string $section, string $filename, bool $keepRevision = false): void
{
    $postId = (int)($original['post_id'] ?? $original['id'] ?? 0);
    if ($postId < 1 || (string)($original['post_type'] ?? $original['content_type'] ?? '') !== 'page'
        || (string)($updated['content_type'] ?? $updated['post_type'] ?? '') !== 'page'
        || !in_array($section, ['pages/drafts', 'pages/published'], true)
        || $filename !== bms_database_content_filename_for_page($updated)
        || !bms_database_content_columns_ready()) {
        throw new RuntimeException('An existing database Page is required.');
    }

    $pdo = bms_db();
    $ownsTransaction = !$pdo->inTransaction();
    $savepoint = 'bms_page_update_' . bin2hex(random_bytes(8));
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    } else {
        $pdo->exec('SAVEPOINT ' . $savepoint);
    }
    try {
        $statement = $pdo->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE id = :id FOR UPDATE');
        $statement->execute(['id' => $postId]);
        $current = $statement->fetch();
        if (!is_array($current) || (string)$current['post_type'] !== 'page') {
            throw new RuntimeException('The existing Page could not be found.');
        }
        foreach (['slug', 'status', 'markdown_path', 'content_hash'] as $field) {
            if ((string)$current[$field] !== (string)($original[$field] ?? '')) {
                throw new BmsStreamPostChanged('The Page changed before it could be saved. Reload it and try again.');
            }
        }

        $status = $section === 'pages/published' ? 'published' : 'draft';
        $collision = $pdo->prepare('SELECT id FROM ' . bms_table('posts') . ' WHERE post_type = :post_type AND slug = :slug AND status = :status AND id <> :id LIMIT 1');
        $collision->execute(['post_type' => 'page', 'slug' => bms_slugify((string)$updated['slug']), 'status' => $status, 'id' => $postId]);
        if ($collision->fetchColumn() !== false) {
            throw new RuntimeException('Another page already uses this slug.');
        }
        if ($keepRevision) {
            bms_record_revision_from_page(
                bms_database_row_to_content_page($current),
                (string)$current['status'] === 'published' ? 'published' : 'draft',
                basename((string)$current['markdown_path']),
                isset($current['author_id']) ? (int)$current['author_id'] : null
            );
        }

        // The editor owns these fields. Retain saved metadata that it does not
        // expose, rather than replacing it with defaults from parsed Markdown.
        $page = bms_database_row_to_content_page($current);
        $page['tags'] = bms_normalize_terms($page['front_matter']['tags'] ?? []);
        foreach (['title', 'slug', 'date', 'description', 'seo_title', 'robots', 'body'] as $field) {
            $page[$field] = $updated[$field];
            if ($field !== 'body') {
                $page['front_matter'][$field] = $updated[$field];
            }
        }
        $page['status'] = $page['content_status'] = $status;
        $page['front_matter']['status'] = $status;
        $page['post_id'] = $page['id'] = $postId;
        $page['raw'] = bms_database_content_raw($page);
        $authorId = isset($current['author_id']) ? (int)$current['author_id'] : null;
        // The unique type/slug/status key also rejects a competing target write.
        // Page transitions do not dispatch Stream publication integrations.
        if (bms_upsert_database_content($page, $section, $filename, $authorId) !== $postId) {
            throw new RuntimeException('The existing Page identity was not preserved.');
        }
        if ($ownsTransaction) {
            $pdo->commit();
        } else {
            $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            if ($ownsTransaction) {
                $pdo->rollBack();
            } else {
                $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
        }
        throw $e;
    }
}


function bms_page_meta_value(array $page, string $key, string $default = ''): string
{
    return (string)($page[$key] ?? ($page['front_matter'][$key] ?? $default));
}

function bms_page_seo_title(array $page): string
{
    $seoTitle = trim(bms_page_meta_value($page, 'seo_title', ''));
    if ($seoTitle !== '') {
        return bms_stream_limit_text($seoTitle, 65, '…');
    }

    return bms_page_generated_seo_title((string)($page['title'] ?? 'Untitled Page'));
}

function bms_page_seo_description(array $page): string
{
    $description = trim((string)($page['description'] ?? $page['front_matter']['description'] ?? ''));
    if ($description === '') {
        return bms_plain_excerpt((string)($page['body'] ?? ''), 160);
    }
    // A description the save made from the Page's text is plain text and is
    // used as it is: cleaning it again would take out tag-like text a code
    // span kept, such as "<div>".
    if (bms_stream_text_is_generated($description, static fn(): string => bms_plain_excerpt((string)($page['body'] ?? ''), 160))) {
        return $description;
    }
    return bms_plain_excerpt($description, 160);
}

function bms_page_robots_directive(array $page): string
{
    $explicit = strtolower(trim(bms_page_meta_value($page, 'robots', '')));
    if ($explicit === '') {
        return '';
    }
    return preg_replace('/[^a-z,\s-]+/', '', $explicit) ?? '';
}

function bms_render_page(array $page): string
{
    $siteNameRaw = (string)bms_setting_or_config('site_name');
    $titleRaw = trim((string)($page['title'] ?? 'Untitled Page')) ?: 'Untitled Page';
    $seoTitleRaw = bms_page_seo_title($page);
    $descriptionRaw = bms_page_seo_description($page);
    $bodyHtml = (string)bms_content_with_media_names($page, static fn(): string => bms_markdown_to_html((string)($page['body'] ?? ''), true));
    $robotsDirective = bms_page_robots_directive($page);
    $robotsMeta = $robotsDirective !== '' ? '<meta name="robots" content="' . htmlspecialchars($robotsDirective, ENT_QUOTES, 'UTF-8') . '">' : '';

    return bms_render_public_theme_template('page', [
        'site_name' => $siteNameRaw,
        'title' => $seoTitleRaw,
        'seo_title_primary' => bms_seo_strip_site_title($seoTitleRaw, $siteNameRaw),
        'page_title' => $titleRaw,
        'description' => $descriptionRaw,
        'canonical' => bms_site_url(bms_page_relative_directory_for_page($page) . '/'),
        'image_meta' => bms_public_share_image_tags(),
        'robots_meta' => $robotsMeta,
        'style_url' => bms_asset_url('assets/style.css'),
        'script_url' => bms_asset_url('assets/stream.js'),
        'theme_stylesheet_links' => bms_public_theme_stylesheet_links(),
        'favicon_tags' => bms_site_favicon_tags(),
        'theme_script_tags' => bms_public_theme_script_tags(),
        'body_class' => bms_public_theme_class('page'),
        'header_html' => bms_render_public_header('page', null, bms_page_relative_directory_for_page($page) . '/'),
        'footer_html' => bms_render_public_footer(bms_page_relative_directory_for_page($page) . '/'),
        'page' => $page,
        'body_html' => $bodyHtml,
        'edit_url' => !bms_static_site_export_rendering() && bms_current_user_can('manage_pages') ? bms_admin_content_edit_url($page + ['post_type' => 'page']) : '',
    ]);
}

function bms_find_published_page_by_slug(string $slug): ?array
{
    $slug = bms_slugify($slug);
    $databasePage = bms_find_database_content_by_slug_status($slug, 'published', 'page');
    if ($databasePage && bms_is_page($databasePage)) {
        return $databasePage;
    }
    return null;
}

function bms_is_page(array $page): bool
{
    return bms_normalize_content_type((string)($page['content_type'] ?? $page['post_type'] ?? 'page')) === 'page';
}

function bms_handle_page_route(): void
{
    if (!bms_is_installed()) {
        bms_redirect_to_installer();
    }
    bms_maybe_publish_due_scheduled_posts_for_public_request('page');
    $slug = bms_slugify(bms_request_text($_GET, 'slug'));
    $page = bms_find_published_page_by_slug($slug);
    if (!$page) {
        http_response_code(404);
        echo bms_render_public_not_found('page', 'Page not found.', 'The requested page could not be found.');
        return;
    }
    echo bms_render_page($page);
}


/**
 * Publish a draft Page ($status 'published'), or move a published Page back
 * to drafts ($status 'draft'), as Admin -> Pages does. The form names the
 * Page by its id (Work 65F); a form from a page opened before names it by
 * its file. Moving a Page to drafts keeps it as a revision, as unpublishing
 * a Stream Post keeps one. Returns the Page as it was and as it now is.
 *
 * @return array{0:array,1:array}
 */
function bms_page_move_to_status(int $postId, string $file, string $status): array
{
    $publish = $status === 'published';
    $section = $publish ? 'pages/drafts' : 'pages/published';
    $page = bms_admin_request_content($postId, [$section], $section, $file);
    if (!$page) {
        throw new RuntimeException($publish ? 'Draft page not found.' : 'Published page not found.');
    }
    bms_require_content_file_access($section, (string)$page['filename'], 'publish_content', $page);
    $moved = bms_move_post_to_status($page, $publish ? 'published' : 'draft', 'page', $publish ? 'A published page already uses this slug.' : 'A draft page already uses this slug.',
        static fn(array $moved, string $filename) => bms_update_existing_page($page, $moved, $publish ? 'pages/published' : 'pages/drafts', $filename, !$publish));
    return [$page, $moved];
}

function bms_page_trash_original_status(string $status): string
{
    return $status === 'published' ? 'page_published' : 'page_draft';
}

function bms_page_status_from_trash_status(string $originalStatus): string
{
    return $originalStatus === 'page_published' ? 'published' : 'draft';
}

function bms_page_trash_label(string $originalStatus): string
{
    return bms_page_status_from_trash_status($originalStatus) === 'published' ? 'Published Page' : 'Draft Page';
}

/**
 * Move a Page to Trash (Work 66D): its Trash copy, with its text, is written
 * and its row and terms removed in one transaction, so either the Page is in
 * Trash or nothing changed. $originalStatus is published or draft, the
 * status the Page was shown in; a Page that has left it since is not moved.
 * The copy is made from the Page's held row, so an edit saved after $page
 * was read is in it.
 */
function bms_move_page_to_trash(array $page, string $originalStatus, string $originalFilename, string $trashFilename): void
{
    $postId = (int)($page['post_id'] ?? $page['id'] ?? 0);
    if ($postId < 1) {
        throw new RuntimeException('Page not found.');
    }
    $pdo = bms_db();
    $pdo->beginTransaction();
    try {
        $current = $pdo->prepare('SELECT * FROM ' . bms_table('posts') . " WHERE id = :id AND post_type = 'page' FOR UPDATE");
        $current->execute(['id' => $postId]);
        $row = $current->fetch();
        if (!is_array($row) || (string)$row['status'] !== ($originalStatus === 'published' ? 'published' : 'draft')) {
            throw new RuntimeException('The Page changed before it could be moved to Trash. Check it, then try again.');
        }
        bms_record_trashed_page(bms_database_row_to_content_page($row), $originalStatus, $originalFilename, $trashFilename, '');
        bms_delete_post_metadata_by_id($postId);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function bms_record_trashed_page(array $page, string $originalStatus, string $originalFilename, string $trashFilename, string $trashPath = ''): void
{
    if (!bms_is_installed()) {
        return;
    }
    $normalizedStatus = $originalStatus === 'published' ? 'published' : 'draft';
    $originalSection = $normalizedStatus === 'published' ? 'pages/published' : 'pages/drafts';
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
        : 'content/pages/trash/' . basename($trashFilename ?: (date('Ymd-His') . '-page-' . $normalizedStatus . '-' . bms_database_content_filename_for_page($page)));
    // The trash record keeps the Page's id, so restoring it can give it back.
    $postId = (int)($page['post_id'] ?? $page['id'] ?? 0);
    // The copy keeps the Page's text: without it, the Page could not be
    // restored, so a copy that cannot hold it is an error (Work 66D).
    $stmt = bms_db()->prepare('INSERT INTO ' . bms_table('trash') . ' (post_id, title, slug, original_status, original_filename, trash_filename, markdown_path, post_type, content_body, content_front_matter, content_source, content_hash, original_author_id, deleted_by, deleted_at) VALUES (:post_id, :title, :slug, :original_status, :original_filename, :trash_filename, :markdown_path, :post_type, :content_body, :content_front_matter, :content_source, :content_hash, :original_author_id, :deleted_by, NOW())');
    $stmt->execute([
        'post_id' => $postId > 0 ? $postId : null,
        'title' => (string)($page['title'] ?? 'Untitled Page'),
        'slug' => (string)($page['slug'] ?? bms_slugify((string)($page['title'] ?? 'page'))),
        'original_status' => bms_page_trash_original_status($normalizedStatus),
        'original_filename' => basename($originalFilename),
        'trash_filename' => basename($trashFilename),
        'markdown_path' => $virtualPath,
        'post_type' => 'page',
        'content_body' => $body,
        'content_front_matter' => $frontMatterJson ?: '{}',
        'content_source' => 'database',
        'content_hash' => $hash,
        'original_author_id' => $originalAuthorId,
        'deleted_by' => bms_current_user_id(),
    ]);
}

function bms_list_page_trash_items(): array
{
    if (!bms_is_installed()) {
        return [];
    }
    try {
        $stmt = bms_db()->query("SELECT t.*, u.display_name AS deleted_by_name FROM " . bms_table('trash') . " t LEFT JOIN " . bms_table('users') . " u ON u.id = t.deleted_by WHERE t.original_status IN ('page_draft', 'page_published') ORDER BY t.deleted_at DESC, t.id DESC");
        $rows = $stmt->fetchAll() ?: [];
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_list_page_trash_items', $e);
        return [];
    }
    $items = [];
    foreach ($rows as $row) {
        $parsed = bms_trash_row_to_content_page($row, 'page');
        $items[] = array_replace($parsed, [
            'trash_id' => (int)$row['id'],
            'title' => (string)($parsed['title'] ?? $row['title'] ?? 'Untitled Page'),
            'slug' => (string)($parsed['slug'] ?? $row['slug'] ?? ''),
            'filename' => (string)$row['trash_filename'],
            'original_filename' => (string)$row['original_filename'],
            'original_status' => (string)$row['original_status'],
            'content_status' => 'trash',
            'section' => 'pages/trash',
            'path' => bms_root_path((string)($row['markdown_path'] ?? '')),
            'deleted_at' => (string)$row['deleted_at'],
            'author_id' => (int)($row['original_author_id'] ?? 0),
            'original_author_id' => (int)($row['original_author_id'] ?? 0),
            'deleted_by' => (int)($row['deleted_by'] ?? 0),
            'deleted_by_name' => (string)($row['deleted_by_name'] ?? ''),
            'date' => (string)($parsed['date'] ?? substr((string)$row['deleted_at'], 0, 10)),
            'content_storage' => 'database-trash',
        ]);
    }
    return $items;
}

/**
 * A Page's Trash record, held until the transaction ends, as
 * bms_hold_trash_item() holds a Stream Post's. A locking read sees the
 * record as it is now, also from a caller's older snapshot, so two requests
 * never restore, or delete for good, one Page. BmsNotInTrash is thrown when
 * it is gone.
 */
function bms_hold_page_trash_item(int $id): array
{
    $record = bms_db()->prepare('SELECT * FROM ' . bms_table('trash') . " WHERE id = :id AND original_status IN ('page_draft', 'page_published') FOR UPDATE");
    $record->execute(['id' => $id]);
    $item = $record->fetch();
    if (!is_array($item)) {
        throw new BmsNotInTrash(bms_not_in_trash_message('Page'));
    }
    return $item;
}

/** Insert a new Page without adopting another record's identity.
 * The Page and its terms commit together, or remain inside the caller transaction.
 * $postId gives the Page a chosen id, which no row may hold: restoring a Page
 * from Trash gives it back its own.
 */
function bms_insert_new_page(array $page, string $section, string $filename, ?int $authorId = null, ?int $postId = null): int
{
    if (!bms_is_installed() || !bms_database_content_columns_ready() || !in_array($section, ['pages/drafts', 'pages/published'], true)) {
        throw new RuntimeException('Database Page storage is required for creation.');
    }
    $pdo = bms_db();
    $record = bms_database_content_record_from_page($page, $section, $filename, $authorId ?? bms_current_user_id());
    $record['slug'] = bms_slugify((string)$record['slug']);
    unset($record['raw']);
    $record['scheduled_at'] = null;
    $record['published_at'] = $record['status'] === 'published' ? gmdate('Y-m-d H:i:s') : null;
    $ownsTransaction = !$pdo->inTransaction();
    $savepoint = 'bms_page_create_' . bin2hex(random_bytes(8));
    $started = false;
    try {
        if ($ownsTransaction ? !$pdo->beginTransaction() : $pdo->exec('SAVEPOINT ' . $savepoint) === false) {
            throw new RuntimeException('Page creation transaction could not be started.');
        }
        $started = true;
        // New Pages must INSERT, never upsert a competing Page. The existing
        // unique type/slug/status key arbitrates concurrent creation on both
        // supported engines, including READ COMMITTED without gap locks.
        $chosenId = $postId !== null && $postId > 0;
        if ($chosenId) {
            $record['id'] = $postId;
        }
        $insert = $pdo->prepare('INSERT INTO ' . bms_table('posts') . ' (' . ($chosenId ? 'id, ' : '') . 'author_id, title, slug, status, post_type, description, content_body, content_front_matter, content_source, storage_mode, category, category_slug, markdown_path, html_path, date_published, scheduled_at, is_pinned, pinned_at, content_hash, created_at, updated_at, published_at) VALUES (' . ($chosenId ? ':id, ' : '') . ':author_id, :title, :slug, :status, :post_type, :description, :content_body, :content_front_matter, :content_source, :storage_mode, :category, :category_slug, :markdown_path, :html_path, :date_published, :scheduled_at, 0, NULL, :content_hash, NOW(), NOW(), :published_at)');
        if ($insert === false || !$insert->execute($record) || $insert->rowCount() !== 1 || ($postId = $chosenId ? (int)$postId : (int)$pdo->lastInsertId()) < 1) {
            throw new RuntimeException('The new Page could not be created.');
        }
        bms_stream_sort_key_refresh($postId);
        bms_sync_post_terms($postId, $page);
        if ($ownsTransaction ? !$pdo->commit() : $pdo->exec('RELEASE SAVEPOINT ' . $savepoint) === false) {
            throw new RuntimeException('Page creation transaction could not be completed.');
        }
        return $postId;
    } catch (Throwable $e) {
        if ($started) {
            try {
                // Deadlocks may invalidate the whole transaction. A lost COMMIT
                // response may leave its outcome unknown. Neither permits a
                // promise that caller work survived or that retry is safe.
                if (!$pdo->inTransaction()) {
                    throw new RuntimeException('The transaction ended unexpectedly; verify its outcome before retrying.');
                }
                if ($ownsTransaction) {
                    if (!$pdo->rollBack()) {
                        throw new RuntimeException('Its changes could not be undone. Check Pages before trying again.');
                    }
                } else {
                    if ($pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint) === false) {
                        throw new RuntimeException('Its changes could not be undone. Check Pages before trying again.');
                    }
                    if ($pdo->exec('RELEASE SAVEPOINT ' . $savepoint) === false) {
                        throw new RuntimeException('Its changes were undone, but the database did not confirm the cleanup. Check Pages before trying again.');
                    }
                }
            } catch (Throwable $cleanup) {
                // The owner is told what to check: Bonumark's own cleanup
                // message, or a general one for a database error. Both
                // failures stay observable in the exception chain for the
                // error log: the cleanup failure, caused by the original.
                throw new RuntimeException(
                    'Page creation failed. ' . bms_admin_exception_message($cleanup, 'Bonumark Stream could not confirm that its changes were undone. Check Pages before trying again.'),
                    0,
                    new RuntimeException('Page creation cleanup failed: ' . $cleanup->getMessage(), 0, $e)
                );
            }
        }
        throw $e;
    }
}

/**
 * Bring a Page back from Trash as it was. Two that are restored at the same
 * moment can wait for each other, and the database then ends one: that one is
 * tried again (bms_retry_after_deadlock()).
 */
function bms_restore_page_trash_item(int $id): array
{
    bms_require_capability('manage_pages');
    if (!bms_database_content_columns_ready()) {
        throw new RuntimeException('Database Page storage is required for restoration.');
    }
    return bms_retry_after_deadlock(static fn(): array => bms_restore_page_trash_record($id));
}

/** Restore the Page of the Trash record $id, for bms_restore_page_trash_item(), in a transaction of its own or inside the caller's. */
function bms_restore_page_trash_record(int $id): array
{
    $pdo = bms_db();
    $ownsTransaction = !$pdo->inTransaction();
    $savepoint = 'bms_page_restore_' . bin2hex(random_bytes(8));
    $started = false;
    try {
        if ($ownsTransaction ? !$pdo->beginTransaction() : $pdo->exec('SAVEPOINT ' . $savepoint) === false) {
            throw new RuntimeException('Page restoration transaction could not be started.');
        }
        $started = true;
        $item = bms_hold_page_trash_item($id);
        $restored = bms_trash_row_to_content_page($item, 'page');
        $status = bms_page_status_from_trash_status((string)$item['original_status']);
        $section = $status === 'published' ? 'pages/published' : 'pages/drafts';
        // Keep the stored body and all front matter, including keys not exposed
        // by the Page editor, instead of rebuilding a lossy Markdown document.
        $restored['status'] = $restored['content_status'] = $status;
        $restored['front_matter']['status'] = $status;
        $restored['date'] = (string)($restored['front_matter']['date'] ?? $restored['date']);
        $restored['tags'] = bms_normalize_terms($restored['front_matter']['tags'] ?? []);
        $filename = basename((string)($item['original_filename'] ?: bms_database_content_filename_for_page($restored)));
        $slug = bms_slugify((string)($restored['slug'] ?? pathinfo($filename, PATHINFO_FILENAME)));
        $restored['slug'] = $slug;
        $restored['raw'] = bms_database_content_raw($restored);
        if (bms_find_database_content_by_slug_status($slug, $status, 'page')) {
            throw new RuntimeException('A ' . ($status === 'published' ? 'published page' : 'draft page') . ' already uses this slug. Rename or remove it first.');
        }
        $originalAuthorId = (int)($item['original_author_id'] ?? 0);
        // The Page gets back its old id when no row holds it; otherwise, or
        // when its trash record names none, it gets a new id.
        $oldId = (int)($item['post_id'] ?? 0);
        if ($oldId > 0) {
            $holder = $pdo->prepare('SELECT id FROM ' . bms_table('posts') . ' WHERE id = :id FOR UPDATE');
            $holder->execute(['id' => $oldId]);
            if ($holder->fetchColumn() !== false) {
                $oldId = 0;
            }
        }
        bms_insert_new_page($restored, $section, $filename, $originalAuthorId > 0 ? $originalAuthorId : bms_current_user_id(), $oldId > 0 ? $oldId : null);
        $delete = $pdo->prepare('DELETE FROM ' . bms_table('trash') . ' WHERE id = :id');
        if (!$delete->execute(['id' => $id]) || $delete->rowCount() !== 1) {
            throw new RuntimeException('The restored Page Trash record could not be removed.');
        }
        if ($ownsTransaction ? !$pdo->commit() : $pdo->exec('RELEASE SAVEPOINT ' . $savepoint) === false) {
            throw new RuntimeException('Page restoration transaction could not be completed.');
        }
        return $restored + ['filename' => $filename, 'restored_status' => $status];
    } catch (Throwable $e) {
        if ($started && $pdo->inTransaction()) {
            if ($ownsTransaction) {
                $pdo->rollBack();
            } else {
                $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
        }
        throw $e;
    }
}

/** Delete a Page in Trash for good, and return its record, as bms_delete_trash_item_permanently() does a Stream Post. A Page in Trash has no row. */
function bms_delete_page_trash_item_permanently(int $id): array
{
    bms_require_capability('manage_pages');
    $item = bms_content_transaction(static function () use ($id): array {
        $item = bms_hold_page_trash_item($id);
        bms_db()->prepare('DELETE FROM ' . bms_table('trash') . ' WHERE id = :id')->execute(['id' => $id]);
        return $item;
    });
    bms_delete_trash_item_file($item);
    return $item;
}

/** Delete every Page in Trash for good (bms_delete_trash_items()). */
function bms_empty_page_trash(?int &$left = null): int
{
    return bms_delete_trash_items('bms_list_page_trash_items', 'bms_delete_page_trash_item_permanently', $left);
}
