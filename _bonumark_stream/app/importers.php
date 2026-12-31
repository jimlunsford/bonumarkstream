<?php
/**
 * Importing a preview: how long a step runs, the work before the first
 * item, and writing each item with its media, in steps.
 *
 * Uploads and the import folder, restoring a Bonumark export's Media
 * Library and revisions, and the importers and the items they make are in
 * the importers-*.php files, by topic. This file loads them first, so
 * they are all defined before anything else runs, as when they were all
 * in this file.
 */
require_once __DIR__ . '/importers-sources.php';
require_once __DIR__ . '/importers-restore.php';
require_once __DIR__ . '/importers-items.php';
require_once __DIR__ . '/renderer.php';
require_once __DIR__ . '/pages.php';
require_once __DIR__ . '/import-media.php';
require_once __DIR__ . '/import-preview.php';
require_once __DIR__ . '/portability.php';
require_once __DIR__ . '/zip-entries.php';
require_once __DIR__ . '/importers/ImportItem.php';
require_once __DIR__ . '/importers/ImportResult.php';
require_once __DIR__ . '/importers/ImporterInterface.php';
require_once __DIR__ . '/importers/MarkdownImporter.php';
require_once __DIR__ . '/importers/HtmlMarkdown.php';
require_once __DIR__ . '/importers/JsonStream.php';
require_once __DIR__ . '/importers/JsonImporter.php';
require_once __DIR__ . '/importers/WordPressWxrImporter.php';
require_once __DIR__ . '/importers/TwitterArchiveImporter.php';
require_once __DIR__ . '/importers/BlueskyArchiveImporter.php';
require_once __DIR__ . '/importers/BonumarkExportImporter.php';


/**
 * The time a request may spend restoring media before it stops and lets the
 * owner continue: about 10 seconds, less when PHP allows little time.
 */
function bms_import_step_seconds(): float
{
    $limit = (int)ini_get('max_execution_time');
    return $limit > 0 ? max(2.0, min(10.0, $limit * 0.4)) : 10.0;
}

/**
 * Work that runs for an import preview before its first item: restore the
 * media library a Bonumark export carries and keep Local Places references
 * safe. The result is stored with the preview, so later steps reuse it
 * instead of repeating the work.
 *
 * A large media library is restored over several requests: with $deadline
 * (a microtime), the restore stops once it passes and 'prepared' stays false;
 * the next call continues with the next file. The media choice made when the
 * restore started is kept until it finishes.
 *
 * @return array<string,mixed>
 */
function bms_import_prepare_restore(array $preview, string $mediaPolicy, ?float $deadline = null): array
{
    $restore = is_array($preview['restore'] ?? null) ? $preview['restore'] : [];
    if (!empty($restore['prepared'])) {
        return $restore;
    }

    if (!isset($restore['media_next'])) {
        $restore = [
            'prepared' => false,
            'media_policy' => $mediaPolicy,
            'media_next' => 0,
            'media_total' => 0,
            'media_removed' => 0,
            'place_map' => [],
            'media_restored' => 0,
            'media_reused' => 0,
            'media_missing' => 0,
            'media_failed' => 0,
            'media_warnings' => [],
        ];
    }
    $mediaPolicy = (string)($restore['media_policy'] ?? $mediaPolicy);
    $previewId = (int)($preview['id'] ?? 0);
    $total = (int)($preview['media_count'] ?? 0);
    $restore['media_total'] = $total;
    if ($total > 0 && (int)$restore['media_next'] < $total) {
        if ($mediaPolicy === 'skip') {
            // Every file is left out, and references to them are removed.
            bms_db()->prepare('UPDATE ' . bms_table('import_preview_media') . " SET status = 'removed', restored_path = NULL WHERE preview_id = ?")->execute([$previewId]);
            $restore['media_removed'] = $total;
            $restore['media_next'] = $total;
        } else {
            $restore = bms_import_restore_media_library_step($preview, $restore, $deadline);
        }
    }
    if ((int)$restore['media_next'] < $total) {
        return $restore;
    }

    $references = [];
    foreach (is_array($preview['details']['place_references'] ?? null) ? $preview['details']['place_references'] : [] as $placeId => $snapshot) {
        if ((int)$placeId > 0 && is_array($snapshot)) {
            $references[(int)$placeId] = ['name' => (string)($snapshot['name'] ?? ''), 'locality' => (string)($snapshot['locality'] ?? '')];
        }
    }
    foreach (bms_portability_prepare_place_references($references) as $from => $to) {
        $restore['place_map'][(string)$from] = (int)$to;
    }

    $restore['prepared'] = true;
    return $restore;
}

/**
 * Remove Markdown links and images that point at any of the given media
 * paths. An image inside a link is removed as any image is, and the link
 * stays; a link that is removed keeps the images in its label, and code
 * stays as it is (bms_markdown_rewrite_references()). With $imagesOnly,
 * every link stays.
 */
function bms_import_remove_media_references(string $body, array $paths, bool $imagesOnly = false): string
{
    if ($body === '' || $paths === []) {
        return $body;
    }
    $paths = array_fill_keys($paths, true);
    $body = bms_markdown_rewrite_references($body, static function (array $reference) use ($paths, $imagesOnly): ?string {
        $path = bms_portability_media_path_from_url($reference['url']);
        if ($reference['code'] || ($imagesOnly && !$reference['image']) || $path === '' || !isset($paths[$path])) {
            return null;
        }
        return $reference['image'] ? '' : implode(' ', $reference['images']);
    });
    return trim(bms_import_collapse_blank_lines($body));
}

/**
 * What an import writes for every item, and what its items share in one
 * request: the owner's choices, the media library restore, and the media
 * already copied in this request.
 *
 * @param array<string,mixed> $restore the result of bms_import_prepare_restore()
 * @param list<string> $instants the publication times of the items, as UTC values
 * @return array<string,mixed>
 */
function bms_import_commit_context(string $targetStatus, bool $preserveDates, string $duplicatePolicy, string $mediaPolicy = 'remote', array $restore = [], bool $federate = false, array $instants = [], int $previewId = 0): array
{
    // Publication times are restored as exact instants. Let this site read
    // them as UTC first; see bms_portability_prepare_publication_cutover().
    $cutover = '';
    $instants = array_values(array_filter(array_map('strval', $instants), static fn(string $instant): bool => $instant !== ''));
    if ($preserveDates && $instants !== []) {
        $cutover = bms_portability_prepare_publication_cutover($instants);
    }
    return [
        'target_status' => in_array($targetStatus, ['draft', 'published', 'scheduled', 'original'], true) ? $targetStatus : 'draft',
        'preserve_dates' => $preserveDates,
        'duplicate_policy' => in_array($duplicatePolicy, ['skip', 'rename'], true) ? $duplicatePolicy : 'skip',
        'media_policy' => in_array($mediaPolicy, ['remote', 'import', 'skip'], true) ? $mediaPolicy : 'remote',
        'federate' => $federate,
        'cutover' => $cutover,
        'preview_id' => $previewId,
        'media_map' => is_array($restore['media_map'] ?? null) ? array_map('strval', $restore['media_map']) : [],
        'media_removed' => is_array($restore['media_removed'] ?? null) ? array_values(array_map('strval', $restore['media_removed'])) : [],
        'place_map' => is_array($restore['place_map'] ?? null) ? $restore['place_map'] : [],
        'media_cache' => [],
        'author_id' => bms_current_user_id(),
    ];
}

