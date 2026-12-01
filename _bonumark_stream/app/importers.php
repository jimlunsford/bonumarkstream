<?php
require_once __DIR__ . '/renderer.php';
require_once __DIR__ . '/pages.php';
require_once __DIR__ . '/import-media.php';
require_once __DIR__ . '/portability.php';
require_once __DIR__ . '/importers/ImportItem.php';
require_once __DIR__ . '/importers/ImportResult.php';
require_once __DIR__ . '/importers/ImporterInterface.php';
require_once __DIR__ . '/importers/MarkdownImporter.php';
require_once __DIR__ . '/importers/JsonImporter.php';
require_once __DIR__ . '/importers/WordPressWxrImporter.php';
require_once __DIR__ . '/importers/TwitterArchiveImporter.php';
require_once __DIR__ . '/importers/BlueskyArchiveImporter.php';
require_once __DIR__ . '/importers/BonumarkExportImporter.php';


function bms_import_uploaded_file_is_readable(string $path): bool
{
    if ($path === '') {
        return false;
    }
    if (is_uploaded_file($path)) {
        return true;
    }
    return PHP_SAPI === 'cli' && is_file($path);
}

function bms_import_max_upload_bytes(): int
{
    return 128 * 1024 * 1024;
}

/** @return list<BMS_ImporterInterface> */
function bms_importers(): array
{
    return [
        new BMS_MarkdownImporter(),
        new BMS_JsonImporter(),
        new BMS_WordPressWxrImporter(),
        new BMS_BonumarkExportImporter(),
        new BMS_BlueskyArchiveImporter(),
        new BMS_TwitterArchiveImporter(),
    ];
}

/** @param array<string,mixed> $file */
function bms_import_detect_importer(array $file): ?BMS_ImporterInterface
{
    foreach (bms_importers() as $importer) {
        if ($importer->canImport($file)) {
            return $importer;
        }
    }
    return null;
}

function bms_import_normalize_date(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return date('Y-m-d');
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
        return $value;
    }
    $time = strtotime($value);
    return $time ? date('Y-m-d', $time) : date('Y-m-d');
}

function bms_import_normalize_datetime(string $value): string
{
    $value = trim($value);
    $time = $value !== '' ? strtotime($value) : false;
    return $time ? date('Y-m-d H:i:s', $time) : date('Y-m-d H:i:s');
}

function bms_import_normalize_status(string $value): string
{
    $value = strtolower(trim($value));
    if (in_array($value, ['published', 'publish', 'public', 'live'], true)) { return 'published'; }
    if (in_array($value, ['scheduled', 'schedule'], true)) { return 'scheduled'; }
    return 'draft';
}

/** @param array<string,mixed> $data */
function bms_import_normalize_content_type(string $value): string
{
    $value = strtolower(trim($value));
    return in_array($value, ['page', 'pages'], true) ? 'page' : 'stream';
}

