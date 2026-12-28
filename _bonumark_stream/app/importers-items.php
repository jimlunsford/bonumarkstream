<?php

/**
 * The importers, and the item each makes from an entry of its source: its
 * dates, status, type and slug, and the options a preview starts with.
 * importers.php loads this file.
 */

require_once __DIR__ . '/importers.php';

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

/**
 * The instant a source date names, as a UTC 'Y-m-d H:i:s' value, or '' when
 * it names none. A value with an offset or zone keeps it, as ISO 8601,
 * RFC 2822, and the Twitter/X archive format do. A value without one, such as
 * a date alone, is read in $zone, this site's timezone unless given. Nine to
 * eleven digits are a Unix timestamp, and twelve to fourteen one in
 * milliseconds. A date that does not exist, such as
 * February 30, names nothing.
 */
function bms_import_utc_instant(string $value, ?DateTimeZone $zone = null): string
{
    $value = trim($value);
    if ($value === '' || str_starts_with($value, '0000-00-00')) {
        return '';
    }
    if (preg_match('/^\d{9,11}$/', $value) === 1) {
        $value = '@' . $value;
    } elseif (preg_match('/^\d{12,14}$/', $value) === 1 && !(strlen($value) === 14 && preg_match('/^(?:19|20)\d\d(?:0[1-9]|1[0-2])(?:0[1-9]|[12]\d|3[01])/', $value) === 1)) {
        // Fourteen that start as a date does are one, 20240310083000.
        $value = '@' . substr($value, 0, -3);
    } elseif (preg_match('/\d{4}|\d{1,2}[\/.-]\d{1,2}[\/.-]\d{2}/', $value) !== 1) {
        // Relative phrases such as "now" or "next week" are not dates.
        return '';
    }
    try {
        $date = new DateTimeImmutable($value, $zone ?? bms_site_timezone());
    } catch (Throwable $e) {
        return '';
    }
    $problems = DateTimeImmutable::getLastErrors();
    if (is_array($problems) && ((int)$problems['warning_count'] > 0 || (int)$problems['error_count'] > 0)) {
        return '';
    }
    $year = (int)$date->format('Y');
    if ($year < 1970 || $year > 9999) {
        return '';
    }
    return $date->setTimezone(bms_utc_timezone())->format('Y-m-d H:i:s');
}

/**
 * The date fields of an imported item that names the UTC instant $utc: the
 * date and creation time on this site's clock, and the instant itself, which
 * a preserved-dates import stores as the publication time. Without an
 * instant, the date and creation time are read from $raw as before and there
 * is no publication time.
 *
 * @return array{date:string,created_at:string,published_at:string}
 */
function bms_import_date_fields(string $utc, string $raw = ''): array
{
    if ($utc === '') {
        return ['date' => bms_import_normalize_date($raw), 'created_at' => bms_import_normalize_datetime($raw), 'published_at' => ''];
    }
    $local = (new DateTimeImmutable($utc, bms_utc_timezone()))->setTimezone(bms_site_timezone());
    return ['date' => $local->format('Y-m-d'), 'created_at' => $local->format('Y-m-d H:i:s'), 'published_at' => $utc];
}

/**
 * The dates an imported draft keeps: its date and its creation time, on this
 * site's clock, and its publication time, in UTC. A time that is still to
 * come, such as that of a post scheduled in WordPress, never passed, so the
 * draft keeps no publication time, and what its source dated ahead with it is
 * dated now. The draft then counts as never public on this site, and is
 * dated the day it is published here.
 *
 * @return array{date:string,created_at:string,published_at:string}
 */
function bms_import_draft_dates(string $date, string $createdAt, string $publishedAt): array
{
    $now = gmdate('Y-m-d H:i:s');
    $created = bms_import_utc_instant($createdAt);
    if (max($created, $publishedAt) > $now) {
        $date = min($date, date('Y-m-d'));
        $createdAt = $created > $now ? date('Y-m-d H:i:s') : $createdAt;
        $publishedAt = $publishedAt > $now ? '' : $publishedAt;
    }
    return ['date' => $date, 'created_at' => $createdAt, 'published_at' => $publishedAt];
}