/** How an imported item's result starts, or says, that it got another slug, holds nothing, or lost media. The preview's filters look for them. */
const BMS_IMPORT_RESULT_RENAMED = 'Imported with the slug ';
const BMS_IMPORT_RESULT_EMPTY = 'It holds no text and nothing else to show, so it is a draft.';
const BMS_IMPORT_RESULT_MEDIA = 'Some of its media was not copied. ';

/** An empty import summary, as each import step returns it. */
function bms_import_empty_summary(): array
{
    return ['imported' => 0, 'skipped' => 0, 'failed' => 0, 'published' => 0, 'drafted' => 0, 'media_imported' => 0, 'media_removed' => 0, 'media_failed' => 0, 'pinned' => 0, 'scheduled_as_draft' => [], 'empty_as_draft' => [], 'protected_as_draft' => [], 'not_public_as_draft' => [], 'ahead_as_draft' => [], 'private_as_draft' => [], 'times_approximate' => 0, 'details' => [], 'failures' => []];
}

/** Add one item's summary to the summary of its step. */
function bms_import_merge_summary(array $summary, array $item): array
{
    foreach ($item as $key => $value) {
        if (is_int($value)) {
            $summary[$key] = (int)($summary[$key] ?? 0) + $value;
        } elseif (is_array($value)) {
            $summary[$key] = array_merge(is_array($summary[$key] ?? null) ? $summary[$key] : [], $value);
        }
    }
    return $summary;
}

/**
 * Whether a post of $contentType already holds $slug, published, a draft,
 * or scheduled, or a file waiting in a Markdown Folders folder does: its
 * import replaces a post with the same slug and status. An import item
 * with that slug is a duplicate.
 */
function bms_import_slug_is_taken(string $slug, string $contentType): bool
{
    foreach (['published', 'draft', 'scheduled'] as $status) {
        if (bms_find_database_content_by_slug_status($slug, $status, $contentType)) {
            return true;
        }
    }
    $folder = $contentType === 'page' ? 'pages/' : '';
    return is_file(bms_content_path($folder . 'published/' . $slug . '.md')) || is_file(bms_content_path($folder . 'drafts/' . $slug . '.md'));
}

/**
 * The slugs of the Stream archive's numbered family, such as page-2, that the
 * preview's own Stream Post items carry. None of them is given to another
 * item, so every item keeps its post. An item's own slug is used as it is.
 *
 * @return array<string,true>
 */
function bms_import_carried_archive_slugs(array $context): array
{
    $previewId = (int)($context['preview_id'] ?? 0);
    if ($previewId < 1) {
        return [];
    }
    $statement = bms_db()->prepare('SELECT DISTINCT slug FROM ' . bms_table('import_preview_items') . " WHERE preview_id = ? AND content_type = 'stream' AND (slug LIKE 'page-%' OR slug LIKE 'stream-%')");
    $statement->execute([$previewId]);
    return array_fill_keys($statement->fetchAll(PDO::FETCH_COLUMN), true);
}

/**
 * The first numbered address, such as page-2, for a Stream Post whose slug
 * $slug the Stream archive keeps (bms_stream_slug_is_reserved()): one no post
 * holds and that nothing else in this import carries ($carried).
 *
 * @param array<string,true> $carried
 */
function bms_import_free_archive_slug(string $slug, array $carried): string
{
    $held = bms_slug_held_by(['stream'], '');
    return bms_first_free_slug($slug, static fn(string $candidate): bool => bms_stream_slug_is_reserved($candidate) || isset($carried[$candidate]) || $held($candidate));
}

/**
 * The numbered address an earlier import gave the post whose slug $slug the
 * Stream archive keeps, as $same answers for a stored post, or ''. An address
 * something else in this import carries is that item's own, not an earlier
 * one of this post.
 *
 * @param array<string,true> $carried
 * @param Closure(array):bool $same
 * @param list<string> $statuses
 */
function bms_import_earlier_archive_slug(string $slug, array $carried, Closure $same, array $statuses = ['published', 'draft', 'scheduled']): string
{
    for ($number = 2; ; $number++) {
        $numbered = $slug . '-' . $number;
        if (isset($carried[$numbered])) {
            continue;
        }
        if (!bms_database_slug_exists($numbered, '', 'stream')) {
            return '';
        }
        foreach ($statuses as $status) {
            $post = bms_find_database_content_by_slug_status($numbered, $status, 'stream');
            if ($post && $same($post)) {
                return $numbered;
            }
        }
    }
}

/**
 * The address of the post an earlier import made of $item, whose source names
 * none, or '': $made, or $made with a number. A post this import wrote is
 * another item's. The post has the item's title, text and photos, and its
 * time where the source names one and the import keeps it. Where the time
 * says more than a day, and no other item of the preview has it at this
 * address, the title or the text is enough: the owner changed the other. The
 * text is the same too when it reads alike (bms_import_draft_reads_as()): an
 * earlier version may have read its bold, italics, or code another way.
 */
function bms_import_post_of_made_slug(string $made, BMS_ImportItem $item, array $context): string
{
    $previewId = (int)($context['preview_id'] ?? 0);
    $instant = !empty($context['preserve_dates']) ? bms_portability_utc_from_value($item->metaValue('published_at')) : '';
    if ($instant > gmdate('Y-m-d H:i:s')) {
        // A draft doesn't keep a time that is still to come.
        $instant = '';
    }
    $like = addcslashes($made, '%_\\') . '-%';
    $madeAt = '%"stream_created_at":"' . addcslashes($item->createdAt, '%_\\') . '"%';
    $statement = bms_db()->prepare('SELECT * FROM ' . bms_table('posts') . " AS post WHERE post_type = 'stream' AND status IN ('published', 'draft', 'scheduled') AND (slug = ? OR slug LIKE ?)"
        . ' AND NOT EXISTS (SELECT 1 FROM ' . bms_table('import_preview_items') . ' AS written WHERE written.preview_id = ? AND written.post_id = post.id)'
        . ($instant !== '' ? ' AND (published_at = ? OR content_front_matter LIKE ?)' : '') . ' ORDER BY id');
    $statement->execute(array_merge([$made, $like, $previewId], $instant !== '' ? [$instant, $madeAt] : []));
    $madeUp = bms_import_title_is_made_up($item->title);
    $text = bms_stream_clean_text_for_seo($item->body);
    $photos = [bms_import_photo_names($item->body, $item->mediaGallery)];
    if (($context['media_policy'] ?? '') === 'skip') {
        // Without its photos, as this choice stores it.
        $photos[] = [];
    }
    $changed = '';
    while (is_array($row = $statement->fetch())) {
        if (preg_match('/^(?:-[0-9]+)?$/D', substr((string)$row['slug'], strlen($made))) !== 1) {
            continue;
        }
        $post = bms_database_row_to_content_page($row);
        $sameTitle = trim((string)$post['title']) === trim($item->title);
        $sameText = bms_stream_clean_text_for_seo((string)$post['body']) === $text;
        if ($sameText && ($sameTitle || $madeUp) && in_array(bms_import_photo_names((string)$post['body'], $post['media_gallery']), $photos, true)) {
            $statement->closeCursor();
            return (string)$row['slug'];
        }
        // A draft has no publication time: the second its source says it was
        // made stands for it. A later version may read its text another way,
        // so a text is the same when most of its words are, and with it the
        // title of a published post can be another.
        $readsAlike = ($instant !== '' || ($sameTitle && (string)($post['stream_created_at'] ?? '') === $item->createdAt)) && bms_import_draft_reads_as($post, $item);
        if ($changed === '' && ($instant !== '' ? $sameText || ($sameTitle && !$madeUp) || $readsAlike : $readsAlike)) {
            $changed = (string)$row['slug'];
        }
    }
    if (str_ends_with($item->createdAt, ' 00:00:00')) {
        return '';
    }
    if ($changed === '') {
        // The address made of a draft's text changes when the text is read
        // another way, so its title and second find it under any address.
        return $instant === '' ? bms_import_draft_made_then($item, $previewId, $madeAt) : '';
    }
    $others = bms_db()->prepare('SELECT COUNT(*) FROM ' . bms_table('import_preview_items') . " WHERE preview_id = ? AND content_type = 'stream' AND (slug = ? OR slug LIKE ?) AND item_json LIKE ?");
    $others->execute([$previewId, $made, $like, '%"created_at":"' . addcslashes($item->createdAt, '%_\\') . '"%']);
    return (int)$others->fetchColumn() > 1 ? '' : $changed;
}