function bms_import_make_item(array $data): BMS_ImportItem
{
    $body = str_replace(["\r\n", "\r"], "\n", (string)($data['body'] ?? ''));
    $date = bms_import_normalize_date((string)($data['date'] ?? ''));
    $meta = BMS_ImportItem::cleanMeta($data['meta'] ?? []);
    // A Bonumark export carries finished metadata. Keep it exactly instead of
    // generating titles, slugs, or SEO titles again.
    $exact = ($meta['exact'] ?? '') === '1';
    $rawCreatedAt = trim((string)($data['created_at'] ?? ''));
    $createdAt = $exact && (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $rawCreatedAt) === 1 || $rawCreatedAt === '')
        ? $rawCreatedAt
        : bms_import_normalize_datetime((string)($data['created_at'] ?? $date));
    $title = trim((string)($data['title'] ?? ''));
    $slug = trim((string)($data['slug'] ?? ''));
    $description = trim((string)($data['description'] ?? ''));
    $featuredMedia = trim((string)($data['featured_media'] ?? ''));
    $mediaGallery = bms_normalize_media_gallery($data['media_gallery'] ?? [], $featuredMedia);
    if ($mediaGallery) {
        $featuredMedia = (string)$mediaGallery[0];
    }
    $tags = bms_normalize_terms($data['tags'] ?? []);
    $status = bms_import_normalize_status((string)($data['status'] ?? 'draft'));
    $source = trim((string)($data['source'] ?? ''));
    $contentType = bms_import_normalize_content_type((string)($data['content_type'] ?? $data['post_type'] ?? 'stream'));
    $rawWarnings = $data['warnings'] ?? [];
    $warnings = is_array($rawWarnings) ? array_values(array_filter(array_map('strval', $rawWarnings))) : [];

    if ($contentType === 'page') {
        $fields = [
            'title' => $title,
            'slug' => $slug,
            'status' => $status,
            'date' => $date,
            'content_type' => 'page',
            'description' => $description,
            'featured_media' => $featuredMedia,
            'media_gallery' => $mediaGallery,
            'stream_created_at' => $createdAt,
            'seo_title' => $exact ? (string)($meta['seo_title'] ?? '') : '',
            'robots' => $exact ? (string)($meta['robots'] ?? '') : '',
            'show_in_menu' => (string)($data['show_in_menu'] ?? '0'),
            'menu_label' => (string)($data['menu_label'] ?? ''),
            'menu_order' => (string)($data['menu_order'] ?? '100'),
        ];
        $prepared = function_exists('bms_page_prepare_metadata_fields') ? bms_page_prepare_metadata_fields($fields, $body, '') : bms_stream_prepare_metadata_fields($fields, $body, '');
    } else {
        $fields = [
            'title' => $title,
            'slug' => $slug,
            'status' => $status,
            'date' => $date,
            'content_type' => 'stream',
            'description' => $description,
            'category' => 'Stream',
            'tags' => $tags,
            'featured_media' => $featuredMedia,
            'media_gallery' => $mediaGallery,
            'stream_created_at' => $createdAt,
            'seo_title' => $exact ? (string)($meta['seo_title'] ?? '') : '',
            'robots' => $exact ? (string)($meta['robots'] ?? '') : '',
        ];
        $prepared = bms_stream_prepare_metadata_fields($fields, $body, '');
    }
    $itemTitle = $exact && $title !== '' ? $title : (string)$prepared['title'];
    $itemSlug = $exact && bms_slugify($slug) !== '' ? $slug : (string)$prepared['slug'];

    return new BMS_ImportItem(
        $itemTitle,
        $itemSlug,
        $body,
        $date,
        $createdAt,
        $description,
        $status,
        $source,
        $featuredMedia,
        $contentType === 'page' ? [] : $tags,
        $warnings,
        $contentType,
        $mediaGallery,
        $meta
    );
}

function bms_import_preview_session_key(): string
{
    return 'bms_import_preview';
}

function bms_import_preview_storage_root(): string
{
    return bms_import_staging_root('') . '/previews';
}

function bms_import_preview_storage_path(string $token): string
{
    $token = preg_replace('/[^a-f0-9]/i', '', $token) ?? '';
    return bms_import_preview_storage_root() . '/' . $token . '.json';
}

function bms_import_delete_preview_file(?array $preview): void
{
    if (!is_array($preview)) {
        return;
    }
    $path = (string)($preview['preview_file'] ?? '');
    if ($path === '') {
        $token = (string)($preview['token'] ?? '');
        $path = $token !== '' ? bms_import_preview_storage_path($token) : '';
    }
    if ($path !== '' && is_file($path)) {
        @unlink($path);
    }
}

function bms_import_store_preview(BMS_ImportResult $result, string $filename): string
{
    $existingPreview = bms_import_get_preview();
    foreach (bms_import_extract_staging_tokens_from_preview($existingPreview) as $oldToken) {
        bms_import_cleanup_staging_token($oldToken);
    }
    bms_import_delete_preview_file($existingPreview);

    $token = bin2hex(random_bytes(16));
    $items = array_map(static fn(BMS_ImportItem $item): array => $item->toArray(), $result->items);
    $payload = [
        'token' => $token,
        'filename' => $filename,
        'importer' => $result->importerName,
        'created_at' => time(),
        'items' => $items,
        'warnings' => $result->warnings,
        'errors' => $result->errors,
        'media_library' => $result->mediaLibrary,
    ];

    $storageRoot = bms_import_preview_storage_root();
    if (!is_dir($storageRoot) && !mkdir($storageRoot, 0755, true)) {
        throw new RuntimeException('Could not create the private import preview staging folder.');
    }
    $previewFile = bms_import_preview_storage_path($token);
    $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($encoded) || file_put_contents($previewFile, $encoded) === false) {
        throw new RuntimeException('Could not write the private import preview file.');
    }
    @chmod($previewFile, 0600);

    $_SESSION[bms_import_preview_session_key()] = [
        'token' => $token,
        'filename' => $filename,
        'importer' => $result->importerName,
        'created_at' => time(),
        'preview_file' => $previewFile,
        'item_count' => count($items),
        'warning_count' => count($result->warnings),
        'error_count' => count($result->errors),
    ];
    return $token;
}