/** The creation time a parsed Markdown file names, or its date when it names none. */
function bms_import_markdown_created_raw(array $parsed): string
{
    $created = $parsed['stream_created_at'] ?? '';
    $created = is_scalar($created) ? trim((string)$created) : '';
    if ($created !== '') {
        return $created;
    }
    $frontMatter = is_array($parsed['front_matter'] ?? null) ? $parsed['front_matter'] : [];
    $date = $frontMatter['date'] ?? '';
    return is_scalar($date) ? trim((string)$date) : '';
}

/**
 * The publication time a parsed Markdown file names, as a UTC 'Y-m-d H:i:s'
 * value, or '' when it names none. A Bonumark document names it in UTC as
 * published_at. Without one, the file's creation time, or its date when it
 * names none, is read on this site's clock unless it names an offset. An
 * uploaded Markdown file and Markdown Folders read the same time.
 */
function bms_import_markdown_published_instant(array $parsed): string
{
    $frontMatter = is_array($parsed['front_matter'] ?? null) ? $parsed['front_matter'] : [];
    $published = $frontMatter['published_at'] ?? '';
    $publishedAt = is_scalar($published) ? bms_import_utc_instant((string)$published, bms_utc_timezone()) : '';
    return $publishedAt !== '' ? $publishedAt : bms_import_utc_instant(bms_import_markdown_created_raw($parsed));
}

/**
 * Whether a parsed Markdown file says itself that it is a draft and names no
 * publication time: its creation time or its date is not one, so the draft
 * was never public. A file that only has a date, as from another blog, says
 * nothing of the kind.
 */
function bms_import_markdown_is_unpublished(array $parsed): bool
{
    $frontMatter = is_array($parsed['front_matter'] ?? null) ? $parsed['front_matter'] : [];
    $says = strtolower(trim(is_scalar($frontMatter['status'] ?? null) ? (string)$frontMatter['status'] : '')) === 'draft'
        || in_array(strtolower(trim(is_scalar($frontMatter['draft'] ?? null) ? (string)$frontMatter['draft'] : '')), ['true', 'yes', '1'], true);
    return $says && trim(is_scalar($frontMatter['published_at'] ?? null) ? (string)$frontMatter['published_at'] : '') === '';
}

/**
 * What $marks, the values a source gives an item by their names, say that
 * keeps it from being public, as in "is marked as a draft", or '' when they
 * say nothing of the kind: a status that isn't a published one, draft: true,
 * private: true, published: false, or a visibility that isn't public. Every
 * format reads them the same way, so an item its source doesn't show to
 * everyone is a draft here, whatever status the owner chooses.
 */
function bms_import_not_public_reason(array $marks): string
{
    $values = [];
    foreach ($marks as $name => $value) {
        if (is_scalar($value)) {
            $text = is_bool($value) ? ($value ? 'true' : 'false') : strtolower(trim((string)$value));
            // A note after the value, as in "draft: true # not yet".
            $values[strtolower((string)$name)] = trim((string)preg_replace('/\s+#.*$/s', '', $text), " \t\"'");
        }
    }
    $is = static fn(string $name, array $words): bool => in_array($values[$name] ?? '', $words, true);
    $yes = ['true', 'yes', 'on', '1'];
    $no = ['false', 'no', 'off', '0'];
    $status = $values['status'] ?? '';
    if ($is('draft', $yes) || $is('is_draft', $yes) || in_array($status, ['draft', 'drafts', 'auto-draft'], true)) {
        return 'is marked as a draft';
    }
    if ($is('private', $yes) || $is('is_private', $yes) || $status === 'private' || !in_array($values['visibility'] ?? '', ['', 'public'], true)) {
        return 'is marked as private';
    }
    if (in_array($status, ['scheduled', 'schedule', 'future'], true)) {
        return 'is marked as scheduled';
    }
    if ($is('published', $no) || $is('is_published', $no)) {
        return 'is marked as not published';
    }
    return $status === '' || bms_import_normalize_status($status) === 'published' ? '' : 'has the status ' . bms_text_substr($status, 0, 40);
}