/**
 * The address of the one draft, from any address, that has $item's title and
 * the second its source says it was made ($madeAt, as its front matter holds
 * it), or ''. Two items of the preview with both are not told apart.
 */
function bms_import_draft_made_then(BMS_ImportItem $item, int $previewId, string $madeAt): string
{
    $posts = bms_db()->prepare('SELECT * FROM ' . bms_table('posts') . " AS post WHERE post_type = 'stream' AND status IN ('published', 'draft', 'scheduled') AND title = ? AND content_front_matter LIKE ?"
        . ' AND NOT EXISTS (SELECT 1 FROM ' . bms_table('import_preview_items') . ' AS written WHERE written.preview_id = ? AND written.post_id = post.id) ORDER BY id LIMIT 20');
    $posts->execute([trim($item->title), $madeAt, $previewId]);
    $slug = '';
    foreach ($posts->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (bms_import_draft_reads_as(bms_database_row_to_content_page($row), $item)) {
            $slug = (string)$row['slug'];
            break;
        }
    }
    if ($slug === '') {
        return '';
    }
    $written = static fn(string $name, string $value): string => '%' . addcslashes('"' . $name . '":' . json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), '%_\\') . '%';
    $others = bms_db()->prepare('SELECT COUNT(*) FROM ' . bms_table('import_preview_items') . " WHERE preview_id = ? AND content_type = 'stream' AND item_json LIKE ? AND item_json LIKE ?");
    $others->execute([$previewId, $written('title', $item->title), $written('created_at', $item->createdAt)]);
    return (int)$others->fetchColumn() > 1 ? '' : $slug;
}

/**
 * Whether the post $post reads as $item does, though a version of the
 * import may have read it another way: more than half the words of the
 * shorter are in the other. Addresses, pictures, and shortcodes are not
 * words. Where one of the two has none, as a [gallery] an earlier version
 * kept as written, their photos agree, or one has none.
 */
function bms_import_draft_reads_as(array $post, BMS_ImportItem $item): bool
{
    $words = static function (string $body): array {
        $prose = preg_replace(['/!\\\\?\[[^\]\n]*\]\([^)\n]*\)/', '#https?://[^\s)\]"]+#', '#\[/?(?:caption|gallery|video|audio|playlist|embed)\b[^\]\n]*\]#'], ' ', $body) ?? $body;
        // Chinese and Japanese put no spaces between words: each letter is one.
        preg_match_all('/[\p{Han}\p{Hiragana}\p{Katakana}]|(?:(?![\p{Han}\p{Hiragana}\p{Katakana}])[\p{L}\p{N}])+/u', bms_text_lower($prose), $found);
        return array_unique($found[0] ?? []);
    };
    $stored = $words((string)($post['body'] ?? ''));
    $read = $words($item->body);
    if ($stored !== [] && $read !== []) {
        return 2 * count(array_intersect($read, $stored)) > min(count($read), count($stored));
    }
    $theirs = bms_import_photo_names((string)($post['body'] ?? ''), (array)($post['media_gallery'] ?? []));
    $its = bms_import_photo_names($item->body, $item->mediaGallery);
    return $theirs === [] || $its === [] || array_intersect($its, $theirs) !== [];
}

/**
 * The names of the photos in $body and $gallery, each once, in order: the
 * name a file came with, for one in the Media Library, so a photo and the
 * copy an import made of it have one name.
 *
 * @return list<string>
 */
function bms_import_photo_names(string $body, array $gallery): array
{
    $addresses = array_map('strval', $gallery);
    bms_markdown_rewrite_references($body, static function (array $reference) use (&$addresses): ?string {
        if ($reference['image'] && !$reference['code']) {
            $addresses[] = (string)$reference['url'];
        }
        return null;
    });
    $names = [];
    foreach ($addresses as $address) {
        $path = bms_portability_media_path_from_url($address);
        $media = $path !== '' ? bms_media_find_by_public_path($path) : null;
        $name = (string)($media['original_filename'] ?? '') ?: basename(rawurldecode((string)parse_url($address, PHP_URL_PATH)));
        $names[bms_slug_text((string)pathinfo($name, PATHINFO_FILENAME))] = true;
    }
    ksort($names);
    return array_map('strval', array_keys($names));
}

/** The first of $made-2, $made-3 and so on that no post has and no item of the preview brings. */
function bms_import_free_made_slug(string $made, int $previewId): string
{
    $carried = bms_db()->prepare('SELECT 1 FROM ' . bms_table('import_preview_items') . " WHERE preview_id = ? AND content_type = 'stream' AND slug = ? LIMIT 1");
    $held = bms_slug_held_by(['stream'], '');
    return bms_first_free_slug($made, static function (string $candidate) use ($carried, $held, $previewId): bool {
        $carried->execute([$previewId, $candidate]);
        $brought = $carried->fetchColumn() !== false;
        $carried->closeCursor();
        return $brought || $held($candidate);
    });
}

/** Whether the stored post $post holds the text $body, line breaks of any kind aside. A post without text holds none. */
function bms_import_post_holds(array $post, string $body): bool
{
    $text = static fn(string $value): string => trim(str_replace(["\r\n", "\r"], "\n", $value));
    return $text($body) !== '' && $text((string)($post['body'] ?? '')) === $text($body);
}

/**
 * An item's text, featured media, and gallery as its import reads them for
 * media. A Bonumark export restores its own media library: its posts keep
 * their bodies, and only references to restored or removed library files
 * change. A photo whose file could not be restored is left out, unless the
 * site has a file at its address, and 'failed' names its path: what then holds
 * nothing is no post to show. A link to such a file stays, with its words. Remote images stay remote unless media is
 * skipped.
 *
 * @return array{body:string,featured:string,gallery:list<string>,failed:list<string>}
 */