/** @return array<string,mixed>|null */
function bms_import_get_preview(): ?array
{
    $preview = $_SESSION[bms_import_preview_session_key()] ?? null;
    if (!is_array($preview)) {
        return null;
    }
    if ((int)($preview['created_at'] ?? 0) < time() - 3600) {
        $loaded = bms_import_load_preview_payload($preview);
        foreach (bms_import_extract_staging_tokens_from_preview($loaded) as $token) {
            bms_import_cleanup_staging_token($token);
        }
        bms_import_delete_preview_file($preview);
        unset($_SESSION[bms_import_preview_session_key()]);
        return null;
    }
    return bms_import_load_preview_payload($preview);
}

/** @return array<string,mixed>|null */
function bms_import_load_preview_payload(array $preview): ?array
{
    $file = (string)($preview['preview_file'] ?? '');
    if ($file !== '' && is_file($file)) {
        $raw = file_get_contents($file);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($decoded)) {
            $decoded['preview_file'] = $file;
            return $decoded;
        }
    }
    if (isset($preview['items']) && is_array($preview['items'])) {
        return $preview;
    }
    return null;
}

function bms_import_save_preview_payload(array $preview): void
{
    $token = (string)($preview['token'] ?? '');
    $file = (string)($preview['preview_file'] ?? '');
    if ($file === '' && $token !== '') {
        $file = bms_import_preview_storage_path($token);
    }
    if ($token === '' || $file === '') {
        throw new RuntimeException('Import preview could not be updated because the preview token was missing.');
    }

    $payload = $preview;
    unset($payload['preview_file']);
    $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($encoded) || file_put_contents($file, $encoded) === false) {
        throw new RuntimeException('Import preview progress could not be saved.');
    }
    @chmod($file, 0600);

    if (isset($_SESSION[bms_import_preview_session_key()]) && is_array($_SESSION[bms_import_preview_session_key()])) {
        $_SESSION[bms_import_preview_session_key()]['preview_file'] = $file;
        $_SESSION[bms_import_preview_session_key()]['item_count'] = is_array($preview['items'] ?? null) ? count($preview['items']) : 0;
        $_SESSION[bms_import_preview_session_key()]['warning_count'] = is_array($preview['warnings'] ?? null) ? count($preview['warnings']) : 0;
        $_SESSION[bms_import_preview_session_key()]['error_count'] = is_array($preview['errors'] ?? null) ? count($preview['errors']) : 0;
    }
}

function bms_import_preview_is_bonumark_export(array $preview): bool
{
    return hash_equals((new BMS_BonumarkExportImporter())->label(), (string)($preview['importer'] ?? ''));
}

/**
 * The import options preselected for a preview. A Bonumark export keeps its
 * detected status and dates; every other format imports as drafts. Sending
 * the imported posts to ActivityPub followers is off for every format.
 * Choices the owner made for an earlier batch of the same preview are kept,
 * and the owner can change any option before importing.
 *
 * @return array{target_status:string,preserve_dates:bool,federate:bool}
 */
function bms_import_default_options(array $preview): array
{
    $progress = is_array($preview['progress'] ?? null) ? $preview['progress'] : [];
    $formatDefault = bms_import_preview_is_bonumark_export($preview) ? 'original' : 'draft';
    $status = (string)($progress['last_target_status'] ?? $formatDefault);
    return [
        'target_status' => in_array($status, ['draft', 'published', 'original'], true) ? $status : $formatDefault,
        'preserve_dates' => !isset($progress['last_preserve_dates']) || (int)$progress['last_preserve_dates'] === 1,
        'federate' => (int)($progress['last_federate'] ?? 0) === 1,
    ];
}