/** Whether $item is a scheduled Stream Post whose source names its time: with Use detected status it stays scheduled. */
function bms_import_keeps_schedule(BMS_ImportItem $item): bool
{
    return $item->status === 'scheduled' && $item->contentType !== 'page' && bms_portability_utc_from_value($item->metaValue('scheduled_at')) !== '';
}

/** What an import says of the date $raw, which it can't read. */
function bms_import_date_unread_text(string $raw): string
{
    return 'Its date, ' . bms_text_substr($raw, 0, 40) . ', can\'t be read, so it gets the time of the import.';
}

/** What an import makes of $item, which its source doesn't show to everyone. */
function bms_import_stays_draft_text(BMS_ImportItem $item): string
{
    return bms_import_keeps_schedule($item)
        ? 'It stays scheduled with Use detected status, and imports as a draft with any other choice.'
        : 'It imports as a draft, whatever status you choose.';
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

    // Without a slug from the source, one is made from the item's title or
    // text. Text with no Latin letter or digit makes none, and every such item
    // would get the same generic slug, so it is named for its date instead.
    // Whether a post on this site has it is looked up when the item is
    // written (bms_import_commit_item()): that post can be this item.
    $slugGenerated = !$exact && ($contentType === 'page' ? bms_page_slug_needs_generation($slug) : bms_stream_slug_needs_generation($slug));
    if ($slugGenerated) {
        if ($contentType === 'page') {
            $pageTitle = $title !== '' ? $title : (bms_first_heading($body) ?: 'Untitled Page');
            $slug = bms_slug_text($pageTitle) !== '' ? bms_page_slug_base($pageTitle) : 'page-' . $date;
        } else {
            // A title the import made up, "Imported post 3", names no text.
            $text = bms_stream_made_text(['title' => $title, 'tags' => $tags, 'media_gallery' => $mediaGallery], $body, $featuredMedia);
            $slug = bms_stream_slug_text_candidate($text, bms_stream_media_context_from_path($featuredMedia), bms_import_title_is_made_up($title) ? '' : $title) ?: 'post-' . $date;
        }
        $meta['slug_made'] = $slug;
    }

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
        $prepared = bms_page_prepare_metadata_fields($fields, $body, '');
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
    $itemSlug = $exact ? $slug : (string)$prepared['slug'];

    $item = new BMS_ImportItem(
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
    $item->slugGenerated = $slugGenerated;
    return $item;
}

/** Whether $title is one an importer gives an item without a title, by its number in the file. */
function bms_import_title_is_made_up(string $title): bool
{
    return preg_match('/^Imported (?:WordPress )?post \d+$/D', trim($title)) === 1;
}

/**
 * $slug, or the first of $slug-2, $slug-3, ... that no earlier item of the
 * import has. A Page slug must also differ from every Stream Post slug on this
 * site. $taken lists the earlier
 * items' slugs, or answers for one slug whether an earlier item has it.
 *
 * $next, by address, is the number to go on from: the ones before it are
 * taken, so many items with the same words don't each try them all.
 *
 * @param array<string,true>|Closure(string):bool $taken
 * @param array<string,int> $next
 */
function bms_import_unique_generated_slug(string $slug, string $contentType, array|Closure $taken, array &$next = []): string
{
    $isTaken = $taken instanceof Closure ? $taken : static fn(string $candidate): bool => isset($taken[$candidate]);
    $key = $contentType . ' ' . $slug;
    $number = $next[$key] ?? 1;
    do {
        $candidate = $slug . ($number > 1 ? '-' . $number : '');
        $number++;
    } while ($isTaken($candidate) || ($contentType === 'page' && bms_database_slug_exists($candidate, '', 'stream')));
    if ($number > 2) {
        $next[$key] = $number;
    }
    return $candidate;
}

function bms_import_preview_is_bonumark_export(array $preview): bool
{
    return hash_equals((new BMS_BonumarkExportImporter())->label(), (string)($preview['importer'] ?? ''));
}

/**
 * The import options preselected for a preview. A Bonumark export keeps its
 * detected status and dates; every other format imports as drafts. Sending
 * the imported posts to ActivityPub followers is off for every format.
 * Choices the owner made for an earlier step of the same preview are kept,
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
