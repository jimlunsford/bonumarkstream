<?php

/**
 * Saving a Page or a Stream post: its record, its copy in Markdown Folders,
 * and importing Markdown Folders files. database.php loads this file.
 */

require_once __DIR__ . '/database.php';

function bms_database_content_record_from_page(array $page, string $section, string $filename, ?int $authorId = null): array
{
    $postType = bms_content_type_for_section($section);
    $status = bms_content_status_for_section($section);
    $sectionPath = trim($section, '/');
    $markdownPath = 'content/' . $sectionPath . '/' . basename($filename);
    $htmlPath = null;
    if ($status === 'published') {
        $htmlPath = $postType === 'page'
            ? trim(bms_page_relative_directory_for_page($page), '/') . '/index.html'
            : trim(bms_stream_relative_directory_for_post($page), '/') . '/index.html';
    }
    $frontMatter = bms_content_front_matter_for_database($page);
    $raw = (string)($page['raw'] ?? bms_database_content_raw($page));
    $contentHash = bms_database_content_hash($page);

    return [
        'author_id' => $authorId,
        'title' => (string)($page['title'] ?? ($postType === 'page' ? 'Untitled Page' : 'Untitled')),
        'slug' => (string)($page['slug'] ?? pathinfo($filename, PATHINFO_FILENAME)),
        'status' => $status,
        'post_type' => $postType,
        'description' => (string)($page['description'] ?? ''),
        'content_body' => (string)($page['body'] ?? ''),
        'content_front_matter' => json_encode($frontMatter, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        'content_source' => 'database',
        'storage_mode' => 'database',
        'category' => $postType === 'page' ? 'Page' : (string)($page['category'] ?? 'Stream'),
        'category_slug' => $postType === 'page' ? 'page' : (string)($page['category_slug'] ?? bms_slugify((string)($page['category'] ?? 'Stream'))),
        'markdown_path' => $markdownPath,
        'html_path' => $htmlPath,
        'date_published' => (string)($page['date'] ?? date('Y-m-d')),
        'content_hash' => $contentHash,
        'scheduled_at' => $status === 'scheduled' ? (string)($page['scheduled_at'] ?? $frontMatter['scheduled_at'] ?? '') : '',
        'raw' => $raw,
    ];
}

/** The content_hash a content record stores for $page: its body and its front matter. */
function bms_database_content_hash(array $page): string
{
    return hash('sha256', (string)($page['body'] ?? '') . "\n" . json_encode(bms_content_front_matter_for_database($page), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

/**
 * The Markdown Folders file at the place a Stream Post or Page had before
 * the Admin saved it, once the save is stored ($original is the item as it
 * was before). Markdown Folders imports a file into the item with its slug
 * and status, and Force re-import reads every file again, so a file left at
 * that place could bring its text back over the edit. A file that holds
 * exactly what the item held before the save, such as the file it was
 * imported from, unchanged since, is removed. Any other file, such as one
 * placed there to be imported later, is never deleted: it is moved into a
 * set-aside/ folder beside it, which Markdown Folders does not read, under
 * its own name, or with -2, -3 and so on when that name is taken. So is the
 * file of a draft whose time was still to come when it was imported, which
 * the draft doesn't keep (bms_import_draft_dates()): the notice says that
 * only the date differs. Returns the notice that tells the owner what
 * happened to the file, or null when there was none.
 *
 * @return array{message:string,type:string}|null
 */
function bms_markdown_folder_file_after_save(array $original, string $noun): ?array
{
    $path = (string)($original['path'] ?? '');
    if ((string)($original['status'] ?? '') === 'scheduled') {
        // No folder holds scheduled posts: the file of one is the draft's it
        // was. Scheduling changed what the post holds, so it is set aside.
        $path = bms_content_path('drafts/' . basename((string)($original['filename'] ?? '')));
    }
    if (($path === '' || !is_file($path)) && (string)($original['status'] ?? '') !== 'published') {
        // One in published/ that says it is a draft came in as one.
        $folder = (string)($original['post_type'] ?? 'stream') === 'page' ? 'pages/published/' : 'published/';
        $path = bms_content_path($folder . basename((string)($original['filename'] ?? '')));
        if (!is_file($path) || bms_import_markdown_draft_reason_of($path) === '') {
            return null;
        }
    }
    if ($path === '' || !is_file($path)) {
        return null;
    }
    $label = bms_site_path_label($path);
    $same = false;
    $differs = '';
    try {
        $file = bms_parse_markdown_file($path);
        $holds = static fn(array $page): bool => $file['encoding_problem'] === '' && hash_equals((string)($original['content_hash'] ?? ''), bms_database_content_hash($page));
        $same = $holds($file);
        $dates = array_intersect_key((array)($original['front_matter'] ?? []), ['date' => true, 'stream_created_at' => true]);
        $differs = !$same && $holds(array_replace($file, $dates, ['front_matter' => array_replace($file['front_matter'], $dates)])) ? ' only in its date' : '';
    } catch (Throwable $e) {
        // A file that can't be read is kept, as one that differs.
    }
    if ($same) {
        if (@unlink($path)) {
            return ['message' => 'Removed the Markdown file ' . $label . ': it held what this ' . $noun . ' held before you saved, so Markdown Folders cannot bring that text back over your edit.', 'type' => 'info'];
        }
        return ['message' => 'The Markdown file ' . $label . ' holds what this ' . $noun . ' held before you saved, and it could not be removed. A Force re-import would bring that text back over your edit: remove the file with FTP or SFTP.', 'type' => 'warning'];
    }
    $target = bms_markdown_folder_set_aside($path);
    if ($target !== '') {
        return ['message' => 'The Markdown file ' . $label . ' differed from this ' . $noun . $differs . ', so it was kept: it is now ' . bms_site_path_label($target) . ', where Markdown Folders does not import it. To import it, move it back and select Force re-import.', 'type' => 'warning'];
    }
    return ['message' => 'The Markdown file ' . $label . ' differs from this ' . $noun . $differs . ' and could not be moved aside, so it was left in place. A Force re-import would import it.', 'type' => 'warning'];
}

/**
 * Whether the parsed Markdown file $file has the title, the text, the tags
 * and the photos the stored item $page has.
 */
function bms_markdown_file_text_is(array $file, array $page): bool
{
    $held = static fn(array $item): array => [trim((string)($item['title'] ?? '')), trim(str_replace(["\r\n", "\r"], "\n", (string)($item['body'] ?? ''))),
        bms_normalize_terms($item['tags'] ?? $item['front_matter']['tags'] ?? []), bms_normalize_media_gallery($item['media_gallery'] ?? [], (string)($item['featured_media'] ?? ''))];
    return $held($file) === $held($page);
}

/**
 * Settle the Markdown Folders files of $originals, Stream Posts and Pages as
 * they were before an action other than an editor's save stored them, such as
 * Quick edit, Publish or Move to Drafts (bms_markdown_folder_file_after_save()).
 * With $tell, the owner is told with notices on the next page, the first
 * three by name. Without it, as in the scheduled tasks, a file that was set
 * aside is named in the error log.
 */
function bms_settle_markdown_folder_files(array $originals, bool $tell = true): void
{
    $told = 0;
    foreach ($originals as $original) {
        try {
            $notice = is_array($original) ? bms_markdown_folder_file_after_save($original, (string)($original['post_type'] ?? 'stream') === 'page' ? 'Page' : 'Stream Post') : null;
        } catch (Throwable $e) {
            // The action is stored: its file never undoes it.
            error_log('Bonumark Stream could not settle a Markdown Folders file: ' . $e->getMessage());
            continue;
        }
        if ($notice === null) {
            continue;
        }
        $told++;
        if ($tell && $told <= 3) {
            bms_flash($notice['message'], $notice['type']);
        } elseif (!$tell && $notice['type'] === 'warning') {
            error_log('Bonumark Stream: ' . $notice['message']);
        }
    }
    if ($tell && $told > 3) {
        bms_flash(($told - 3) . ' more Markdown file(s) of these posts were removed or set aside in the same way.', 'info');
    }
}

/**
 * Move the Markdown Folders file at $path into the set-aside/ folder beside
 * it, which Markdown Folders does not read, under its own name, or with -2,
 * -3 and so on when that name is taken. Returns where it is now, or '' when
 * it could not be moved.
 */
function bms_markdown_folder_set_aside(string $path): string
{
    $folder = dirname($path) . '/set-aside';
    $name = pathinfo($path, PATHINFO_FILENAME);
    $target = $folder . '/' . basename($path);
    for ($number = 2; file_exists($target); $number++) {
        $target = $folder . '/' . $name . '-' . $number . '.md';
    }
    return (is_dir($folder) || @mkdir($folder, 0755, true)) && @rename($path, $target) ? $target : '';
}

/**
 * Thrown when another post holds a post's slug: a new post's, by a post of
 * its type and status, or a scheduled post's, at its time, by a published
 * post (bms_publish_scheduled_post()).
 */
final class BmsSlugTakenException extends RuntimeException
{
}

/**
 * Run $work in one database transaction, so either all it writes is stored
 * or none of it, and return what it returns. What it publishes, changes or
 * withdraws reaches the publication handlers, such as ActivityPub, once it
 * is stored, and not at all when it isn't
 * (bms_dispatch_publication_transition()). Inside a transaction that is
 * already open, $work is part of that one.
 *
 * A failure is thrown once what $work wrote is undone. Where the database
 * doesn't say whether it stored the transaction, as when its connection is
 * lost at that moment, the message says to check, in the words of $check.
 */
function bms_content_transaction(callable $work, string $check = 'Check the post before you try again.'): mixed
{
    $pdo = bms_db();
    if ($pdo->inTransaction()) {
        return $work();
    }
    $waiting = &bms_waiting_publication_transitions();
    $waiting = [];
    $committing = false;
    try {
        $pdo->beginTransaction();
        $result = $work();
        // The database can end a transaction by itself, as it does for one
        // of two that wait for each other, and $work can have gone on after it.
        $committing = true;
        if (!$pdo->inTransaction() || !$pdo->commit()) {
            throw new RuntimeException('The transaction had ended.');
        }
        $transitions = $waiting;
    } catch (Throwable $e) {
        $undone = false;
        try {
            $undone = $pdo->inTransaction() && $pdo->rollBack();
        } catch (Throwable $lost) {
            // The database undoes the transaction of a connection it lost.
        }
        if ($committing && !$undone) {
            throw new RuntimeException('The database did not confirm this change. ' . $check, 0, $e);
        }
        throw $e;
    } finally {
        $waiting = null;
    }
    foreach ($transitions as $transition) {
        bms_announce_publication_transition($transition);
    }
    return $result;
}

/**
 * What $work, which makes a transaction of its own, returns. When the
 * database ends that transaction because it and another one wait for each
 * other, or asks for it to be tried again (MariaDB's error 1020), nothing of
 * it is stored, and $work runs again, a moment later. Inside a transaction
 * that is already open, that is for the one who opened it to do.
 */
function bms_retry_after_deadlock(callable $work): mixed
{
    if (bms_db()->inTransaction()) {
        return $work();
    }
    for ($try = 1; ; $try++) {
        try {
            return $work();
        } catch (Throwable $e) {
            // $work can have wrapped the database's error in its own.
            if ($try >= 10 || !in_array((int)(bms_database_error_in($e)?->errorInfo[1] ?? 0), [1213, 1020], true)) {
                throw $e;
            }
            usleep(random_int(2000, 20000) * $try);
        }
    }
}

/**
 * The posts row of the Stream Post or Page $page was read from, read again
 * and held until the transaction ends (bms_content_transaction()). An action
 * that writes a post back holds its row first and works from it, not from
 * $page: nothing else can then change the post between the action's read and
 * its write, and what changed it since $page was read is kept. Throws
 * BmsStreamPostChanged, before anything is written, when the post is gone or
 * has left the status $page was read in, such as one moved to Trash
 * meanwhile.
 */
function bms_hold_post(array $page): array
{
    $statement = bms_db()->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE id = :id FOR UPDATE');
    $statement->execute(['id' => (int)($page['post_id'] ?? $page['id'] ?? 0)]);
    $row = $statement->fetch();
    if (!is_array($row) || (string)$row['status'] !== (string)($page['status'] ?? '') || (string)$row['post_type'] !== (string)($page['post_type'] ?? $page['content_type'] ?? 'stream')) {
        throw new BmsStreamPostChanged('This post was changed at the same moment, so nothing was done to it here. Check the post, then try again.');
    }
    return $row;
}

/**
 * Change the Stream Post $page was read from in one transaction: $change
 * gets the post as its held row has it (bms_hold_post()), and writes it back.
 * Returns what $change returns.
 */
function bms_change_held_post(array $page, callable $change): mixed
{
    return bms_content_transaction(static fn(): mixed => $change(bms_database_row_to_content_page(bms_hold_post($page))));
}

/**
 * The full editor's save of the Stream Post $page was read from: the post
 * as its held row has it is kept as a revision, with $revisionStatus, and
 * $save then writes the editor's text over it, in one transaction. Returns
 * the post as it was before the save. Where the editor was opened on another
 * version than the held row, as $current says of it, nothing is written, and
 * BmsStreamPostChanged is thrown.
 */
function bms_editor_save_held_post(array $page, string $revisionStatus, callable $save, ?callable $current = null): array
{
    return bms_change_held_post($page, static function (array $held) use ($revisionStatus, $save, $current): array {
        if ($current !== null && !$current($held)) {
            throw new BmsStreamPostChanged('This post changed since the editor was opened, so nothing was saved.');
        }
        bms_record_revision_from_page($held, $revisionStatus, (string)$held['filename'], (int)$held['author_id'] > 0 ? (int)$held['author_id'] : null);
        $save();
        return $held;
    });
}

/**
 * Save $page as a new post, never over one that exists. The Remote API
 * creates its posts this way: bms_upsert_database_content() would update the
 * post of the same type that holds the page's slug and status. Throws
 * BmsSlugTakenException when such a post holds them by the time the row is
 * written, so the caller can choose the next free slug.
 */
function bms_insert_database_content(array $page, string $section, string $filename, ?int $authorId = null): int
{
    return bms_upsert_database_content($page, $section, $filename, $authorId, true);
}

/**
 * Save $page: the post its post_id names, or else the post of its type with
 * its slug and status, or a new post when there is none. With $newPostOnly
 * the page is always a new post; see bms_insert_database_content(). The row,
 * its terms and what follows its slug are stored together or not at all
 * (bms_content_transaction()), but for a new post the Remote API creates:
 * it keeps the answer of a request whose post may be saved, for a request
 * sent again, and its posts are written as they always were.
 */
function bms_upsert_database_content(array $page, string $section, string $filename, ?int $authorId = null, bool $newPostOnly = false): int
{
    if (!bms_is_installed() || !bms_database_content_columns_ready()) {
        return 0;
    }
    if ($newPostOnly) {
        return bms_write_database_content($page, $section, $filename, $authorId, true);
    }
    return bms_content_transaction(static fn(): int => bms_write_database_content($page, $section, $filename, $authorId, false));
}

/** Write $page for bms_upsert_database_content(), inside its transaction. */
function bms_write_database_content(array $page, string $section, string $filename, ?int $authorId, bool $newPostOnly): int
{
    $record = bms_database_content_record_from_page($page, $section, $filename, $authorId);
    $pdo = bms_db();
    $existing = null;
    $requestedPostId = (int)($page['post_id'] ?? $page['id'] ?? 0);
    if ($newPostOnly && $requestedPostId > 0) {
        throw new RuntimeException('A new post cannot be saved over the post with id ' . $requestedPostId . '.');
    }
    try {
        if ($newPostOnly) {
            $row = false;
        } elseif ($requestedPostId > 0) {
            $stmt = $pdo->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE id = :id LIMIT 1 FOR UPDATE');
            $stmt->execute(['id' => $requestedPostId]);
            $row = $stmt->fetch();
        } else {
            $stmt = $pdo->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE slug = :slug AND status = :status AND post_type = :post_type LIMIT 1');
            $stmt->execute(['slug' => bms_slugify((string)$record['slug']), 'status' => $record['status'], 'post_type' => $record['post_type']]);
            $row = $stmt->fetch();
        }
        $existing = is_array($row) ? $row : null;
    } catch (Throwable $e) {
        $existing = null;
    }
    if ($requestedPostId > 0 && !$existing) {
        throw new RuntimeException('The existing logical post could not be found. Bonumark will not recreate it with a different identity.');
    }
    if ($existing && (string)($existing['post_type'] ?? '') !== (string)$record['post_type']) {
        throw new RuntimeException('The existing post identity belongs to a different content type.');
    }
    // A post the Remote API created keeps its mark for as long as it exists
    // (bms_content_is_remote_api_post()), whichever save writes it: the full
    // editor, for one, builds the post from its form, which does not hold it.
    if ($existing && !bms_content_is_remote_api_post($page)) {
        $existingFrontMatter = json_decode((string)($existing['content_front_matter'] ?? ''), true);
        if (bms_content_is_remote_api_post(['front_matter' => is_array($existingFrontMatter) ? $existingFrontMatter : []])) {
            $page['front_matter'] = ['remote_api' => '1'] + (is_array($page['front_matter'] ?? null) ? $page['front_matter'] : []);
            $record = bms_database_content_record_from_page($page, $section, $filename, $authorId);
        }
    }

    if ($authorId === null && $existing) {
        $existingAuthor = (int)($existing['author_id'] ?? 0);
        $record['author_id'] = $existingAuthor > 0 ? $existingAuthor : null;
    } elseif ($record['author_id'] === null && !$existing) {
        $record['author_id'] = bms_current_user_id();
    }

    if ($existing) {
        // Keep this update positional. Some native MySQL/MariaDB PDO drivers have
        // reported HY093 for this long named-parameter statement during post edits.
        // Positional placeholders remove that driver-specific name-resolution path.
        $stmt = $pdo->prepare('UPDATE ' . bms_table('posts') . ' SET author_id = COALESCE(?, author_id), title = ?, slug = ?, status = ?, post_type = ?, description = ?, content_body = ?, content_front_matter = ?, content_source = ?, storage_mode = ?, category = ?, category_slug = ?, markdown_path = ?, html_path = ?, date_published = ?, scheduled_at = ?, content_hash = ?, is_pinned = CASE WHEN ? = 1 THEN is_pinned ELSE 0 END, pinned_at = CASE WHEN ? = 1 THEN pinned_at ELSE NULL END, updated_at = NOW(), published_at = CASE WHEN ? = \'published\' THEN COALESCE(published_at, NOW()) WHEN ? = \'scheduled\' THEN NULL ELSE published_at END WHERE id = ?');
        $pinEligible = ($record['status'] === 'published' && $record['post_type'] === 'stream') ? 1 : 0;
        $stmt->execute([
            $record['author_id'],
            $record['title'],
            bms_slugify((string)$record['slug']),
            $record['status'],
            $record['post_type'],
            $record['description'],
            $record['content_body'],
            $record['content_front_matter'],
            $record['content_source'],
            $record['storage_mode'],
            $record['category'],
            $record['category_slug'],
            $record['markdown_path'],
            $record['html_path'],
            $record['date_published'],
            ($record['scheduled_at'] !== '' ? $record['scheduled_at'] : null),
            $record['content_hash'],
            $pinEligible,
            $pinEligible,
            $record['status'],
            $record['status'],
            (int)$existing['id'],
        ]);
        $postId = (int)$existing['id'];
        $previousSlug = bms_slugify(bms_slug_before_trash((string)($existing['slug'] ?? '')));
        $currentSlug = bms_slugify((string)$record['slug']);
        if ($record['post_type'] === 'stream' && $previousSlug !== $currentSlug) {
            $commentSlug = $pdo->prepare('UPDATE ' . bms_table('comments') . ' SET post_slug = :current_slug, updated_at = updated_at WHERE post_id = :post_id');
            $commentSlug->execute(['current_slug' => $currentSlug, 'post_id' => $postId]);
            $likeSlug = $pdo->prepare('UPDATE ' . bms_table('stream_likes') . ' SET post_slug = :current_slug WHERE post_id = :post_id');
            $likeSlug->execute(['current_slug' => $currentSlug, 'post_id' => $postId]);
        }
    } else {
        // A Stream Post an import writes already published, without the
        // owner's choice to federate, is withheld from federation from the
        // moment it exists. Imported drafts and scheduled posts are not: they
        // federate when they are published, like native posts.
        $withheld = bms_publication_import_withholds_federation()
            && $record['status'] === 'published'
            && $record['post_type'] === 'stream'
            && bms_posts_federation_withheld_ready();
        $stmt = $pdo->prepare('INSERT INTO ' . bms_table('posts') . ' (author_id, title, slug, status, post_type, description, content_body, content_front_matter, content_source, storage_mode, category, category_slug, markdown_path, html_path, date_published, scheduled_at, is_pinned, pinned_at, content_hash, created_at, updated_at, published_at' . ($withheld ? ', federation_withheld' : '') . ') VALUES (:author_id, :title, :slug, :status, :post_type, :description, :content_body, :content_front_matter, :content_source, :storage_mode, :category, :category_slug, :markdown_path, :html_path, :date_published, :scheduled_at, 0, NULL, :content_hash, NOW(), NOW(), :published_at' . ($withheld ? ', 1' : '') . ')');
        try {
            $stmt->execute([
                'author_id' => $record['author_id'], 'title' => $record['title'], 'slug' => bms_slugify((string)$record['slug']), 'status' => $record['status'], 'post_type' => $record['post_type'], 'description' => $record['description'],
                'content_body' => $record['content_body'], 'content_front_matter' => $record['content_front_matter'], 'content_source' => $record['content_source'], 'storage_mode' => $record['storage_mode'],
                'category' => $record['category'], 'category_slug' => $record['category_slug'], 'markdown_path' => $record['markdown_path'], 'html_path' => $record['html_path'], 'date_published' => $record['date_published'], 'scheduled_at' => ($record['scheduled_at'] !== '' ? $record['scheduled_at'] : null), 'content_hash' => $record['content_hash'], 'published_at' => $record['status'] === 'published' ? gmdate('Y-m-d H:i:s') : null,
            ]);
        } catch (PDOException $e) {
            // The posts table keeps one post of a type for each slug and status.
            if ($newPostOnly && (string)$e->getCode() === '23000' && str_contains($e->getMessage(), 'post_type_slug_status')) {
                throw new BmsSlugTakenException('Another post already uses this slug.', 0, $e);
            }
            throw $e;
        }
        $postId = (int)$pdo->lastInsertId();
    }
    bms_stream_sort_key_refresh($postId);
    bms_sync_post_terms($postId, $page);
    try {
        $afterStmt = $pdo->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE id = :id LIMIT 1');
        $afterStmt->execute(['id' => $postId]);
        $after = $afterStmt->fetch();
        bms_dispatch_publication_transition($existing, is_array($after) ? $after : null, ['source' => 'database_upsert']);
    } catch (Throwable $e) {
        error_log('Bonumark Stream publication transition lookup failed: ' . $e->getMessage());
    }
    return $postId;
}

/**
 * The post at the address of a Markdown Folders file, or null: the one of its
 * type with $slug in $status, which the file is, or else one that has the
 * slug in another status.
 */
function bms_import_markdown_post_at(string $slug, string $status, string $postType): ?array
{
    foreach (array_unique([$status, 'published', 'scheduled', 'draft']) as $held) {
        $post = $postType === 'page' && $held === 'scheduled' ? null : bms_find_database_content_by_slug_status($slug, $held, $postType);
        if ($post) {
            return $post;
        }
    }
    return null;
}

/**
 * Whether the stored item $post holds what importing the parsed file $page
 * would write: its text, its title, its description and its front matter. A
 * draft's date that was still to come, which is replaced as it is imported
 * ($datedNow), doesn't count.
 */
function bms_import_markdown_post_is(array $post, array $page, bool $datedNow = false): bool
{
    if ($datedNow) {
        $dates = array_intersect_key((array)$post['front_matter'], ['date' => true, 'stream_created_at' => true]);
        $page = array_replace($page, $dates, ['front_matter' => array_replace($page['front_matter'], $dates)]);
    }
    return hash_equals((string)$post['content_hash'], bms_database_content_hash($page))
        && (string)$post['title'] === (string)$page['title']
        && (string)$post['description'] === (string)$page['description'];
}

/**
 * Why the parsed file $page, in a published/ folder, comes in as a draft, or
 * '': it says it isn't public (bms_import_not_public_reason()), its time
 * $publishedAt is still to come, its "+++" block isn't read whole, or it
 * holds nothing to publish.
 */
function bms_import_markdown_draft_reason(array $page, string $publishedAt): string
{
    require_once __DIR__ . '/importers.php';
    $reason = bms_import_not_public_reason((array)$page['front_matter']);
    if ($reason !== '') {
        return $reason;
    }
    if ($publishedAt > gmdate('Y-m-d H:i:s')) {
        return 'has a date that is still to come';
    }
    if (!empty($page['partly'])) {
        return 'has a line in its +++ block that Bonumark Stream can\'t read';
    }
    return bms_document_holds_nothing($page) ? 'has no text and nothing else to show' : '';
}

/** bms_import_markdown_draft_reason() of the file at $path, or '' when it can't be read. */
function bms_import_markdown_draft_reason_of(string $path): string
{
    require_once __DIR__ . '/importers.php';
    try {
        $page = bms_parse_markdown_file($path);
        return bms_import_markdown_draft_reason($page, bms_import_markdown_published_instant($page));
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * Give each of the $files its address, 'slug': the one it names or its title
 * makes, unless another file of this import has that one. Then its name makes
 * it, or else the next free number does, and 'given' is true. A file in
 * drafts/ and one in published/ with one name or one text are the same post,
 * and keep one address. The published files come first. A file without
 * an address of its own whose post, from an earlier import, got such a one
 * keeps it, whichever files are there this time. The post knows its file by
 * its path until it is saved in Admin.
 *
 * @param list<array{section:string,target:string,page:array}> $files
 */
function bms_import_markdown_give_addresses(array $files): array
{
    $earlier = bms_db()->prepare('SELECT slug, title, content_body AS body FROM ' . bms_table('posts') . " WHERE markdown_path IN (?, ?) AND post_type = ? AND status IN ('published', 'draft', 'scheduled') ORDER BY id LIMIT 1");
    $wanted = [];
    foreach ($files as $index => $file) {
        $page = $file['page'];
        $type = bms_content_type_for_section($file['target']);
        $base = (string)preg_replace('/\.md$/i', '', (string)$page['filename']);
        $names = array_values(array_filter([bms_slug_text(bms_markdown_file_name_parts($base)['title']), bms_slug_text($base)], static fn(string $slug): bool => $slug !== ''));
        $own = bms_slug_text((string)($page['front_matter']['slug'] ?? ''));
        $slug = $own !== '' ? $own : (bms_slug_text((string)$page['title']) ?: ($names[0] ?? ($type === 'page' ? 'page-' : 'post-') . $page['date']));
        $files[$index] += ['slug' => $slug, 'given' => false, 'names' => $names, 'type' => $type, 'own' => $own !== ''];
        $wanted[$type][$slug] = ($wanted[$type][$slug] ?? 0) + 1;
    }
    // The published ones first, each folder's by name.
    $order = array_keys($files);
    usort($order, static fn(int $a, int $b): int => [str_ends_with($files[$a]['target'], 'drafts'), $files[$a]['page']['filename']] <=> [str_ends_with($files[$b]['target'], 'drafts'), $files[$b]['page']['filename']]);
    $taken = [];
    $waiting = [];
    foreach ($order as $index) {
        ['type' => $type, 'slug' => $slug, 'page' => $page] = $files[$index];
        if ($type === 'stream' && bms_stream_slug_is_reserved($slug)) {
            // The Stream archive's own: bms_import_markdown_file() gives another.
            continue;
        }
        $earlier->execute(['content/' . $files[$index]['target'] . '/' . $page['filename'], 'content/' . $files[$index]['section'] . '/' . $page['filename'], $type]);
        $post = $earlier->fetch();
        $earlier->closeCursor();
        $before = $files[$index]['earlier'];
        // Its own by its title, or as an earlier version read the file.
        $asBefore = is_array($post) && $before !== null && (!$files[$index]['own'] || !isset($before['front_matter']['slug'])) && (string)$post['title'] === (string)$before['title'] && trim((string)$post['body']) === trim((string)$before['body']);
        if (is_array($post) && ($asBefore || (string)$post['title'] === (string)$page['title'])
            && ($asBefore || (string)$post['slug'] === $slug || !$files[$index]['own'] || $wanted[$type][$slug] > 1 || bms_import_markdown_post_at($slug, 'published', $type) !== null)) {
            $files[$index]['slug'] = (string)$post['slug'];
            $taken[$type][(string)$post['slug']] ??= $index;
        } else {
            $waiting[] = $index;
        }
    }
    foreach ($waiting as $index) {
        ['type' => $type, 'slug' => $slug, 'page' => $page, 'names' => $names] = $files[$index];
        $first = $taken[$type][$slug] ?? null;
        if ($first !== null && $files[$first]['target'] !== $files[$index]['target']
            && ($files[$first]['page']['filename'] === $page['filename'] || bms_markdown_file_text_is($files[$first]['page'], $page))) {
            continue;
        }
        if ($first !== null) {
            $free = static function (string $candidate) use (&$taken, $type, $page): bool {
                $post = isset($taken[$type][$candidate]) ? null : bms_import_markdown_post_at($candidate, 'published', $type);
                return !isset($taken[$type][$candidate]) && !($type === 'stream' && bms_stream_slug_is_reserved($candidate)) && ($post === null || bms_markdown_file_text_is($page, $post));
            };
            $files[$index]['given'] = true;
            $files[$index]['slug'] = array_values(array_filter($names, $free))[0] ?? bms_first_free_slug($slug, static fn(string $candidate): bool => !$free($candidate));
        }
        $taken[$type][$files[$index]['slug']] = $index;
    }
    usort($files, static fn(array $a, array $b): int => str_ends_with($a['target'], 'drafts') <=> str_ends_with($b['target'], 'drafts'));
    return $files;
}

/**
 * The file $page as v0.8.11 and earlier read it, which gave a file without a
 * title none, knew no "+++" block, and read a list on one line as a text; or
 * null when they read it the same way. A post they made of it is known by it.
 */
function bms_import_markdown_as_earlier(array $page): ?array
{
    require_once __DIR__ . '/importers.php';
    $earlier = bms_parse_markdown_string((string)$page['raw']);
    if ($earlier['title'] === $page['title'] && $earlier['front_matter'] === $page['front_matter'] && trim((string)$earlier['body']) === trim((string)$page['body'])) {
        return null;
    }
    $earlier['date'] = bms_import_normalize_date((string)$earlier['date']);
    return $earlier;
}

/** What a message calls the item $post: "the draft “A name”". */
function bms_import_markdown_post_label(array $post): string
{
    return 'the ' . ((string)$post['status'] === 'draft' ? 'draft' : (string)$post['status'] . ((string)$post['post_type'] === 'page' ? ' Page' : ' post'))
        . ((string)$post['status'] === 'draft' && (string)$post['post_type'] === 'page' ? ' Page' : '') . ' “' . bms_post_name_for_message($post) . '”';
}

/**
 * The files Markdown Folders knows, whose posts were on the site at an
 * earlier import: by section/filename, the start of the hash of what each
 * held. The setting markdown_folders_seen keeps them, in the database with
 * the posts. Null where only an earlier version has imported, which kept
 * none (bms_import_markdown_seen_before()).
 *
 * @return array<string,string>|null
 */
function bms_import_markdown_seen(): ?array
{
    $seen = json_decode((string)bms_setting('markdown_folders_seen', ''), true);
    if (is_array($seen)) {
        return array_map('strval', $seen);
    }
    return (string)bms_setting('database_first_import_complete', '0') === '1' ? null : [];
}

/**
 * Whether the file at $path was in its folder when an earlier version last
 * imported: its row in the settings says when that was, and the server's own
 * time of the file when it was put there.
 */
function bms_import_markdown_seen_before(string $path): bool
{
    static $ended = null;
    if ($ended === null) {
        $statement = bms_db()->prepare('SELECT UNIX_TIMESTAMP(updated_at) FROM ' . bms_table('settings') . ' WHERE setting_key = ?');
        $statement->execute(['database_first_import_complete']);
        $ended = (int)$statement->fetchColumn();
    }
    $added = (int)@filectime($path);
    return $added > 0 && $added <= $ended;
}

/**
 * Import the private Markdown folders into database records. Like every
 * import, it sends the Stream Posts it publishes to ActivityPub followers only
 * when $federate is true; see bms_publication_import().
 *
 * Without $force, only what is new is imported. A file whose post holds the
 * same is passed over. One whose address a post or a Page has with something
 * else is left out, naming that post, one in Trash too. So is one whose post
 * was on the site at an earlier import and isn't any more, such as one the
 * owner deleted (bms_import_markdown_seen()), until the file holds something
 * else.
 *
 * With $force, the file wins: it replaces the post that has its address in
 * its status. What that post held is kept as a revision in the same
 * transaction, so where the revision can't be kept, the post stays as it is.
 * A file in drafts/ whose address a published or scheduled post has is left
 * out still: it would make a second one of that post. So is one whose text a
 * post holds in another status, such as one moved back to Drafts.
 *
 * Each file keeps its own publication time, stored in UTC, read as an
 * uploaded Markdown file is with "Preserve imported dates": see
 * bms_import_markdown_published_instant(). A draft keeps no time that is
 * still to come (bms_import_draft_dates()). A file that names no time is
 * published at the time of the import.
 *
 * A file in published/ that says it isn't public comes in as a draft
 * (bms_import_markdown_draft_reason()). Files with one address get one each
 * (bms_import_markdown_give_addresses()). A file the site can't store is left
 * out with the reason, as an uploaded one is, and the rest come in.
 *
 * Returns how many posts were written. $report says the rest, by
 * section/filename: 'refused' each file left out with the reason; 'held' each
 * left out for the post it would replace, with that post's label; 'gone' the files whose posts aren't on the site any more; 'replaced' each
 * post a file replaced, by its label; 'beside' each file that came in as a
 * post of its own though a draft with something else has its address, with
 * that draft's label; 'same' how many files were passed over;
 * 'times_approximate' each whose time could not be stored exactly on this
 * site; 'renamed' each Stream Post file whose own address the Stream archive
 * keeps (bms_stream_slug_is_reserved()), with the address its post got and
 * where the file was set aside ('' when it couldn't be); 'addressed' each file
 * whose post got another address than its own, with that address; 'drafted'
 * each in published/ that came in as a draft, with the reason; 'undated' the
 * files with a date that can't be read; and 'converted' each file converted
 * to UTF-8 (bms_list_import_markdown_files()).
 */
function bms_import_markdown_content_to_database(bool $force = false, bool $federate = false, ?array &$report = null): int
{
    $report = ['times_approximate' => [], 'refused' => [], 'converted' => [], 'renamed' => [], 'held' => [], 'gone' => [], 'replaced' => [], 'beside' => [], 'addressed' => [], 'drafted' => [], 'undated' => [], 'same' => 0];
    if (!bms_database_content_enabled() || !bms_database_content_columns_ready()) {
        return 0;
    }
    require_once __DIR__ . '/importers.php';
    $seen = bms_import_markdown_seen();
    $files = [];
    foreach (array_keys(bms_markdown_folder_sections()) as $section) {
        $notes = [];
        $pages = bms_list_import_markdown_files($section, $notes);
        $report['refused'] += $notes['refused'];
        $report['converted'] += $notes['converted'];
        foreach ($pages as $page) {
            $source = $section . '/' . $page['filename'];
            $dated = bms_import_markdown_created_raw($page);
            // The date is stored as an uploaded file's is: a date with a
            // time, such as 2024-03-10T08:30:00-05:00, by its day.
            $page['date'] = bms_import_normalize_date((string)($page['date'] ?? ''));
            $publishedAt = bms_import_markdown_published_instant($page);
            if (bms_document_holds_nothing($page)) {
                // A line an emptied draft was given is no text.
                $page['body'] = '';
            }
            $problems = bms_import_item_problems(new BMS_ImportItem((string)$page['title'], (string)($page['front_matter']['slug'] ?? ''), (string)$page['body'], $page['date'], '', (string)$page['description'], 'draft', '', '', $page['tags'], [], bms_content_type_for_section($section)), strlen((string)$page['raw']) * 2);
            if ($problems !== []) {
                $report['refused'][$source] = implode(' ', $problems);
                continue;
            }
            if ($publishedAt === '' && $dated !== '') {
                $report['undated'][] = $source;
            }
            $reason = bms_content_status_for_section($section) === 'published' ? bms_import_markdown_draft_reason($page, $publishedAt) : '';
            $target = $reason !== '' ? str_replace('published', 'drafts', $section) : $section;
            $unpublished = bms_content_status_for_section($target) === 'draft' && bms_import_markdown_is_unpublished($page);
            $datedNow = $publishedAt > gmdate('Y-m-d H:i:s') && bms_content_status_for_section($target) === 'draft';
            if ($datedNow) {
                ['date' => $date, 'created_at' => $createdAt, 'published_at' => $publishedAt] = bms_import_draft_dates($page['date'], (string)($page['stream_created_at'] ?? ''), $publishedAt);
                $dates = ['date' => $date, 'stream_created_at' => $createdAt];
                $page = array_replace($page, $dates, ['front_matter' => array_replace($page['front_matter'], $dates)]);
            }
            $files[] = ['section' => $section, 'target' => $target, 'draft_reason' => $reason, 'page' => $page, 'published_at' => $unpublished ? '' : $publishedAt, 'dated_now' => $datedNow, 'earlier' => bms_import_markdown_as_earlier($page)];
        }
    }
    // Let this site read the files' publication times as UTC first; see
    // bms_portability_prepare_publication_cutover().
    $instants = array_values(array_filter(array_column($files, 'published_at')));
    $cutover = $instants !== [] ? bms_portability_prepare_publication_cutover($instants) : '';
    // The next place added here takes no number a file names. An uploaded
    // file is given another where this site has a place under it
    // (bms_portability_prepare_place_references()); here it keeps its own, so
    // that it goes on being the file of its post.
    $placeIds = array_filter(array_map(static fn(array $file): int => (int)($file['page']['location_place_id'] ?? 0), $files), static fn(int $id): bool => $id > 0 && $id <= 4000000000);
    if ($placeIds !== [] && bms_places_table_ready() && bms_place_get(max($placeIds)) === null) {
        bms_portability_reserve_place_id(max($placeIds));
    }
    $files = bms_import_markdown_give_addresses($files);
    // The addresses of the Stream Post files. One whose own the Stream
    // archive keeps is given none of them, so it takes no other file's post.
    $named = [];
    foreach ($files as $file) {
        if ($file['type'] === 'stream') {
            $named[$file['slug']] = true;
        }
    }
    $count = bms_publication_import($federate, static function () use ($files, $named, $cutover, $force, &$seen, &$report): int {
        $written = [];
        $known = [];
        foreach ($files as $file) {
            try {
                $postId = bms_import_markdown_file($file, $named, $cutover, $force, $seen, $known, $report);
            } catch (Throwable $e) {
                bms_log_sanitized_exception('import-markdown', $e, 'file left out');
                $report['refused'][$file['section'] . '/' . $file['page']['filename']] = bms_import_failure_reason($e);
                continue;
            }
            if ($postId > 0) {
                $written[$postId] = true;
            }
        }
        // One that is not in its folder now, such as one set aside, is kept:
        // it can be put back.
        $seen = $known + ($seen ?? []);
        return count($written);
    });
    bms_set_setting('database_first_import_complete', '1');
    bms_set_setting('markdown_folders_seen', (string)json_encode($seen ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_FORCE_OBJECT));
    bms_set_setting('content_storage_mode', 'database');
    return $count;
}

/**
 * Import one file of bms_import_markdown_content_to_database(), and add to
 * its $report. Returns the id of the post written, or 0 when none was. $seen
 * is bms_import_markdown_seen(), and $known gets the file when a post has or
 * had its address (bms_import_markdown_seen()).
 *
 * @param array{section:string,target:string,draft_reason:string,page:array,published_at:string,dated_now:bool,earlier:array|null,slug:string,given:bool,type:string} $file
 * @param array<string,true> $named the addresses the import's Stream Post files name
 */
function bms_import_markdown_file(array $file, array $named, string $cutover, bool $force, ?array $seen, array &$known, array &$report): int
{
    require_once __DIR__ . '/importers.php';
    $page = $file['page'];
    $section = $file['target'];
    $filename = (string)$page['filename'];
    $source = $file['section'] . '/' . $filename;
    $postType = $file['type'];
    $status = bms_content_status_for_section($section);
    $slug = $file['slug'];
    $moved = '';
    $page['slug'] = $slug;
    if (isset($page['front_matter']['slug']) && bms_slug_text((string)$page['front_matter']['slug']) !== $slug) {
        $page['front_matter']['slug'] = $slug;
    }
    if ($postType === 'stream' && bms_stream_slug_is_reserved($slug) && !bms_find_database_content_by_slug_status($slug, $status, 'stream')) {
        // The Stream archive's own address: the post gets another, as
        // when another post has it. A file whose text a numbered post
        // holds already, as one that couldn't be set aside, is that
        // post's.
        $given = $slug;
        $slug = bms_import_earlier_archive_slug($given, $named, static fn(array $post): bool => bms_import_post_holds($post, (string)($page['body'] ?? '')), [$status]);
        $slug = $slug !== '' ? $slug : bms_import_free_archive_slug($given, $named);
        $moved = (string)($page['path'] ?? '');
        $page['slug'] = $slug;
        $page['front_matter'] = array_replace(is_array($page['front_matter'] ?? null) ? $page['front_matter'] : [], ['slug' => $slug]);
        $filename = $slug . '.md';
    }

    $post = bms_import_markdown_post_at($slug, $status, $postType);
    $elsewhere = $post !== null && (string)$post['status'] !== $status;
    $mark = substr(sha1((string)$page['raw']), 0, 12);
    $isPost = static fn(array $post): bool => bms_import_markdown_post_is($post, $page, $file['dated_now']) || ($file['earlier'] !== null && bms_import_markdown_post_is($post, $file['earlier']));
    $isText = static fn(array $post): bool => bms_markdown_file_text_is($page, $post) || ($file['earlier'] !== null && bms_markdown_file_text_is($file['earlier'], $post));
    $usesSlug = static fn(array $post): string => ucfirst(bms_import_markdown_post_label($post)) . ' already uses its slug. Change that ' . ($postType === 'page' ? 'Page' : 'post') . '\'s slug or this file\'s slug first.';
    if ($elsewhere && $status === 'published' && (string)$post['status'] === 'draft' && $isText($post)) {
        // Such as a post moved back to Drafts: only the owner publishes it.
        $report['refused'][$source] = ucfirst(bms_import_markdown_post_label($post)) . ' holds its text. Publish that draft in Admin.';
        $known[$source] = $mark;
        return 0;
    }
    if (!$force) {
        if ($post !== null) {
            if ($isPost($post) || ($elsewhere && $isText($post))) {
                $report['same']++;
                $known[$source] = $mark;
            } elseif ($elsewhere) {
                $report['refused'][$source] = $usesSlug($post);
                if ($seen === null && bms_import_markdown_seen_before((string)$page['path'])) {
                    // Imported by an earlier version, it may be that post's.
                    $known[$source] = $mark;
                }
            } else {
                $report['held'][$source] = bms_import_markdown_post_label($post);
                $known[$source] = $mark;
            }
            return 0;
        }
        $trashed = $postType === 'stream' ? bms_trashed_post_with_slug($slug) : null;
        if ($trashed !== null) {
            $report['refused'][$source] = 'The post “' . bms_post_name_for_message($trashed) . '” in Trash has its address. Restore that post, or select Force re-import to import the file as a new one.';
            $known[$source] = $mark;
            return 0;
        }
        if ($seen === null ? bms_import_markdown_seen_before((string)$page['path']) : ($seen[$source] ?? '') === $mark) {
            $report['gone'][] = $source;
            $known[$source] = $mark;
            return 0;
        }
    } elseif ($elsewhere && ($status === 'draft' || (string)$post['status'] === 'scheduled' || $isText($post))) {
        if ($isText($post)) {
            $report['same']++;
            $known[$source] = $mark;
        } else {
            $report['refused'][$source] = $usesSlug($post);
        }
        return 0;
    }

    $replaced = '';
    $exact = true;
    $postId = bms_content_transaction(static function () use ($slug, $page, $section, $status, $postType, $filename, $file, $cutover, $force, &$replaced, &$exact): int {
        // The post the file goes over, from its row, held: what changed it a
        // moment ago is kept too, and a post made meanwhile isn't missed.
        $own = bms_db()->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE slug = ? AND status = ? AND post_type = ? LIMIT 1 FOR UPDATE');
        $own->execute([$slug, $status, $postType]);
        $row = $own->fetch();
        if (is_array($row)) {
            $held = bms_database_row_to_content_page($row);
            if (!$force) {
                $replaced = bms_import_markdown_post_label($held);
                return 0;
            }
            if (!bms_import_markdown_post_is($held, $page, $file['dated_now'])) {
                bms_record_revision_from_page($held, $status, (string)$held['filename'], (int)$held['author_id'] > 0 ? (int)$held['author_id'] : null, true);
                $replaced = bms_import_markdown_post_label($held);
            }
        }
        $postId = bms_upsert_database_content($page, $section, $filename, null);
        if ($postId > 0 && $file['published_at'] !== '') {
            $storage = bms_portability_published_at_storage($file['published_at'], $cutover);
            $exact = (bool)$storage['exact'];
            bms_db()->prepare('UPDATE ' . bms_table('posts') . ' SET published_at = :published_at WHERE id = :id')->execute(['published_at' => $storage['value'], 'id' => $postId]);
            bms_stream_sort_key_refresh($postId);
        } elseif ($postId > 0) {
            // A draft an earlier version gave a time that is still to come.
            bms_db()->prepare('UPDATE ' . bms_table('posts') . " SET published_at = NULL WHERE id = ? AND status = 'draft' AND published_at > UTC_TIMESTAMP()")->execute([$postId]);
            bms_stream_sort_key_refresh($postId);
        }
        return $postId;
    });
    if ($postId < 1) {
        if ($replaced !== '') {
            $report['held'][$source] = $replaced;
        }
        return 0;
    }
    $known[$source] = $mark;
    if ($replaced !== '') {
        $report['replaced'][$source] = $replaced;
    }
    if ($elsewhere) {
        $report['beside'][$source] = bms_import_markdown_post_label($post);
    }
    if (!$exact) {
        $report['times_approximate'][] = $source;
    }
    if ($file['given']) {
        $report['addressed'][$source] = $slug;
    }
    if ($file['draft_reason'] !== '') {
        $report['drafted'][$source] = $file['draft_reason'];
    }
    if ($moved !== '') {
        // Its file names an address the post doesn't have, so a later
        // import would not find the post by it: the file is set aside,
        // as a save sets aside one that differs.
        $target = bms_markdown_folder_set_aside($moved);
        $report['renamed'][$source] = ['slug' => (string)$page['slug'], 'file' => $target !== '' ? bms_site_path_label($target) : ''];
    }
    return $postId;
}

function bms_database_content_filename_for_page(array $page): string
{
    return bms_slugify((string)($page['slug'] ?? '')) . '.md';
}

/**
 * The value of each key bms_build_markdown_document() writes, for $page, a
 * Stream Post or a Page as it is stored. Each starts from the stored front
 * matter: the posts row's, a Trash record's, or a revision's own. A value the
 * page itself holds is used over it: what the posts row keeps in its own
 * columns, such as the title, slug, description, and time in the stream,
 * and a value made again when the page was read, such as a revision's
 * title. The date and the tags are the stored front matter's, when it holds
 * them: the page's own date can be when it went to Trash or when the
 * revision was kept, and its tags can be none.
 */
function bms_stored_document_fields(array $page): array
{
    $stored = is_array($page['front_matter'] ?? null) ? $page['front_matter'] : [];
    $fields = [];
    foreach (bms_document_front_matter_keys() as $key) {
        if (array_key_exists($key, $page) && $key !== 'date' && $key !== 'tags') {
            $fields[$key] = $page[$key];
        } elseif (array_key_exists($key, $stored)) {
            $fields[$key] = $stored[$key];
        }
    }
    $storedDate = is_string($stored['date'] ?? null) ? trim($stored['date']) : '';
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $storedDate) !== 1) {
        $storedDate = '';
    }
    $fields['date'] = $storedDate !== '' ? $storedDate : (string)($page['date'] ?? date('Y-m-d'));
    if (!array_key_exists('tags', $stored)) {
        $fields['tags'] = $page['tags'] ?? [];
    }
    return $fields;
}

/**
 * $page, a Stream Post or a Page ($postType) as it is stored, with only the
 * front matter values in $changes changed. Every action that moves or
 * restores a post builds it here, as Quick Edit does: each value the action
 * does not change stays as stored (bms_stored_document_fields()), a Local
 * Place and a link preview included, and so does each stored front matter
 * key that bms_build_markdown_document() does not write. The body stays.
 * $prepare, when given, gets the values before the document is built, and
 * returns them. A Stream Post that stops being published keeps the time it
 * showed (bms_published_time_on_site_clock()).
 */
function bms_stored_content_page_with(array $page, array $changes, string $postType, ?Closure $prepare = null): array
{
    $postType = $postType === 'page' ? 'page' : 'stream';
    if ($postType === 'stream' && (string)($page['status'] ?? '') === 'published' && (string)($changes['status'] ?? 'published') !== 'published') {
        $shown = bms_published_time_on_site_clock($page);
        if ($shown !== '') {
            $changes += ['stream_created_at' => $shown];
        }
    }
    $fields = array_replace(bms_stored_document_fields($page), $changes, ['content_type' => $postType]);
    if ($prepare !== null) {
        $fields = $prepare($fields);
    }
    $raw = bms_build_markdown_document($fields, (string)($page['body'] ?? ''));
    $updated = bms_parse_markdown_string($raw);
    $stored = is_array($page['front_matter'] ?? null) ? $page['front_matter'] : [];
    $updated['front_matter'] += array_diff_key($stored, array_flip(array_merge(bms_document_front_matter_keys(), ['status', 'content_type'])));
    $updated['content_type'] = $postType;
    $updated['post_type'] = $postType;
    $updated['content_status'] = $updated['status'];
    $updated['raw'] = $raw;
    if (isset($page['author_id'])) {
        $updated['author_id'] = (int)$page['author_id'];
    }
    $postId = (int)($page['post_id'] ?? $page['id'] ?? 0);
    if ($postId > 0) {
        $updated['post_id'] = $postId;
        $updated['id'] = $postId;
    }
    foreach (['created_at', 'updated_at', 'published_at'] as $identityField) {
        if (array_key_exists($identityField, $page)) {
            $updated[$identityField] = $page[$identityField];
        }
    }
    return $updated;
}

/**
 * The time the published Stream Post $page shows, on the site's clock, as a
 * draft's own time is read: its publish time, or the time it was scheduled
 * for, which are kept in UTC. '' when the time it shows is read on the site's
 * clock already.
 */
function bms_published_time_on_site_clock(array $page): string
{
    $time = trim((string)($page['scheduled_at'] ?? $page['front_matter']['scheduled_at'] ?? ''));
    if ($time === '') {
        $time = bms_stream_published_at_is_utc($page) ? trim((string)($page['published_at'] ?? '')) : '';
    }
    $timestamp = $time !== '' ? bms_parse_timestamp($time, bms_utc_timezone()) : null;
    return $timestamp !== null ? (new DateTimeImmutable('@' . $timestamp))->setTimezone(bms_site_timezone())->format('Y-m-d H:i:s') : '';
}

/**
 * $page, a Stream Post or a Page ($postType) as it is stored, moved to
 * $status ('draft', 'published' or 'scheduled'). Only the status changes,
 * and the publish time a scheduled post waits for, which no other post
 * keeps; see bms_stored_content_page_with().
 */
function bms_database_content_page_for_status(array $page, string $status, string $postType = 'stream'): array
{
    $status = in_array($status, ['draft', 'published', 'scheduled'], true) ? $status : 'draft';
    $changes = ['status' => $status];
    if ($status !== 'scheduled') {
        $changes['scheduled_at'] = '';
    }
    return bms_stored_content_page_with($page, $changes, $postType);
}