function bms_import_update_preview_progress(array $preview, array $progress): void
{
    $existing = is_array($preview['progress'] ?? null) ? $preview['progress'] : [];
    $preview['progress'] = array_merge($existing, $progress);
    bms_import_save_preview_payload($preview);
}

function bms_import_clear_preview(): void
{
    $sessionPreview = $_SESSION[bms_import_preview_session_key()] ?? null;
    $preview = bms_import_get_preview();
    foreach (bms_import_extract_staging_tokens_from_preview($preview) as $token) {
        bms_import_cleanup_staging_token($token);
    }
    if (is_array($sessionPreview)) {
        bms_import_delete_preview_file($sessionPreview);
    } else {
        bms_import_delete_preview_file($preview);
    }
    unset($_SESSION[bms_import_preview_session_key()]);
}

/**
 * @param list<array<string,mixed>> $items
 * @return list<array<string,mixed>>
 */
function bms_import_select_items(array $items, int $start, int $limit): array
{
    $start = max(1, $start);
    $offset = $start - 1;
    if ($limit > 0) {
        return array_slice($items, $offset, $limit);
    }
    return array_slice($items, $offset);
}

/**
 * Work that runs once for an import preview before its first batch: restore
 * the media library a Bonumark export carries and keep Local Places
 * references safe. The result is stored with the preview, so later batches
 * reuse it instead of repeating the work.
 *
 * @return array<string,mixed>
 */
function bms_import_prepare_restore(array $preview, string $mediaPolicy): array
{
    $restore = is_array($preview['restore'] ?? null) ? $preview['restore'] : [];
    if (!empty($restore['prepared'])) {
        return $restore;
    }

    $restore = [
        'prepared' => true,
        'media_map' => [],
        'media_removed' => [],
        'place_map' => [],
        'media_restored' => 0,
        'media_reused' => 0,
        'media_missing' => 0,
        'media_failed' => 0,
        'media_warnings' => [],
    ];

    $library = is_array($preview['media_library'] ?? null) ? $preview['media_library'] : [];
    $libraryItems = is_array($library['items'] ?? null) ? $library['items'] : [];
    if ($libraryItems !== []) {
        if ($mediaPolicy === 'skip') {
            foreach ($libraryItems as $libraryItem) {
                $path = is_array($libraryItem) ? bms_portability_clean_media_path((string)($libraryItem['public_path'] ?? '')) : '';
                if ($path !== '') {
                    $restore['media_removed'][] = $path;
                }
            }
        } else {
            $result = bms_portability_restore_media_library($library);
            $restore['media_map'] = $result['map'];
            $restore['media_restored'] = $result['restored'];
            $restore['media_reused'] = $result['reused'];
            $restore['media_missing'] = $result['missing'];
            $restore['media_failed'] = $result['failed'];
            $restore['media_warnings'] = array_slice($result['warnings'], 0, 50);
        }
    }

    $references = [];
    foreach (is_array($preview['items'] ?? null) ? $preview['items'] : [] as $rawItem) {
        if (!is_array($rawItem)) {
            continue;
        }
        $meta = BMS_ImportItem::cleanMeta($rawItem['meta'] ?? []);
        $placeId = (int)($meta['location_place_id'] ?? 0);
        if (($meta['exact'] ?? '') === '1' && $placeId > 0 && !isset($references[$placeId])) {
            $references[$placeId] = ['name' => (string)($meta['location_name'] ?? ''), 'locality' => (string)($meta['location_locality'] ?? '')];
        }
    }
    foreach (bms_portability_prepare_place_references($references) as $from => $to) {
        $restore['place_map'][(string)$from] = (int)$to;
    }

    return $restore;
}