function bms_import_item_media_sources(BMS_ImportItem $item, array $context): array
{
    $body = $item->body;
    $featuredMedia = $item->featuredMedia;
    $mediaGallery = bms_normalize_media_gallery($item->mediaGallery, $featuredMedia);
    if ($mediaGallery) {
        $featuredMedia = (string)$mediaGallery[0];
    }
    $failed = [];
    if ($item->metaValue('exact') === '1') {
        $changes = bms_import_item_media_changes($context, $body, $mediaGallery);
        if ($changes['removed'] !== []) {
            $body = bms_import_remove_media_references($body, $changes['removed']);
        }
        if ($changes['failed'] !== []) {
            $photos = $mediaGallery;
            foreach (bms_markdown_references($body) as $reference) {
                if ($reference['image'] && !$reference['code']) {
                    $photos[] = $reference['url'];
                }
            }
            $photos = array_map(static fn($photo): string => bms_portability_media_path_from_url((string)$photo), $photos);
            // One the site has a file for at that address shows, and stays.
            $failed = array_values(array_filter(array_intersect($changes['failed'], $photos), static fn(string $path): bool => !bms_media_file_exists($path)));
            $body = bms_import_remove_media_references($body, $failed, true);
        }
        if ($changes['removed'] !== [] || $failed !== []) {
            $removedLookup = array_fill_keys(array_merge($changes['removed'], $failed), true);
            $mediaGallery = array_values(array_filter($mediaGallery, static fn($media): bool => !isset($removedLookup[bms_portability_media_path_from_url((string)$media)])));
        }
        $body = bms_portability_rewrite_media_references($body, $changes['map']);
        $mediaGallery = array_map(static fn($media): string => bms_portability_rewrite_media_value((string)$media, $changes['map']), $mediaGallery);
        // The first photo that is left, or none.
        $featuredMedia = (string)($mediaGallery[0] ?? '');
    }
    return ['body' => $body, 'featured' => $featuredMedia, 'gallery' => $mediaGallery, 'failed' => $failed];
}

/**
 * The remote images an item's import copies into Media, as
 * bms_import_commit_item() copies them, by address, with the address each
 * is fetched from: with Import media into Media, each image of its text,
 * gallery, or featured media that is on another site and not copied yet.
 * None when the item is skipped as a duplicate, and none from a Bonumark
 * export, whose remote images stay remote, unless its text holds staged
 * media, as bms_import_commit_item() reads it.
 *
 * @return array<string,string> address => address to fetch
 */
function bms_import_item_remote_image_fetches(BMS_ImportItem $item, array $context): array
{
    $exact = $item->metaValue('exact') === '1';
    if ((string)$context['media_policy'] !== 'import' || ($exact && bms_import_extract_staged_media_urls($item->body) === [])) {
        return [];
    }
    $contentType = bms_import_normalize_content_type($item->contentType);
    $slug = $contentType === 'page' ? bms_slug_text($item->slug) : bms_slugify($item->slug);
    $made = $contentType === 'stream' ? $item->metaValue('slug_made') : '';
    if ($slug !== '' && (string)$context['duplicate_policy'] === 'skip'
        && ($made !== '' ? bms_import_post_of_made_slug($made, $item, $context) !== '' : bms_import_slug_is_taken($slug, $contentType))) {
        return [];
    }
    $sources = bms_import_item_media_sources($item, $context);
    $fetches = bms_import_remote_image_fetches($sources['body'], $context['media_cache']);
    if (!$exact) {
        $candidates = $sources['gallery'] ?: ($sources['featured'] !== '' ? [$sources['featured']] : []);
        foreach ($candidates as $index => $media) {
            $media = trim((string)$media);
            if ($media !== '' && bms_import_is_remote_http_url($media)) {
                $fetches += bms_import_remote_image_fetches('![Gallery photo ' . ($index + 1) . '](' . $media . ')', $context['media_cache']);
            }
        }
    }
    return $fetches;
}

/**
 * Where the media library restore put the files an item uses: restored
 * files by their exported path, the paths left out, as chosen, and those of
 * files the export holds that could not be restored.
 *
 * @return array{map:array<string,string>,removed:list<string>,failed:list<string>}
 */
function bms_import_item_media_changes(array $context, string $body, array $gallery): array
{
    $previewId = (int)($context['preview_id'] ?? 0);
    if ($previewId < 1) {
        return ['map' => $context['media_map'], 'removed' => $context['media_removed'], 'failed' => []];
    }
    $paths = array_keys(bms_portability_referenced_media($body, $gallery));
    if ($paths === []) {
        return ['map' => [], 'removed' => [], 'failed' => []];
    }
    $map = [];
    $removed = [];
    $failed = [];
    foreach (array_chunk($paths, 200) as $chunk) {
        $statement = bms_db()->prepare('SELECT public_path, status, restored_path FROM ' . bms_table('import_preview_media') . ' WHERE preview_id = ? AND public_path IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')');
        $statement->execute(array_merge([$previewId], $chunk));
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ((string)$row['status'] === 'removed') {
                $removed[] = (string)$row['public_path'];
            } elseif ((string)$row['status'] === 'failed') {
                $failed[] = (string)$row['public_path'];
            } elseif ((string)($row['restored_path'] ?? '') !== '') {
                $map[(string)$row['public_path']] = (string)$row['restored_path'];
            }
        }
    }
    return ['map' => $map, 'removed' => $removed, 'failed' => $failed];
}

/** $item as a document of the post it becomes, as its source holds it. */
function bms_import_item_page(BMS_ImportItem $item): array
{
    $place = [];
    foreach (bms_portability_location_keys() as $key) {
        $place[$key] = $item->metaValue($key);
    }
    return $place + [
        'post_type' => bms_import_normalize_content_type($item->contentType),
        'title' => $item->title,
        'body' => $item->body,
        'description' => $item->description,
        'seo_title' => $item->metaValue('seo_title'),
        'featured_media' => $item->featuredMedia,
        'media_gallery' => $item->mediaGallery,
        'stream_created_at' => $item->createdAt,
        'date' => $item->date,
    ];
}

/**
 * When the post of $item was made, in UTC, as far as its source says: the
 * time its document keeps, or now when it keeps none. For one of an export
 * that v0.8.5 or earlier made, a time before this site left that version,
 * whenever it did.
 */
function bms_import_item_made_at(BMS_ImportItem $item): string
{
    return $item->metaValue('from_v085') === '1' ? '1970-01-01 00:00:00' : (bms_import_utc_instant($item->createdAt) ?: gmdate('Y-m-d H:i:s'));
}

/**
 * Those of the title, search title and description in $fields, the document
 * of the post $item becomes, that an earlier version made of its text and
 * that a save now stores otherwise, as it stores them: the spelling of v0.8.5
 * and earlier (bms_stream_page_with_made_values()), and, for one of an export
 * v0.8.7 or earlier made, migration 0036's rule (bms_generated_text_changes()),
 * which such a site's upgrade applies. A later site's posts have had it, and
 * a file by itself names no version: what reads so there is the owner's.
 *
 * @return array<string,string>
 */
function bms_import_item_made_values(BMS_ImportItem $item, array $fields): array
{
    $madeAt = bms_import_item_made_at($item);
    $page = array_replace(bms_import_item_page($item), $fields);
    $values = [];
    if ($item->metaValue('from_v087') === '1') {
        require_once __DIR__ . '/generated-text-migration.php';
        $values = bms_generated_text_changes(['post_type' => $page['post_type'], 'title' => $page['title'], 'description' => $page['description'], 'content_body' => $page['body'], 'content_front_matter' => json_encode($page, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]);
    }
    if ($page['post_type'] === 'stream') {
        $made = bms_stream_page_with_made_values(array_replace($page, $values), $madeAt);
        $values = array_intersect_key($made, ['title' => true, 'seo_title' => true, 'description' => true]);
    }
    return array_map('strval', $values);
}

/**
 * Write one prepared item. Stream Posts this import publishes reach
 * ActivityPub followers only when the context's federate choice is true:
 * see bms_publication_import(). Without it, no Create, Update, or Delete is
 * recorded for them now or when they are later edited, unpublished,
 * republished, or trashed. Imported drafts and scheduled posts federate
 * when they are published, as native posts do.
 *
 * An item with a password in its source, such as a password-protected
 * WordPress post, is always written as a draft: Bonumark has no post
 * passwords, so publishing it would show it to everyone. So is an item its
 * source does not show to everyone, such as a private, draft, pending, or
 * scheduled one, whatever its format and whatever the target status asks for;
 * only a scheduled post whose source names its time stays scheduled where its
 * own status is asked for. So is one whose own date is still to come, as in
 * Markdown Folders, but for a post a Bonumark export holds as published, with
 * its own status. A draft keeps no time that is still to come: see
 * bms_import_draft_dates(). An item
 * left without anything to show, such as a post of one photo that can't be
 * copied, is a draft too, and named.
 *
 * Returns what happened, 'imported' or 'skipped' with the post written and a
 * note, and adds to $summary what was written: a skipped item is counted as
 * skipped only. Throws when the item cannot be written; the
 * caller rolls back what it wrote.
 *
 * @return array{status:string,post_id:int,message:string}
 */
function bms_import_commit_item(BMS_ImportItem $item, array &$context, array &$summary): array
{
    $targetStatus = (string)$context['target_status'];
    $preserveDates = (bool)$context['preserve_dates'];
    $duplicatePolicy = (string)$context['duplicate_policy'];
    $mediaPolicy = (string)$context['media_policy'];
    $exact = $item->metaValue('exact') === '1';
    $contentType = bms_import_normalize_content_type($item->contentType);
    $label = $item->title !== '' ? $item->title : $item->slug;
    $status = $targetStatus === 'original' ? bms_import_normalize_status($item->status) : $targetStatus;
    // The lists of $summary this item is named in, once it is written.
    $named = [];
    $details = [];
    if ($item->metaValue('password_protected') === '1') {
        if ($status !== 'draft') {
            $named[] = 'protected_as_draft';
        }
        $status = 'draft';
    } elseif ($item->metaValue('source_not_public') === '1' && !($targetStatus === 'original' && $item->status === 'scheduled')) {
        if ($status !== 'draft') {
            $named[] = 'not_public_as_draft';
        }
        $status = 'draft';
    }
    if ($status === 'published' && ($targetStatus === 'published' || !$exact) && bms_portability_utc_from_value($item->metaValue('published_at')) > gmdate('Y-m-d H:i:s')) {
        $named[] = 'ahead_as_draft';
        $status = 'draft';
    }
    $scheduledAt = '';
    if ($status === 'scheduled' && $contentType === 'stream') {
        // A scheduled post needs a time still ahead. Without one it
        // would never publish, or publish at once, so it waits as a draft.
        $scheduledAt = bms_portability_utc_from_value($item->metaValue('scheduled_at'));
        $due = $scheduledAt !== '' ? (new DateTimeImmutable($scheduledAt, bms_utc_timezone()))->getTimestamp() : 0;
        if ($scheduledAt === '' || $due <= time()) {
            $named[] = 'scheduled_as_draft';
            $details[] = 'Imported “' . $label . '” as a draft because its scheduled time ' . ($scheduledAt === '' ? 'is missing.' : 'has already passed.');
            $status = 'draft';
            $scheduledAt = '';
        }
    }
    if ($contentType === 'page' && $status === 'scheduled') {
        $status = 'draft';
    }
    ['date' => $date, 'created_at' => $createdAt, 'published_at' => $publishedAt] = bms_import_item_dates($item, $status, $preserveDates);
    $slug = $contentType === 'page' ? bms_slug_text($item->slug) : bms_slugify($item->slug);
    if ($slug === '') {
        $slug = $contentType === 'page'
            ? bms_page_unique_slug($item->title !== '' ? $item->title : 'Imported Page')
            : bms_stream_unique_slug(bms_stream_slug_base($item->body, $createdAt, bms_stream_media_context_from_path($item->featuredMedia)));
    }

    // One this import made, since the source names none: the post that has it
    // is this item from an earlier import, or another one.
    $made = $item->metaValue('slug_made');
    // It is looked for under every number, since the item's own can differ
    // from one file to the next.
    if ($made !== '' && $duplicatePolicy === 'skip' && $contentType === 'stream' && !bms_stream_slug_is_reserved($made)) {
        $earlier = bms_import_post_of_made_slug($made, $item, $context);
        if ($earlier !== '') {
            $slug = $earlier;
        } elseif (bms_import_slug_is_taken($slug, 'stream')) {
            $slug = bms_import_free_made_slug($made, (int)($context['preview_id'] ?? 0));
        }
    }

    // The Stream archive's own address: no post gets it.
    $reserved = $contentType === 'stream' && bms_stream_slug_is_reserved($slug);

    if (bms_import_slug_is_taken($slug, $contentType)) {
        if ($duplicatePolicy === 'skip') {
            $summary['skipped']++;
            $summary['details'][] = 'Skipped duplicate slug: ' . $slug;
            return ['status' => 'skipped', 'post_id' => 0, 'message' => 'Skipped: a post with the slug ' . $slug . ' already exists.'];
        }
        if (!$reserved) {
            // A draft's address follows its text or title, so the site has to
            // know the number it gives here as its own.
            $toNumber = $status === 'published' ? $slug : bms_slug_to_number(bms_import_item_page($item), $slug);
            $slug = $contentType === 'page' ? bms_page_unique_slug($toNumber) : bms_stream_unique_slug($toNumber);
            if (strlen($slug) > 190) {
                throw new RuntimeException('Renaming its duplicate slug would make the slug longer than the 190 characters Bonumark Stream stores.');
            }
        }
    }
    if ($reserved) {
        $carried = bms_import_carried_archive_slugs($context);
        // An earlier import gave the post a numbered address. It is that
        // post again when it holds the same text, the same title, or, where
        // the import keeps the source's, the same time.
        $time = $preserveDates ? $createdAt : '';
        $earlier = $duplicatePolicy !== 'skip' ? '' : bms_import_earlier_archive_slug($slug, $carried, static fn(array $post): bool => bms_import_post_holds($post, $item->body)
            || (trim($item->title) !== '' && trim((string)($post['title'] ?? '')) === trim($item->title))
            || ($time !== '' && (string)($post['stream_created_at'] ?? '') === $time));
        if ($earlier !== '') {
            $summary['skipped']++;
            $summary['details'][] = 'Skipped duplicate slug: ' . $earlier;
            return ['status' => 'skipped', 'post_id' => 0, 'message' => 'Skipped: a post with the slug ' . $earlier . ' already exists.'];
        }
        // As when another post has it: the next free one.
        $slug = bms_import_free_archive_slug($slug, $carried);
    }

    ['body' => $body, 'featured' => $featuredMedia, 'gallery' => $mediaGallery, 'failed' => $unrestored] = bms_import_item_media_sources($item, $context);
    foreach ($unrestored as $path) {
        // The import's result counts the files; this names the post.
        $summary['details'][] = 'Could not import media ' . basename($path) . ': the export\'s file could not be restored.';
    }

    // The remote images to copy were downloaded before the item's
    // transaction started (bms_import_commit_preview_item()).
    $context['media_downloads'] ??= [];
    $hasStagedMedia = count(bms_import_extract_staged_media_urls($body)) > 0;
    if (($mediaPolicy !== 'remote' && (!$exact || $mediaPolicy === 'skip')) || $hasStagedMedia) {
        $mediaResult = bms_import_apply_media_policy_to_body($body, $mediaPolicy, $context['media_cache'], $context['media_downloads']);
        $body = $mediaResult['body'];
        $summary['media_imported'] += (int)$mediaResult['imported'];
        $summary['media_removed'] += (int)$mediaResult['removed'];
        $summary['media_failed'] += (int)$mediaResult['failed'];
        foreach ($mediaResult['warnings'] as $warning) {
            $summary['details'][] = $warning;
        }
    }

    $galleryCandidates = $mediaGallery ?: ($featuredMedia !== '' ? [$featuredMedia] : []);
    $processedGallery = [];
    foreach ($galleryCandidates as $galleryIndex => $galleryMedia) {
        $galleryMedia = trim((string)$galleryMedia);
        if ($galleryMedia === '') {
            continue;
        }
        $isStaged = bms_import_is_staged_media_url($galleryMedia);
        $isRemote = bms_import_is_remote_http_url($galleryMedia);
        $mediaNeedsProcessing = $isStaged
            || ($mediaPolicy === 'import' && $isRemote && !$exact)
            || ($mediaPolicy === 'skip' && ($isStaged || $isRemote));
        if ($mediaNeedsProcessing) {
            $mediaProbe = '![Gallery photo ' . ($galleryIndex + 1) . '](' . $galleryMedia . ')';
            $mediaResult = bms_import_apply_media_policy_to_body($mediaProbe, $mediaPolicy, $context['media_cache'], $context['media_downloads']);
            $summary['media_imported'] += (int)$mediaResult['imported'];
            $summary['media_removed'] += (int)$mediaResult['removed'];
            $summary['media_failed'] += (int)$mediaResult['failed'];
            foreach ($mediaResult['warnings'] as $warning) {
                $summary['details'][] = $warning;
            }
            if (preg_match('/!\[[^\]]*\]\((' . bms_markdown_address_pattern() . '|[^)\s]+)(?:\s+"[^"]*")?\)/', (string)$mediaResult['body'], $mediaMatch) === 1) {
                $mediaPath = bms_import_local_url_to_media_path((string)$mediaMatch[1]);
                $galleryMedia = $mediaPath !== '' ? $mediaPath : (string)$mediaMatch[1];
            } elseif ($mediaPolicy === 'skip' || $isStaged) {
                // Left out, or a file of the archive that can't be used.
                $galleryMedia = '';
            }
        }
        if ($galleryMedia !== '') {
            $processedGallery[] = $galleryMedia;
        }
    }
    $mediaGallery = bms_normalize_media_gallery($processedGallery);
    $featuredMedia = $mediaGallery[0] ?? '';

    // Fields carried by the importer: SEO, link preview, location, the
    // schedule, and the mark of a post the Remote API created
    // (bms_content_is_remote_api_post()). Importers that read none of them
    // leave these empty.
    $carried = [
        'seo_title' => $item->metaValue('seo_title'),
        'robots' => $item->metaValue('robots'),
        'remote_api' => $item->metaValue('remote_api') === '1' ? '1' : '',
    ];
    foreach (bms_portability_link_preview_keys() as $key) {
        $carried[$key] = $item->metaValue($key);
    }
    foreach (bms_portability_location_keys() as $key) {
        $carried[$key] = $item->metaValue($key);
    }
    $placeId = (int)$carried['location_place_id'];
    if ($placeId > 0 && isset($context['place_map'][(string)$placeId])) {
        $carried['location_place_id'] = (string)(int)$context['place_map'][(string)$placeId];
    }
    // An import never writes the line an emptied draft is given, so what
    // holds nothing else waits as a draft, and is named.
    if (bms_document_holds_nothing(['body' => $body, 'featured_media' => $featuredMedia, 'media_gallery' => $mediaGallery] + $carried)) {
        $body = '';
        $named[] = 'empty_as_draft';
        if ($status !== 'draft') {
            $status = 'draft';
            $scheduledAt = '';
            ['date' => $date, 'created_at' => $createdAt, 'published_at' => $publishedAt] = bms_import_item_dates($item, $status, $preserveDates);
        }
    }
    $section = $status === 'published' ? 'published' : ($status === 'scheduled' ? 'scheduled' : 'drafts');
    $databaseSection = $contentType === 'page' ? 'pages/' . $section : $section;
    $exportedScheduledAt = bms_portability_utc_from_value($item->metaValue('scheduled_at'));
    $publishedScheduledAt = $status === 'published' && $contentType === 'stream' && $preserveDates ? $exportedScheduledAt : '';
    $carried['scheduled_at'] = $status === 'scheduled' ? $scheduledAt : $publishedScheduledAt;

    if ($contentType === 'page') {
        $fields = array_merge([
            'title' => $item->title,
            'slug' => $slug,
            'status' => $status,
            'date' => $date,
            'content_type' => 'page',
            'description' => $item->description,
            'featured_media' => $featuredMedia,
            'media_gallery' => $mediaGallery,
            'stream_created_at' => $createdAt,
        ], $carried);
        $fields = bms_page_prepare_metadata_fields($fields, $body, '');
        $fields['slug'] = $slug;
        $fields['status'] = $status;
        $fields['date'] = $date;
    } else {
        $fields = array_merge([
            'title' => $item->title,
            'slug' => $slug,
            'status' => $status,
            'date' => $date,
            'content_type' => 'stream',
            'description' => $item->description,
            'category' => 'Stream',
            'tags' => $item->tags,
            'featured_media' => $featuredMedia,
            'media_gallery' => $mediaGallery,
            'stream_created_at' => $createdAt,
        ], $carried);
        $fields = bms_stream_prepare_metadata_fields($fields, $body, '');
        $fields['slug'] = $slug;
        $fields['status'] = $status;
        $fields['date'] = $date;
        $fields['stream_created_at'] = $createdAt;
    }
    if ($exact) {
        // Keep the exported values, empty ones included, instead of the
        // titles and descriptions the editor would generate.
        if (trim($item->title) !== '') {
            $fields['title'] = $item->title;
        }
        $fields['description'] = $item->description;
        $fields['seo_title'] = $carried['seo_title'];
    }
    if ($status !== 'published' || $item->metaValue('from_v087') === '1') {
        // What an earlier version made of a draft's text follows it here too,
        // and what v0.8.7 or earlier made of a published post's is made right,
        // as an upgrade of its site does.
        $fields = array_replace($fields, bms_import_item_made_values($item, $fields));
    }

    $raw = bms_build_markdown_document($fields, $body, false);
    $page = bms_parse_markdown_string($raw);
    $page['content_type'] = $contentType;
    $page['post_type'] = $contentType;
    if ($carried['scheduled_at'] !== '') {
        $page['scheduled_at'] = $carried['scheduled_at'];
    }
    $filename = $page['slug'] . '.md';
    if (bms_find_database_content_by_slug_status((string)$page['slug'], $status, $contentType)) {
        $summary['skipped']++;
        $summary['details'][] = 'Skipped duplicate content record: ' . $filename;
        return ['status' => 'skipped', 'post_id' => 0, 'message' => 'Skipped: a post with the slug ' . $page['slug'] . ' already exists.'];
    }

    // The record is written inside the import's federation choice.
    $authorId = $context['author_id'];
    bms_publication_import((bool)$context['federate'], static function () use ($contentType, $page, $databaseSection, $filename, $authorId): void {
        if ($contentType === 'page') {
            bms_sync_page_metadata($page, $databaseSection, $filename, $authorId);
        } else {
            bms_sync_stream_metadata($page, $databaseSection, $filename, $authorId);
        }
    });

    // Columns the content record does not carry: the publication time, the
    // time a published post was scheduled for, and the pin state.
    $post = bms_find_post_by_slug_status((string)$page['slug'], $status, $contentType);
    $postId = is_array($post) ? (int)($post['id'] ?? 0) : 0;
    if ($postId < 1) {
        throw new RuntimeException('The post was not found after it was written.');
    }
    $updates = [];
    if ($publishedAt !== '') {
        $cutover = (string)$context['cutover'];
        $storage = bms_portability_published_at_storage($publishedAt, $cutover !== '' ? $cutover : bms_portability_current_cutover());
        $updates['published_at'] = $storage['value'];
        if (!$storage['exact']) {
            $summary['times_approximate']++;
            $summary['details'][] = 'The publication time of “' . $item->title . '” could not be stored exactly on this site because of its pre-0.5.23 timestamp history.';
        }
    }
    if ($publishedScheduledAt !== '') {
        $updates['scheduled_at'] = $publishedScheduledAt;
    }
    if ($status === 'published' && $contentType === 'stream' && $item->metaValue('is_pinned') === '1') {
        $pinnedAt = $preserveDates ? bms_portability_utc_from_value($item->metaValue('pinned_at')) : '';
        $updates['is_pinned'] = 1;
        $updates['pinned_at'] = $pinnedAt !== '' ? $pinnedAt : gmdate('Y-m-d H:i:s');
        $summary['pinned']++;
    }
    if ($updates !== []) {
        $assignments = implode(', ', array_map(static fn(string $column): string => $column . ' = :' . $column, array_keys($updates)));
        $stmt = bms_db()->prepare('UPDATE ' . bms_table('posts') . ' SET ' . $assignments . ' WHERE id = :id');
        $stmt->execute($updates + ['id' => $postId]);
        bms_stream_sort_key_refresh($postId);
    }

    if ($status === 'published') {
        $summary['published']++;
    } else {
        $summary['drafted']++;
    }
    if ($item->metaValue('source_private') === '1') {
        // Whatever status was chosen: its address is the source's.
        $named[] = 'private_as_draft';
    }
    foreach ($named as $list) {
        $summary[$list][] = $label;
    }
    // Media the source names and doesn't hold, such as a featured photo.
    $missing = array_values(array_filter(explode("\n", $item->metaValue('media_missing'))));
    $summary['media_failed'] += count($missing);
    $summary['details'] = array_merge($summary['details'], $missing, $details);
    $summary['imported']++;
    $sourceSlug = bms_slug_text($item->slug);
    $lost = array_values(array_filter($summary['details'], static fn(string $detail): bool => str_starts_with($detail, 'Could not import media')));
    return ['status' => 'imported', 'post_id' => $postId, 'message' => implode(' ', array_filter([
        $sourceSlug !== '' && $slug !== $sourceSlug ? BMS_IMPORT_RESULT_RENAMED . $slug . '.' : '',
        in_array('empty_as_draft', $named, true) ? BMS_IMPORT_RESULT_EMPTY : '',
        $lost !== [] ? BMS_IMPORT_RESULT_MEDIA . implode(' ', array_slice($lost, 0, 5)) : '',
    ], static fn(string $part): bool => $part !== ''))];
}

/**
 * The dates the post of $item is stored with in $status: its date and its
 * creation time, on this site's clock, and its publication time in UTC, ''
 * when it keeps none (bms_import_draft_dates()).
 *
 * @return array{date:string,created_at:string,published_at:string}
 */
function bms_import_item_dates(BMS_ImportItem $item, string $status, bool $preserveDates): array
{
    if (!$preserveDates) {
        $dates = ['date' => date('Y-m-d'), 'created_at' => date('Y-m-d H:i:s'), 'published_at' => ''];
        return $status === 'draft' ? bms_import_draft_dates(...array_values($dates)) : $dates;
    }
    $createdAt = $item->metaValue('exact') === '1' && (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $item->createdAt) === 1 || $item->createdAt === '')
        ? $item->createdAt
        : bms_import_normalize_datetime($item->createdAt);
    $dates = ['date' => bms_import_normalize_date($item->date), 'created_at' => $createdAt, 'published_at' => $status !== 'scheduled' ? bms_portability_utc_from_value($item->metaValue('published_at')) : ''];
    if ($status === 'draft') {
        $dates = bms_import_draft_dates(...array_values($dates));
        $dates['published_at'] = $item->metaValue('unpublished_draft') === '1' ? '' : $dates['published_at'];
    }
    return $dates;
}