/** Remove Markdown links and images that point at any of the given media paths. */
function bms_import_remove_media_references(string $body, array $paths): string
{
    if ($body === '' || $paths === []) {
        return $body;
    }
    $paths = array_fill_keys($paths, true);
    $body = preg_replace_callback('/!?\[[^\]]*\]\(([^)\s]+)(?:\s+"[^"]*")?\)/', static function (array $match) use ($paths): string {
        $path = bms_portability_media_path_from_url((string)$match[1]);
        return $path !== '' && isset($paths[$path]) ? '' : (string)$match[0];
    }, $body) ?? $body;
    return trim(preg_replace('/\n{3,}/', "\n\n", $body) ?? $body);
}

/**
 * Stream Posts this import publishes reach ActivityPub followers only when
 * $federate is true: see bms_publication_import(). Without it, no Create,
 * Update, or Delete is recorded for them now or when they are later edited,
 * unpublished, republished, or trashed. Imported drafts and scheduled posts
 * federate when they are published, as native posts do.
 *
 * @param list<array<string,mixed>> $items
 * @param array<string,mixed> $restore the result of bms_import_prepare_restore()
 * @return array{imported:int,skipped:int,published:int,drafted:int,media_imported:int,media_removed:int,media_failed:int,pinned:int,scheduled_as_draft:list<string>,times_approximate:int,details:list<string>}
 */