/**
 * Why an item could not be written, for the owner. Bonumark's own messages
 * are shown as they are; a database error is named by what it means, never
 * by its internal detail, which the error log keeps.
 */
function bms_import_failure_reason(Throwable $e): string
{
    if ($e instanceof PDOException) {
        $message = $e->getMessage();
        $state = (string)$e->getCode();
        if (preg_match("/Data too long for column '([a-z_]+)'/i", $message, $match) === 1) {
            return 'Its ' . str_replace('_', ' ', $match[1]) . ' is longer than the database stores.';
        }
        if (str_contains($message, '1062') || str_contains($message, 'Duplicate entry')) {
            return 'Another post already uses its slug.';
        }
        if ($state === '22007' || $state === '22008' || str_contains($message, 'Incorrect datetime') || str_contains($message, 'Incorrect date')) {
            return 'One of its dates is not one the database can store.';
        }
        if (str_contains($message, 'Incorrect string value')) {
            return 'Its text has characters the database cannot store.';
        }
        if (str_contains($message, 'max_allowed_packet') || str_contains($message, 'gone away')) {
            return 'It is larger than this database server accepts in one statement. Ask your host to raise max_allowed_packet.';
        }
        return 'The database did not accept it (error ' . preg_replace('/[^A-Z0-9]/', '', $state) . ').';
    }
    return bms_admin_exception_message($e, 'It could not be written.');
}

/**
 * Forget the media an item copied before it failed: their records were
 * rolled back with the item, and a later item must not reuse them. A file
 * the item wrote straight into media/, outside a hold, is removed; a held
 * file never reached media/ and was removed with its hold.
 *
 * @param list<string> $before the media cache's keys before the item
 */
function bms_import_forget_item_media(array &$context, array $before): void
{
    $kept = array_fill_keys($before, true);
    foreach ($context['media_cache'] as $url => $localUrl) {
        if (isset($kept[$url])) {
            continue;
        }
        unset($context['media_cache'][$url]);
        $path = bms_import_local_url_to_media_path((string)$localUrl);
        if ($path !== '' && bms_portability_clean_media_path($path) !== '' && bms_media_find_by_public_path($path) === null) {
            $file = bms_public_path($path);
            if (is_file($file) && !is_link($file)) {
                @unlink($file);
            }
        }
    }
}

/**
 * Write one item of a preview, and record what happened to it, in one
 * transaction: a request stopped at any point leaves the item either
 * written and recorded or neither, so continuing never writes it twice. An
 * item that cannot be written is rolled back and recorded as failed, with
 * the reason, and the import goes on. False when the item waits for the
 * next step, because not all of its remote images are fetched yet
 * (BMS_ImportPictures).
 *
 * @param array<string,mixed> $row a row of import_preview_items
 */