function bms_import_commit_items(array $items, string $targetStatus, bool $preserveDates, string $duplicatePolicy, string $mediaPolicy = 'remote', array $restore = [], bool $federate = false): array
{
    $targetStatus = in_array($targetStatus, ['draft', 'published', 'scheduled', 'original'], true) ? $targetStatus : 'draft';
    $duplicatePolicy = in_array($duplicatePolicy, ['skip', 'rename'], true) ? $duplicatePolicy : 'skip';
    $mediaPolicy = in_array($mediaPolicy, ['remote', 'import', 'skip'], true) ? $mediaPolicy : 'remote';
    $summary = ['imported' => 0, 'skipped' => 0, 'published' => 0, 'drafted' => 0, 'media_imported' => 0, 'media_removed' => 0, 'media_failed' => 0, 'pinned' => 0, 'scheduled_as_draft' => [], 'times_approximate' => 0, 'details' => []];
    $mediaCache = [];
    $authorId = function_exists('bms_current_user_id') ? bms_current_user_id() : null;
    $mediaMap = is_array($restore['media_map'] ?? null) ? array_map('strval', $restore['media_map']) : [];
    $mediaRemoved = is_array($restore['media_removed'] ?? null) ? array_values(array_map('strval', $restore['media_removed'])) : [];
    $placeMap = is_array($restore['place_map'] ?? null) ? $restore['place_map'] : [];

    // Publication times are restored as exact instants. Let this site read
    // them as UTC first; see bms_portability_prepare_publication_cutover().
    $cutover = '';
    if ($preserveDates) {
        $instants = [];
        foreach ($items as $rawItem) {
            $meta = is_array($rawItem) ? BMS_ImportItem::cleanMeta($rawItem['meta'] ?? []) : [];
            if (($meta['published_at'] ?? '') !== '') {
                $instants[] = (string)$meta['published_at'];
            }
        }
        if ($instants !== []) {
            $cutover = bms_portability_prepare_publication_cutover($instants);
        }
    }

    foreach ($items as $rawItem) {
        $item = BMS_ImportItem::fromArray($rawItem);
        $exact = $item->metaValue('exact') === '1';
        $contentType = bms_import_normalize_content_type($item->contentType);
        $status = $targetStatus === 'original' ? bms_import_normalize_status($item->status) : $targetStatus;
        $scheduledAt = '';
        if ($status === 'scheduled' && $contentType === 'stream') {
            // A scheduled post needs a time still ahead. Without one it
            // would never publish, or publish at once, so it waits as a draft.
            $scheduledAt = bms_portability_utc_from_value($item->metaValue('scheduled_at'));
            $due = $scheduledAt !== '' ? (new DateTimeImmutable($scheduledAt, bms_utc_timezone()))->getTimestamp() : 0;
            if ($scheduledAt === '' || $due <= time()) {
                $label = $item->title !== '' ? $item->title : $item->slug;
                $summary['scheduled_as_draft'][] = $label;
                $summary['details'][] = 'Imported “' . $label . '” as a draft because its scheduled time ' . ($scheduledAt === '' ? 'is missing.' : 'has already passed.');
                $status = 'draft';
                $scheduledAt = '';
            }
        }
        $section = $status === 'published' ? 'published' : ($status === 'scheduled' ? 'scheduled' : 'drafts');
        if ($contentType === 'page' && $section === 'scheduled') {
            $section = 'drafts';
            $status = 'draft';
        }
        $databaseSection = $contentType === 'page' ? 'pages/' . $section : $section;
        $date = $preserveDates ? bms_import_normalize_date($item->date) : date('Y-m-d');
        $createdAt = date('Y-m-d H:i:s');
        if ($preserveDates) {
            $createdAt = $exact && (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $item->createdAt) === 1 || $item->createdAt === '')
                ? $item->createdAt
                : bms_import_normalize_datetime($item->createdAt);
        }
        $slug = $contentType === 'page' ? bms_page_clean_slug_candidate($item->slug) : bms_slugify($item->slug);
        if ($slug === '') {
            $slug = $contentType === 'page'
                ? bms_page_unique_slug($item->title !== '' ? $item->title : 'Imported Page')
                : bms_stream_unique_slug(bms_stream_slug_base($item->body, $createdAt, bms_stream_media_context_from_path($item->featuredMedia)));
        }

        $duplicateExists = function_exists('bms_find_database_content_by_slug_status')
            && (bms_find_database_content_by_slug_status($slug, 'published', $contentType) || bms_find_database_content_by_slug_status($slug, 'draft', $contentType) || bms_find_database_content_by_slug_status($slug, 'scheduled', $contentType));
        if (!$duplicateExists) {
            if ($contentType === 'page') {
                $publishedPath = bms_content_path('pages/published/' . $slug . '.md');
                $draftPath = bms_content_path('pages/drafts/' . $slug . '.md');
            } else {
                $publishedPath = bms_content_path('published/' . $slug . '.md');
                $draftPath = bms_content_path('drafts/' . $slug . '.md');
                $scheduledPath = bms_content_path('scheduled/' . $slug . '.md');
            }
            $duplicateExists = is_file($publishedPath) || is_file($draftPath) || (!empty($scheduledPath) && is_file($scheduledPath));
        }
        if ($duplicateExists) {
            if ($duplicatePolicy === 'skip') {
                $summary['skipped']++;
                $summary['details'][] = 'Skipped duplicate slug: ' . $slug;
                continue;
            }
            $slug = $contentType === 'page' ? bms_page_unique_slug($slug) : bms_stream_unique_slug($slug);
        }

        $body = $item->body;
        $featuredMedia = $item->featuredMedia;
        $mediaGallery = bms_normalize_media_gallery($item->mediaGallery, $featuredMedia);
        if ($mediaGallery) {
            $featuredMedia = (string)$mediaGallery[0];
        }

        if ($exact) {
            // A Bonumark export restores its own media library. Its posts keep
            // their bodies; only references to restored or removed library
            // files change. Remote images stay remote unless media is skipped.
            if ($mediaRemoved !== []) {
                $body = bms_import_remove_media_references($body, $mediaRemoved);
                $removedLookup = array_fill_keys($mediaRemoved, true);
                $mediaGallery = array_values(array_filter($mediaGallery, static fn($media): bool => !isset($removedLookup[bms_portability_media_path_from_url((string)$media)])));
            }
            $body = bms_portability_rewrite_media_references($body, $mediaMap);
            $mediaGallery = array_map(static fn($media): string => bms_portability_rewrite_media_value((string)$media, $mediaMap), $mediaGallery);
        }

        $hasStagedMedia = function_exists('bms_import_extract_staged_media_urls') && count(bms_import_extract_staged_media_urls($body)) > 0;
        if (($mediaPolicy !== 'remote' && (!$exact || $mediaPolicy === 'skip')) || $hasStagedMedia) {
            $mediaResult = bms_import_apply_media_policy_to_body($body, $mediaPolicy, $mediaCache);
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
            $isStaged = function_exists('bms_import_is_staged_media_url') && bms_import_is_staged_media_url($galleryMedia);
            $isRemote = function_exists('bms_import_is_remote_http_url') && bms_import_is_remote_http_url($galleryMedia);
            $mediaNeedsProcessing = $isStaged
                || ($mediaPolicy === 'import' && $isRemote && !$exact)
                || ($mediaPolicy === 'skip' && ($isStaged || $isRemote));
            if ($mediaNeedsProcessing) {
                $mediaProbe = '![Gallery photo ' . ($galleryIndex + 1) . '](' . $galleryMedia . ')';
                $mediaResult = bms_import_apply_media_policy_to_body($mediaProbe, $mediaPolicy, $mediaCache);
                $summary['media_imported'] += (int)$mediaResult['imported'];
                $summary['media_removed'] += (int)$mediaResult['removed'];
                $summary['media_failed'] += (int)$mediaResult['failed'];
                foreach ($mediaResult['warnings'] as $warning) {
                    $summary['details'][] = $warning;
                }
                if (preg_match('/!\[[^\]]*\]\(([^)\s]+)(?:\s+"[^"]*")?\)/', (string)$mediaResult['body'], $mediaMatch) === 1) {
                    $mediaPath = function_exists('bms_import_local_url_to_media_path') ? bms_import_local_url_to_media_path((string)$mediaMatch[1]) : '';
                    $galleryMedia = $mediaPath !== '' ? $mediaPath : (string)$mediaMatch[1];
                } elseif ($mediaPolicy === 'skip') {
                    $galleryMedia = '';
                }
            }
            if ($galleryMedia !== '') {
                $processedGallery[] = $galleryMedia;
            }
        }
        $mediaGallery = bms_normalize_media_gallery($processedGallery);
        $featuredMedia = $mediaGallery[0] ?? '';

        // Fields carried by the importer: SEO, link preview, location, and the
        // schedule. Importers that read none of them leave these empty.
        $carried = [
            'seo_title' => $item->metaValue('seo_title'),
            'robots' => $item->metaValue('robots'),
        ];
        foreach (bms_portability_link_preview_keys() as $key) {
            $carried[$key] = $item->metaValue($key);
        }
        foreach (bms_portability_location_keys() as $key) {
            $carried[$key] = $item->metaValue($key);
        }
        $placeId = (int)$carried['location_place_id'];
        if ($placeId > 0 && isset($placeMap[(string)$placeId])) {
            $carried['location_place_id'] = (string)(int)$placeMap[(string)$placeId];
        }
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

        $raw = bms_build_markdown_document($fields, $body);
        $page = bms_parse_markdown_string($raw);
        $page['content_type'] = $contentType;
        $page['post_type'] = $contentType;
        if ($carried['scheduled_at'] !== '') {
            $page['scheduled_at'] = $carried['scheduled_at'];
        }
        $filename = $page['slug'] . '.md';
        if (function_exists('bms_find_database_content_by_slug_status') && bms_find_database_content_by_slug_status((string)$page['slug'], $status, $contentType)) {
            $summary['skipped']++;
            $summary['details'][] = 'Skipped duplicate content record: ' . $filename;
            continue;
        }

        // The record is written inside the import's federation choice.
        bms_publication_import($federate, static function () use ($contentType, $page, $databaseSection, $filename, $authorId): void {
            if ($contentType === 'page') {
                if (function_exists('bms_sync_page_metadata')) {
                    bms_sync_page_metadata($page, $databaseSection, $filename, $authorId);
                }
            } elseif (function_exists('bms_sync_stream_metadata')) {
                bms_sync_stream_metadata($page, $databaseSection, $filename, $authorId);
            }
        });

        // Columns the content record does not carry: the publication time, the
        // time a published post was scheduled for, and the pin state.
        $post = function_exists('bms_find_post_by_slug_status') ? bms_find_post_by_slug_status((string)$page['slug'], $status, $contentType) : null;
        $postId = is_array($post) ? (int)($post['id'] ?? 0) : 0;
        if ($postId > 0) {
            $updates = [];
            $publishedAt = $preserveDates && $status !== 'scheduled' ? bms_portability_utc_from_value($item->metaValue('published_at')) : '';
            if ($publishedAt !== '') {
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
            }
        }

        if ($status === 'published') {
            $summary['published']++;
        } else {
            $summary['drafted']++;
        }
        $summary['imported']++;
    }

    return $summary;
}