function bms_import_commit_preview_item(int $previewId, array $row, array &$context, array &$summary): bool
{
    $pdo = bms_db();
    $position = (int)$row['position'];
    $label = (string)($row['label'] ?? ('Item ' . $position));
    $items = bms_table('import_preview_items');
    $record = $pdo->prepare('UPDATE ' . $items . ' SET status = ?, post_id = ?, result = ? WHERE preview_id = ? AND position = ?');
    $advance = $pdo->prepare('UPDATE ' . bms_table('import_previews') . ' SET next_position = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?');
    $fail = static function (string $reason) use ($pdo, $record, $advance, $previewId, $position, $label, &$summary): void {
        $owns = !$pdo->inTransaction();
        if ($owns) {
            $pdo->beginTransaction();
        }
        $record->execute(['failed', null, $reason, $previewId, $position]);
        $advance->execute([$position + 1, $previewId]);
        if ($owns) {
            $pdo->commit();
        }
        $summary['failed']++;
        $summary['failures'][] = ['position' => $position, 'label' => $label, 'reason' => $reason];
    };

    $problems = json_decode((string)($row['problems'] ?? ''), true);
    if (is_array($problems) && $problems !== []) {
        $fail(implode(' ', array_map('strval', $problems)));
        return true;
    }
    $data = json_decode((string)($row['item_json'] ?? ''), true);
    if (!is_array($data)) {
        $fail('Its prepared copy could not be read. Create the preview again.');
        return true;
    }
    $item = BMS_ImportItem::fromArray($data);
    $itemSummary = bms_import_empty_summary();
    $cacheBefore = array_keys($context['media_cache']);
    try {
        // The remote images the item copies are downloaded before its
        // transaction starts, so no row stays locked while a download waits
        // for another site.
        $fetches = bms_import_item_remote_image_fetches($item, $context);
        $images = $fetches !== [] ? $context['pictures']->fetch($position, $fetches, (float)$context['deadline']) : [];
        if ($images === null) {
            return false;
        }
        $context['media_downloads'] = $images;
        // The media files the item copies are held until it is saved, so a
        // request stopped before then leaves none in media/.
        $written = bms_media_hold(static function () use ($pdo, $items, $previewId, $position, $item, $record, $advance, $cacheBefore, &$context, &$itemSummary): bool {
            $pdo->beginTransaction();
            // The row is locked, so two requests never write the same item.
            $lock = $pdo->prepare('SELECT status FROM ' . $items . ' WHERE preview_id = ? AND position = ? FOR UPDATE');
            $lock->execute([$previewId, $position]);
            $current = $lock->fetchColumn();
            if ($current === false) {
                $pdo->commit();
                throw new BMS_ImportPreviewGone();
            }
            if (in_array($current, ['imported', 'skipped'], true)) {
                $pdo->commit();
                return false;
            }
            $outcome = bms_import_commit_item($item, $context, $itemSummary);
            $record->execute([$outcome['status'], $outcome['post_id'] > 0 ? $outcome['post_id'] : null, $outcome['message'], $previewId, $position]);
            $advance->execute([$position + 1, $previewId]);
            // Noted before it is stored, so a request that is stopped in between
            // leaves none out. What isn't stored then doesn't count.
            $context['pictures']->note(array_diff_key($context['media_cache'], array_fill_keys($cacheBefore, true)));
            $pdo->commit();
            return true;
        });
        if ($written) {
            $summary = bms_import_merge_summary($summary, $itemSummary);
        }
    } catch (BMS_ImportPreviewGone $e) {
        throw $e;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        bms_import_forget_item_media($context, $cacheBefore);
        bms_log_admin_exception('import-item', $e);
        $fail(bms_import_failure_reason($e));
    } finally {
        if (isset($context['media_downloads'])) {
            bms_import_discard_remote_images($context['media_downloads']);
            unset($context['media_downloads']);
            $context['pictures']->done();
        }
    }
    return true;
}

/**
 * One step of a preview's import: write the items from position $start
 * onward, in order, until $limit items have been attempted (0 for no limit),
 * $deadline (a microtime) passes, or none are left. An item already
 * imported or skipped is never written again. At least one item is
 * attempted, or one of its remote images fetched, so every step makes
 * progress. Only one step of a preview runs at a time. pictures says which
 * item waits for its images, and how many are there (BMS_ImportPictures).
 *
 * @param array<string,mixed> $context from bms_import_commit_context()
 * @return array{summary:array<string,mixed>,first:int,last:int,attempted:int,next:int,pictures:array{position:int,done:int,total:int}}
 */
function bms_import_commit_step(array $preview, array $context, int $start, int $limit, float $deadline): array
{
    $previewId = (int)$preview['id'];
    $pdo = bms_db();
    $lock = $pdo->quote(bms_import_preview_lock_name($preview));
    if ((int)$pdo->query('SELECT GET_LOCK(' . $lock . ', 0)')->fetchColumn() !== 1) {
        throw new RuntimeException('This import is already running in another window or tab. Wait for it to finish, then reload this page.');
    }
    // Media read from a kept archive as each post is written, as an X
    // archive's is: without the archive the step stops before it writes.
    $library = $preview['details']['media_library'] ?? [];
    if ((int)($preview['details']['staged_images'] ?? 0) > 0 && !empty($library['archive']) && ($context['media_policy'] ?? '') !== 'skip') {
        bms_import_open_media_archive($library)?->close();
    }
    $summary = bms_import_empty_summary();
    $attempted = 0;
    $first = 0;
    $last = $start - 1;
    $cursor = max(1, $start);
    $context['pictures'] = new BMS_ImportPictures((string)$preview['token']);
    $context['media_cache'] = $context['pictures']->copied();
    $context['deadline'] = $deadline;
    try {
        $select = $pdo->prepare('SELECT position, label, item_json, problems, status FROM ' . bms_table('import_preview_items') . ' WHERE preview_id = ? AND position >= ? ORDER BY position LIMIT 50');
        while (true) {
            $select->execute([$previewId, $cursor]);
            $rows = $select->fetchAll(PDO::FETCH_ASSOC);
            if ($rows === []) {
                break;
            }
            foreach ($rows as $row) {
                if (($limit > 0 && $attempted >= $limit) || ($attempted > 0 && microtime(true) >= $deadline)) {
                    break 2;
                }
                $cursor = (int)$row['position'];
                if (!in_array($row['status'], ['imported', 'skipped'], true)) {
                    if (!bms_import_commit_preview_item($previewId, $row, $context, $summary)) {
                        break 2;
                    }
                    $attempted++;
                    $first = $first ?: $cursor;
                    $last = $cursor;
                }
                $cursor++;
            }
        }
        // Items passed over because they were done before count as processed.
        $pdo->prepare('UPDATE ' . bms_table('import_previews') . ' SET next_position = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$cursor, $previewId]);
    } finally {
        $pdo->query('SELECT RELEASE_LOCK(' . $lock . ')')->fetchAll();
    }
    return ['summary' => $summary, 'first' => $first, 'last' => $last, 'attempted' => $attempted, 'next' => $cursor, 'pictures' => $context['pictures']->waiting()];
}
